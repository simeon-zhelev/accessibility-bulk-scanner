<?php
/**
 * Server-Sent Events endpoint for the web frontend.
 *
 * Reuses the scanner functions from ../accessibility_scanner.php, runs a scan
 * with the parameters from the query string, streams live progress to the
 * browser, then writes the standalone HTML report into ./reports/ and
 * emits their URLs.
 *
 * Events emitted (SSE `event:` types):
 *   status   {message}
 *   meta     {total, concurrency, tags, sitemap}
 *   page     {done, total, url, ok, error, counts}
 *   done     {summary, reportUrl, pdfUrl}
 *   error    {message}
 */

// The scanner file carries a `#!/usr/bin/env php` shebang for direct CLI
// execution; outside the CLI that line is echoed as text. Buffer the include
// and discard any such stray output before we send SSE headers.
ob_start();
require __DIR__ . '/../accessibility_scanner.php';
ob_end_clean();

// ── SSE plumbing ─────────────────────────────────────────────────────────────
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
while (ob_get_level() > 0) ob_end_flush();
set_time_limit(0);
ignore_user_abort(true);

// STDERR is only predefined under the CLI SAPI; the scanner writes runner
// progress there. Point it at the server log so those writes don't fatal.
if (!defined('STDERR')) {
    define('STDERR', fopen('php://stderr', 'w'));
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // disable nginx buffering if proxied

function sse(string $event, array $data): void {
    echo "event: {$event}\n";
    echo 'data: ' . json_encode($data) . "\n\n";
    @flush();
}

function fail(string $message): void {
    sse('error', ['message' => $message]);
    exit;
}

// ── Build the scan arguments from the query string ───────────────────────────
// Accepts either a direct sitemap URL or a plain site URL/domain (the sitemap
// is then auto-discovered). Both arrive in the same `sitemap` field.
$sitemap = trim((string)($_GET['sitemap'] ?? ''));
if ($sitemap === '') {
    fail('Please provide a website or sitemap URL.');
}
if (!preg_match('#^https?://#i', $sitemap)) {
    $sitemap = 'https://' . ltrim($sitemap, '/');
}
if (!filter_var($sitemap, FILTER_VALIDATE_URL)) {
    fail('Please provide a valid website or sitemap URL (http or https).');
}

// Per-scan token from the browser. Used as the report id and as the key for a
// small sidecar JSON the browser polls after it stops the scan. EventSource is
// one-way, so the browser signals "stop" by closing the stream; this script
// detects that via connection_aborted() and terminates the engine early.
$token = (string)($_GET['token'] ?? '');
if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $token)) {
    $token = null;
}

// Optional baseline: the id of a previous run to diff against (its snapshot
// lives at reports/{baseline}.json). Validated to the same id shape.
$baseline = (string)($_GET['baseline'] ?? '');
if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $baseline)) {
    $baseline = null;
}

$representatives = isset($_GET['representative-scan'])
    ? (int)($_GET['representatives-per-template'] ?? 3)
    : 0;
if (!in_array($representatives, [0, 2, 3], true)) {
    fail('Representatives per template must be 2 or 3.');
}

$args = [
    'sitemap'          => $sitemap,
    'tags'             => 'wcag2a,wcag2aa,wcag21a,wcag21aa,wcag22aa,best-practice',
    'no-best-practice' => isset($_GET['no-best-practice']) && $_GET['no-best-practice'] !== '0',
    'max-urls'         => isset($_GET['max-urls']) && $_GET['max-urls'] !== ''
                            ? max(1, min(5000, (int)$_GET['max-urls'])) : null,
    'concurrency'      => max(1, min(12, (int)($_GET['concurrency'] ?? 4))),
    'timeout'          => max(1000, min(120000, (int)($_GET['timeout'] ?? 30000))),
    'node'             => 'node',
    'runner'           => dirname(__DIR__) . '/axe-runner.js',
    'representatives-per-template' => $representatives,
];

// --standard overrides --tags (same rules as the CLI parse_args)
$standard = trim((string)($_GET['standard'] ?? ''));
if ($standard !== '') {
    $tags = standard_to_tags($standard);
    if ($tags === null) {
        fail("Unknown standard '{$standard}'. Use wcag2a, wcag2aa, wcag21a, "
           . "wcag21aa, wcag22aa or section508.");
    }
    $args['tags'] = $args['no-best-practice'] ? $tags : $tags . ',best-practice';
}
if ($args['no-best-practice']) {
    $parts = array_filter(
        array_map('trim', explode(',', $args['tags'])),
        fn($t) => $t !== 'best-practice'
    );
    $args['tags'] = implode(',', $parts);
}

// ── Preflight (Node / runner / dependencies) ─────────────────────────────────
$problem = preflight_problem($args);
if ($problem !== null) {
    fail($problem);
}

// ── Discover pages: from the XML sitemap, or by crawling the site ─────────────
// `crawl` forces an HTML crawl; otherwise we auto-discover a sitemap and only
// crawl as a fallback when none is found. crawl_site()/collect_urls() print
// progress to stdout, so each call is output-buffered out of the SSE stream.
$crawl   = isset($_GET['crawl']) && $_GET['crawl'] !== '0';
$startUrl = $args['sitemap'];
$urls = [];
$urlToGroup = [];
$templateProfiles = [];

try {
    if (!$crawl) {
        if (!looks_like_sitemap($startUrl)) {
            sse('status', ['message' => 'Looking for the sitemap…']);
        }
        ob_start();
        $resolved = discover_sitemap($startUrl);
        ob_end_clean();
        if ($resolved !== null) {
            $args['sitemap'] = $resolved;
            sse('status', ['message' => 'Crawling the sitemap…']);
            ob_start();
            [$urls, $urlToGroup] = collect_urls(
                $resolved,
                $representatives > 0 ? null : $args['max-urls']
            );
            ob_end_clean();
        }
    }
    // Forced crawl, or fallback when no sitemap was found (or it was empty).
    if (!$urls) {
        $args['sitemap'] = $startUrl;
        sse('status', ['message' => $crawl
            ? 'Crawling the site to discover pages…'
            : 'No sitemap found — crawling the site to discover pages…']);
        ob_start();
        [$urls, $urlToGroup, $templateProfiles] = crawl_site(
            $startUrl,
            $representatives > 0 ? null : $args['max-urls'],
            0
        );
        ob_end_clean();
    }
} catch (Throwable $e) {
    if (ob_get_level() > 0) ob_end_clean();
    fail('Could not discover pages to scan: ' . $e->getMessage());
}
if (!$urls) {
    fail('No page URLs found. The site may be unreachable, block automated '
       . 'requests, or have no crawlable links. Try a sitemap URL directly.');
}

$discoveredCount = count($urls);
if ($representatives > 0) {
    sse('status', ['message' =>
        "Discovered {$discoveredCount} pages. Comparing page templates…"]);
    [$urls, $urlToGroup, $sampling] = representative_sample(
        $urls,
        $urlToGroup,
        $representatives,
        $args['max-urls'],
        $templateProfiles,
        function (string $message): void {
            sse('status', ['message' => trim($message)]);
        }
    );
    sse('status', ['message' =>
        'Selected ' . count($urls) . ' representative page'
        . (count($urls) === 1 ? '' : 's') . '; skipped '
        . $sampling['template_skipped'] . ' same-template page'
        . ($sampling['template_skipped'] === 1 ? '' : 's')
        . ($sampling['limit_skipped'] > 0
            ? ' and ' . $sampling['limit_skipped'] . ' additional page'
              . ($sampling['limit_skipped'] === 1 ? '' : 's') . ' due to the scan limit'
            : '')
        . '.']);
} else {
    $sampling = [
        'enabled' => false,
        'discovered' => $discoveredCount,
        'selected' => count($urls),
        'skipped' => max(0, $discoveredCount - count($urls)),
        'content_types' => count(array_unique(array_values($urlToGroup))),
        'templates' => null,
        'maximum' => 0,
        'groups' => [],
    ];
}

$total = count($urls);
sse('status', ['message' => "Found {$total} page" . ($total === 1 ? '' : 's') . '. Launching the browser…']);

[$resultsMap, $engine, $stopped] = scan_all($urls, $urlToGroup, $args, function (array $ev) use ($total) {
    if (($ev['phase'] ?? '') === 'scan-start') {
        sse('meta', [
            'total'       => $ev['total'],
            'concurrency' => $ev['concurrency'],
            'tags'        => $ev['tags'],
        ]);
    } elseif (($ev['phase'] ?? '') === 'page') {
        sse('page', [
            'done'   => $ev['done'],
            'total'  => $total,
            'url'    => $ev['url'],
            'ok'     => $ev['ok'],
            'error'  => $ev['error'],
            'counts' => $ev['counts'],
        ]);
    }
}, function () {
    // Stop as soon as the browser closes the EventSource. connection_aborted()
    // flips to 1 after a flush to the now-dead socket, which our per-page sse()
    // calls provide — so this trips within one page of the user clicking Stop.
    return connection_aborted() === 1;
});

$stopped = $stopped ?? false;
if ($stopped) $sampling['scan_stopped'] = true;

// Preserve sitemap order
$results = [];
foreach ($urls as $u) {
    if (isset($resultsMap[$u])) $results[] = $resultsMap[$u];
}
if (!$results) {
    fail($stopped
        ? 'Scan stopped before any page finished — no report to build.'
        : 'No results returned from the scan. The browser engine may have failed to launch.');
}

// ── Build the report and write it where the browser can fetch it ─────────────
sse('status', ['message' => $stopped
    ? 'Scan stopped. Building a report for the pages scanned so far…'
    : 'Building the report…']);
$agg = aggregate($results);
$generatedAt = date('Y-m-d H:i');

// Use the browser's token as the report id when present, so it can fetch the
// finished report by name after stopping (when the SSE `done` never arrives).
$id      = $token ?? (date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 6));
$htmlRel = "reports/{$id}.html";
$pdfRel  = "reports/{$id}.pdf";
$jsonRel = "reports/{$id}.json";

// Build this run's snapshot (durable record for tracking) and, when a baseline
// was chosen, diff against it for a "Changes since baseline" section.
$snapshot = build_snapshot($agg, [
    'generatedAt' => $generatedAt, 'sitemap' => $args['sitemap'],
    'tags' => $args['tags'], 'engine' => $engine, 'pages' => count($results),
    'sampling' => $sampling,
]);
$diff = null;
$comparedTo = null;
if ($baseline !== null && is_file(__DIR__ . "/reports/{$baseline}.json")) {
    $base = json_decode((string)file_get_contents(__DIR__ . "/reports/{$baseline}.json"), true);
    if (is_array($base) && isset($base['rules'])) {
        $diff = compare_snapshots($base, $snapshot);
        $comparedTo = $baseline;
    }
}

// The on-screen HTML report (Open Full Report + inline preview) is the detailed
// developer view; the downloadable PDF is the concise client view.
file_put_contents(__DIR__ . '/' . $htmlRel,
    build_html($results, $urlToGroup, $agg, $args['sitemap'],
               $generatedAt, $args['tags'], $engine, $diff, $sampling));
file_put_contents(__DIR__ . '/' . $jsonRel,
    json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

// Render the PDF from the client layout (best-effort; report still works
// without). Skipped on a stopped scan. We write the client HTML to a temp
// sibling, render from it, then remove it — only the PDF is the client artifact.
$pdfOk = false;
if (!$stopped) {
    sse('status', ['message' => 'Rendering the PDF…']);
    $clientPath = __DIR__ . "/reports/{$id}.client.html";
    file_put_contents($clientPath,
        build_client_html($results, $urlToGroup, $agg, $args['sitemap'],
                          $generatedAt, $args['tags'], $engine, $diff, $sampling));
    $pdfOk = render_pdf(
        $clientPath,
        __DIR__ . '/' . $pdfRel,
        $args['node'],
        dirname(__DIR__) . '/html-to-pdf.js'
    );
    @unlink($clientPath);
}

$t = $agg['totals'];
$donePayload = [
    'stopped'    => $stopped,
    'reportUrl'  => $htmlRel,
    'pdfUrl'     => $pdfOk ? $pdfRel : null,
    'comparedTo' => $comparedTo,
    'summary'   => [
        'pages'           => count($results),
        'pagesWithIssues' => $agg['pagesWithIssues'],
        'cleanPages'      => $agg['cleanPages'],
        'errorPages'      => $agg['errorPages'],
        'uniqueRules'     => $agg['uniqueRules'],
        'critical'        => $t['critical'],
        'serious'         => $t['serious'],
        'moderate'        => $t['moderate'],
        'minor'           => $t['minor'],
        'violations'      => $t['violations'],
        'engine'          => $engine,
        'representativeScan' => !empty($sampling['enabled']),
        'discoveredPages' => (int)$sampling['discovered'],
        'templateSkippedPages' => (int)($sampling['template_skipped'] ?? 0),
        'limitSkippedPages' => (int)($sampling['limit_skipped'] ?? 0),
    ],
];

// Write a sidecar with the same payload. When the user stops a scan the browser
// has closed the stream, so the `done` event below never reaches it — instead
// it polls this file (keyed by the token) to pick up the partial report.
if ($token !== null) {
    file_put_contents(__DIR__ . "/reports/{$token}.status.json", json_encode($donePayload));
}

sse('done', $donePayload);
