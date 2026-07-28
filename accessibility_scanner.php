#!/usr/bin/env php
<?php
/**
 * Accessibility Bulk Scanner (PHP orchestrator + open-source axe-core engine)
 * ---------------------------------------------------------------------------
 * Crawls a sitemap (Yoast / Shopify / generic / sitemap-index / .xml.gz),
 * then renders every page in a headless browser and runs the open-source
 * axe-core accessibility engine against each one. Produces:
 *   - a self-contained light-themed HTML dashboard (accessibility_report.html)
 *   - a CSV export                                 (accessibility_report.csv)
 *   - a console summary
 *
 * Architecture
 *   PHP handles sitemap crawling, orchestration, aggregation and report generation.
 *   Because accessibility rules only mean anything against a *rendered* DOM
 *   — which PHP cannot produce — the actual axe-core run happens in a small
 *   Node helper (axe-runner.js) that drives headless Chromium via Playwright.
 *   PHP launches it once, streams back NDJSON results, and reports.
 *
 *   The engine is open-source axe-core (the same engine inside Deque axe
 *   DevTools). No Deque license or API key is required. A hook is left so a
 *   licensed runner could be swapped in later via --runner.
 *
 * Requirements
 *   - PHP 7.4+ with curl + simplexml (standard on macOS / Linux)
 *   - Node.js 18+  and, in the project folder:  npm install
 *                                               npx playwright install chromium
 *
 * Usage
 *   php accessibility_scanner.php \
 *       --sitemap=https://example.com/sitemap_index.xml \
 *       --standard=wcag21aa \
 *       --concurrency=4 \
 *       --max-urls=50 \
 *       --output=report.html \
 *       --csv=report.csv
 */

// ─────────────────────────────────────────────────────────────────────────────
//  CLI arguments
// ─────────────────────────────────────────────────────────────────────────────

/** Map a friendly --standard value to an axe-core tag list. */
function standard_to_tags(string $standard): ?string {
    $map = [
        'wcag2a'    => 'wcag2a',
        'wcag2aa'   => 'wcag2a,wcag2aa',
        'wcag21a'   => 'wcag2a,wcag21a',
        'wcag21aa'  => 'wcag2a,wcag2aa,wcag21a,wcag21aa',
        'wcag22aa'  => 'wcag2a,wcag2aa,wcag21a,wcag21aa,wcag22aa',
        'section508'=> 'section508',
    ];
    $key = strtolower(str_replace([' ', '-', '_', '.'], '', $standard));
    return $map[$key] ?? null;
}

/** Friendly label for an axe tag list, e.g. "WCAG 2.2 AA + best practices". */
function standard_label(string $tags): string {
    $t = array_map('trim', explode(',', strtolower($tags)));
    $has = fn($x) => in_array($x, $t, true);
    $level = $has('wcag22aa') ? 'WCAG 2.2 AA'
        : ($has('wcag21aa') ? 'WCAG 2.1 AA'
        : ($has('wcag2aa')  ? 'WCAG 2.0 AA'
        : ($has('wcag21a')  ? 'WCAG 2.1 A'
        : ($has('wcag2a')   ? 'WCAG 2.0 A'
        : ($has('section508') ? 'Section 508' : 'Custom')))));
    if ($has('best-practice')) $level .= ' + best practices';
    return $level;
}

function parse_args(array $argv): array {
    $defaults = [
        'sitemap'     => null,
        'url'         => null,         // site URL — sitemap is auto-discovered
        'crawl'       => false,        // force an HTML crawl (skip sitemap)
        'crawl-depth' => 0,            // link depth for the crawl (0 = unlimited)
        'representatives-per-template' => 0, // 0 = scan every discovered page
        'tags'        => 'wcag2a,wcag2aa,wcag21a,wcag21aa,wcag22aa,best-practice',
        'standard'    => null,         // shortcut that overrides --tags
        'no-best-practice' => false,
        'max-urls'    => null,
        'concurrency' => 4,
        'timeout'     => 30000,        // ms per page (Node side)
        'node'        => 'node',
        'runner'      => __DIR__ . '/axe-runner.js',
        'output'      => 'accessibility_report.html',
        'csv'         => 'accessibility_report.csv',
        'pdf'         => null,         // null = off; set by --pdf[=FILE]
        'snapshot'    => null,         // JSON snapshot path; set by --snapshot[=FILE]
        'compare'     => null,         // baseline snapshot to diff against
    ];
    $opts = getopt('', [
        'sitemap:', 'url:', 'crawl', 'crawl-depth:', 'representatives-per-template:',
        'tags:', 'standard:',
        'no-best-practice', 'max-urls:', 'concurrency:', 'timeout:', 'node:',
        'runner:', 'output:', 'csv:', 'pdf::', 'snapshot::', 'compare:', 'help',
    ]);

    // --url is an alias: pass a site URL and the sitemap is auto-discovered.
    if (empty($opts['sitemap']) && !empty($opts['url'])) {
        $opts['sitemap'] = $opts['url'];
    }

    if (isset($opts['help']) || empty($opts['sitemap'])) {
        echo <<<HELP

Bulk accessibility (WCAG) scanner — axe-core over an XML sitemap

Usage:
  php accessibility_scanner.php --sitemap=URL [options]
  php accessibility_scanner.php --url=https://example.com   (auto-find sitemap)

Options:
  --sitemap=URL        sitemap_index.xml, any child sitemap, OR a plain site
                       URL/domain whose sitemap is auto-discovered (required)
  --url=URL            Alias for --sitemap; a site URL whose sitemap is
                       auto-discovered via robots.txt + common paths
  --crawl              Skip sitemap detection and discover pages by crawling
                       same-origin <a href> links from the start URL. Crawling
                       also kicks in automatically when no sitemap is found.
  --crawl-depth=N      Limit crawl link depth (0 = unlimited, the default;
                       bounded by --max-urls for full scans or a 2000-page
                       safety cap during representative discovery)
  --representatives-per-template=N
                       Template-aware representative scan: up to 2 or 3 pages
                       per detected template (default: 0 = scan every page)
  --standard=S         Convenience preset, sets --tags:
                         wcag2a | wcag2aa | wcag21a | wcag21aa |
                         wcag22aa (default) | section508
  --tags=LIST          Explicit axe-core tag list, comma-separated
                       (default: wcag2a,wcag2aa,wcag21a,wcag21aa,wcag22aa,best-practice)
  --no-best-practice   Drop the 'best-practice' tag (WCAG rules only)
  --max-urls=N         Cap total pages scanned (great for a trial run)
  --concurrency=N      Pages scanned in parallel (default: 4)
  --timeout=MS         Per-page load timeout in ms (default: 30000)
  --node=PATH          Node.js binary (default: node)
  --runner=PATH        axe runner script (default: ./axe-runner.js)
  --output=FILE        HTML report path (default: accessibility_report.html)
  --csv=FILE           CSV export path  (default: accessibility_report.csv)
  --pdf[=FILE]         Also export a PDF (rendered from the HTML via headless
                       Chromium). Bare --pdf derives the name from --output
                       (accessibility_report.pdf)
  --snapshot[=FILE]    Write a machine-readable JSON snapshot for tracking
                       improvement over time (default: derived from --output,
                       e.g. accessibility_report.json). Pass --snapshot= (empty)
                       is not supported; give a path or omit for the default.
  --compare=FILE       Diff this run against a previous snapshot JSON and add a
                       "Changes since baseline" section (fixed / new / net delta)
  --help               Show this help

Examples:
  # Auto-discover the sitemap from just the site URL
  php accessibility_scanner.php --url=https://example.com --standard=wcag21aa

  # Full WCAG 2.1 AA scan of a WordPress/Yoast site
  php accessibility_scanner.php \\
      --sitemap=https://example.com/sitemap_index.xml --standard=wcag21aa

  # Quick 20-page trial, 6 parallel pages
  php accessibility_scanner.php \\
      --sitemap=https://store.com/sitemap.xml --max-urls=20 --concurrency=6

HELP;
        exit(empty($opts['sitemap']) && !isset($opts['help']) ? 1 : 0);
    }

    $args = array_merge($defaults, $opts);
    $args['max-urls']    = isset($opts['max-urls']) ? (int)$opts['max-urls'] : null;
    $args['concurrency'] = max(1, (int)$args['concurrency']);
    $args['timeout']     = max(1000, (int)$args['timeout']);
    $args['no-best-practice'] = isset($opts['no-best-practice']);
    $args['crawl']       = isset($opts['crawl']);
    $args['crawl-depth'] = max(0, (int)($opts['crawl-depth'] ?? 0));
    $args['representatives-per-template'] =
        (int)($args['representatives-per-template'] ?? 0);

    if (!in_array($args['representatives-per-template'], [0, 2, 3], true)) {
        fwrite(STDERR, "❌  --representatives-per-template must be 0, 2, or 3\n");
        exit(1);
    }

    // --standard overrides --tags
    if (!empty($opts['standard'])) {
        $tags = standard_to_tags($opts['standard']);
        if ($tags === null) {
            fwrite(STDERR, "❌  Unknown --standard '{$opts['standard']}'. "
                . "Use wcag2a, wcag2aa, wcag21a, wcag21aa, wcag22aa or section508.\n");
            exit(1);
        }
        // Keep best-practice unless explicitly dropped
        $args['tags'] = $args['no-best-practice'] ? $tags : $tags . ',best-practice';
    }
    if ($args['no-best-practice']) {
        $parts = array_filter(
            array_map('trim', explode(',', $args['tags'])),
            fn($t) => $t !== 'best-practice'
        );
        $args['tags'] = implode(',', $parts);
    }

    // --pdf is optional-value: bare --pdf derives the path from --output
    // (report.html → report.pdf); --pdf=FILE uses the given path.
    if (isset($opts['pdf'])) {
        $args['pdf'] = (is_string($opts['pdf']) && $opts['pdf'] !== '')
            ? $opts['pdf']
            : preg_replace('/\.html?$/i', '', $args['output']) . '.pdf';
    } else {
        $args['pdf'] = null;
    }

    // --snapshot is optional-value: bare --snapshot derives from --output
    // (report.html → report.json); --snapshot=FILE uses the given path. A JSON
    // snapshot is always useful for tracking, so it defaults ON.
    if (isset($opts['snapshot']) && is_string($opts['snapshot']) && $opts['snapshot'] !== '') {
        $args['snapshot'] = $opts['snapshot'];
    } else {
        $args['snapshot'] = preg_replace('/\.html?$/i', '', $args['output']) . '.json';
    }
    $args['compare'] = isset($opts['compare']) ? (string)$opts['compare'] : null;

    return $args;
}

// ─────────────────────────────────────────────────────────────────────────────
//  HTTP helper (sitemap fetch only)
// ─────────────────────────────────────────────────────────────────────────────

function http_get(string $url, int $timeout = 30): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($body === false) {
        throw new RuntimeException("cURL error: $err");
    }
    if ($code >= 400) {
        throw new RuntimeException("HTTP $code for $url");
    }
    if (strncmp($body, "\x1f\x8b", 2) === 0 && function_exists('gzdecode')) {
        $decoded = gzdecode($body);
        if ($decoded !== false) $body = $decoded;
    }
    return $body;
}

// ─────────────────────────────────────────────────────────────────────────────
//  Sitemap discovery (accept a plain site URL and find its sitemap)
// ─────────────────────────────────────────────────────────────────────────────

/** Does this URL already point at a sitemap (rather than a site root)? */
function looks_like_sitemap(string $url): bool {
    $path = strtolower((string)parse_url($url, PHP_URL_PATH));
    return (bool)preg_match('/\.xml(\.gz)?$/', $path) || strpos($path, 'sitemap') !== false;
}

/** Is this XML string a valid sitemap or sitemap index? */
function is_sitemap_xml(string $body): bool {
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body);
    libxml_clear_errors();
    return $xml !== false && in_array($xml->getName(), ['sitemapindex', 'urlset'], true);
}

/**
 * Resolve a user-supplied URL into a usable sitemap URL.
 *
 * Accepts either a direct sitemap URL (returned as-is) or a plain site URL /
 * domain, in which case it auto-discovers the sitemap by (1) reading robots.txt
 * for `Sitemap:` directives, then (2) probing a list of common sitemap paths.
 * Returns the discovered sitemap URL, or null if none could be confirmed.
 * $log is an optional callback for progress lines (defaults to echo).
 */
function discover_sitemap(string $input, ?callable $log = null): ?string {
    $say = function (string $m) use ($log) { $log ? $log($m) : print($m . "\n"); };

    $input = trim($input);
    if ($input === '') return null;
    if (!preg_match('#^https?://#i', $input)) {
        $input = 'https://' . ltrim($input, '/');
    }

    // Already a sitemap URL? Use it directly.
    if (looks_like_sitemap($input)) return $input;

    $say("🔎 Auto-discovering sitemap for $input …");

    $parts  = parse_url($input);
    $host   = $parts['host'] ?? '';
    if ($host === '') return null;
    $origin = ($parts['scheme'] ?? 'https') . '://' . $host
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

    $candidates = [];

    // 1 — robots.txt Sitemap: directives (the authoritative source)
    try {
        $robots = http_get($origin . '/robots.txt', 10);
        if (preg_match_all('/^\s*Sitemap:\s*(\S+)/im', $robots, $m)) {
            foreach ($m[1] as $loc) {
                $loc = trim($loc);
                if ($loc !== '') $candidates[] = $loc;
            }
            if ($candidates) $say('   robots.txt lists ' . count($candidates) . ' sitemap(s).');
        }
    } catch (Throwable $e) {
        // No robots.txt — fall through to common paths.
    }

    // 2 — Common sitemap locations (WordPress/Yoast, Shopify, generic)
    foreach ([
        '/sitemap_index.xml', '/sitemap-index.xml', '/sitemap.xml',
        '/wp-sitemap.xml', '/sitemap.xml.gz', '/sitemap/sitemap.xml',
    ] as $p) {
        $candidates[] = $origin . $p;
    }

    // Probe each candidate; return the first that is a real sitemap.
    $seen = [];
    foreach ($candidates as $url) {
        if (isset($seen[$url])) continue;
        $seen[$url] = true;
        try {
            $body = http_get($url, 12);
        } catch (Throwable $e) {
            continue;
        }
        if (is_sitemap_xml($body)) {
            $say("   ✓ Found sitemap: $url");
            return $url;
        }
    }

    return null;
}

// ─────────────────────────────────────────────────────────────────────────────
//  Sitemap crawling (namespace-agnostic; Yoast / Shopify / generic compatible)
// ─────────────────────────────────────────────────────────────────────────────

function sitemap_group_name(string $url): string {
    $stem = basename(parse_url($url, PHP_URL_PATH) ?? $url);
    $stem = preg_replace('/\.xml(\.gz)?$/i', '', $stem);
    $stem = preg_replace('/[-_]sitemap$/i', '', $stem);
    $stem = preg_replace('/^sitemap[-_]?/i', '', $stem);
    $stem = preg_replace('/[-_]\d+$/', '', $stem);
    $stem = preg_replace('/^app_/i', '', $stem);
    $stem = str_replace(['-', '_'], ' ', $stem);
    $stem = ucwords(trim($stem));
    return $stem !== '' ? $stem : 'Pages';
}

/** Recursively expand a sitemap or sitemap-index. Returns [urls, urlToGroup]. */
function collect_urls(string $sitemapUrl, ?int $maxUrls = null): array {
    $urls = [];
    $urlToGroup = [];
    $visited = [];

    $crawl = function (string $url, string $group) use (
        &$crawl, &$urls, &$urlToGroup, &$visited, $maxUrls
    ): void {
        if (isset($visited[$url])) return;
        $visited[$url] = true;
        echo "  ↳ Fetching sitemap: $url\n";

        try {
            $content = http_get($url, 20);
        } catch (Throwable $e) {
            echo "    ⚠  Could not fetch $url: {$e->getMessage()}\n";
            return;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content);
        libxml_clear_errors();
        if ($xml === false) {
            echo "    ⚠  Could not parse XML from $url\n";
            return;
        }

        $root = $xml->getName();
        if ($root === 'sitemapindex') {
            foreach ($xml->sitemap as $sm) {
                if ($maxUrls && count($urls) >= $maxUrls) return;
                $childUrl = trim((string)$sm->loc);
                if ($childUrl === '') continue;
                $crawl($childUrl, sitemap_group_name($childUrl));
            }
        } elseif ($root === 'urlset') {
            foreach ($xml->url as $u) {
                if ($maxUrls && count($urls) >= $maxUrls) return;
                $pageUrl = trim((string)$u->loc);
                if ($pageUrl === '' || isset($urlToGroup[$pageUrl])) continue;
                $urls[] = $pageUrl;
                $urlToGroup[$pageUrl] = $group;
            }
        } else {
            echo "    ⚠  Unrecognised root element <$root> in $url\n";
        }
    };

    echo "\n📄 Collecting URLs from sitemap …\n";
    $crawl($sitemapUrl, sitemap_group_name($sitemapUrl));

    $groupCount = count(array_unique(array_values($urlToGroup)));
    echo '   Found ' . count($urls) . " unique page URLs across $groupCount sitemap group(s)\n\n";

    if ($maxUrls !== null) {
        $urls = array_slice($urls, 0, $maxUrls);
    }
    return [$urls, $urlToGroup];
}

// ─────────────────────────────────────────────────────────────────────────────
//  HTML crawler (fallback for sites without an XML sitemap)
// ─────────────────────────────────────────────────────────────────────────────

/** Safety cap on pages discovered by crawling when --max-urls is not set. */
const CRAWL_DEFAULT_CAP = 2000;

/** File extensions that are never HTML pages — skip these links while crawling. */
const CRAWL_SKIP_EXT = [
    'jpg','jpeg','png','gif','svg','webp','ico','bmp','tif','tiff','avif',
    'css','js','mjs','json','xml','rss','atom','txt','csv','pdf','zip','gz',
    'tar','rar','7z','dmg','exe','mp4','webm','mov','avi','mkv','mp3','wav',
    'ogg','flac','woff','woff2','ttf','otf','eot','map','wasm','apk','pkg',
];

/** Group label for a crawled page — its first path segment, Title-cased. */
function crawl_group_name(string $url): string {
    $path = trim((string)parse_url($url, PHP_URL_PATH), '/');
    if ($path === '') return 'Home';
    $seg = preg_replace('/\.[a-z0-9]+$/i', '', explode('/', $path)[0]);
    $seg = ucwords(str_replace(['-', '_'], ' ', $seg));
    return $seg !== '' ? $seg : 'Pages';
}

/** Convert a machine-facing template or content-type slug to a report label. */
function template_label(string $slug): string {
    $slug = preg_replace('/\.(php|liquid)$/i', '', trim($slug));
    $slug = preg_replace('/^(single|template|page-template|post-type-archive)[-_]/i', '', $slug);
    $label = ucwords(trim(str_replace(['-', '_'], ' ', $slug)));
    return $label !== '' ? $label : 'Pages';
}

/** Bucket counts so content differences do not make structurally equal pages unique. */
function template_count_bucket(int $count): string {
    if ($count <= 0) return '0';
    if ($count === 1) return '1';
    if ($count <= 4) return '2-4';
    if ($count <= 8) return '5-8';
    if ($count <= 16) return '9-16';
    return '17+';
}

/**
 * Build a lightweight, text-independent page-template fingerprint.
 *
 * CMS template/body markers carry more meaning than generic DOM tokens.
 * Counts are deliberately bucketed and generated IDs/text are ignored so two
 * posts with different content still compare as the same layout.
 */
function template_profile_from_html(string $html, string $url,
                                    string $fallbackGroup = 'Pages'): array {
    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $loaded = $doc->loadHTML($html);
    libxml_clear_errors();
    if (!$loaded) return template_profile_from_url($url, $fallbackGroup);

    $xpath = new DOMXPath($doc);
    $body = $doc->getElementsByTagName('body')->item(0);
    $bodyClasses = $body instanceof DOMElement
        ? strtolower(trim($body->getAttribute('class')))
        : '';
    $classes = preg_split('/\s+/', $bodyClasses, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    $contentType = $fallbackGroup;
    foreach ($classes as $class) {
        if (preg_match('/^single-([a-z][a-z0-9_-]*)$/', $class, $m)
            && strpos($m[1], 'format-') !== 0) {
            $contentType = template_label($m[1]);
            break;
        }
        if (preg_match('/^post-type-archive-([a-z][a-z0-9_-]*)$/', $class, $m)) {
            $contentType = template_label($m[1]) . ' Archive';
            break;
        }
        if (preg_match('/^template-([a-z][a-z0-9_-]*)$/', $class, $m)) {
            $contentType = template_label($m[1]);
            break;
        }
    }

    if ($contentType === $fallbackGroup) {
        $ogType = trim((string)$xpath->evaluate(
            'string(//meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="og:type"]/@content)'
        ));
        if ($ogType !== '' && !in_array(strtolower($ogType), ['website', 'object'], true)) {
            $contentType = template_label($ogType);
        }
    }

    $markers = [];
    foreach ($classes as $class) {
        if (preg_match(
            '/^(single(?:-[a-z0-9_-]+)?|post-type-archive-[a-z0-9_-]+|'
            . 'page-template(?:-[a-z0-9_-]+)?|template-[a-z0-9_-]+|'
            . 'archive|blog|home)$/',
            $class
        )) {
            $markers[$class] = true;
        }
    }

    $tokens = [];
    foreach ([
        'main','section','article','aside','nav','header','footer',
        'h1','h2','h3','form','table','figure','picture','img','video','iframe','ul','ol',
    ] as $tag) {
        $tokens["tag:$tag:" . template_count_bucket($doc->getElementsByTagName($tag)->length)] = true;
    }
    $tokens['nodes:' . template_count_bucket($xpath->query('//*')->length)] = true;

    $bodyText = $body instanceof DOMElement ? $body->textContent : '';
    $textLength = strlen(trim((string)preg_replace('/\s+/', ' ', $bodyText)));
    $tokens['text:' . template_count_bucket((int)ceil($textLength / 1000))] = true;

    // Reusable components are a useful generic fallback when CMS markers are
    // unavailable. Restricting the vocabulary avoids utility/CSS hash noise.
    $componentWords = [
        'hero','banner','gallery','carousel','slider','accordion','faq','form',
        'video','map','testimonial','pricing','team','related','sidebar',
        'product','service','portfolio','case-study','contact','cta',
    ];
    foreach ($xpath->query('//main|//section|//article|//aside|//form') as $element) {
        if (!$element instanceof DOMElement) continue;
        $raw = strtolower($element->getAttribute('class') . ' ' . $element->getAttribute('id'));
        foreach ($componentWords as $word) {
            if (strpos($raw, $word) !== false) $tokens["component:$word"] = true;
        }
    }

    ksort($markers);
    ksort($tokens);
    return [
        'content_type' => $contentType,
        'marker'       => implode('|', array_keys($markers)),
        'tokens'       => array_keys($tokens),
    ];
}

/** URL-only fallback used when a representative HTML probe cannot be fetched. */
function template_profile_from_url(string $url, string $group = 'Pages'): array {
    $path = trim((string)parse_url($url, PHP_URL_PATH), '/');
    $segments = $path === '' ? [] : explode('/', $path);
    $slug = $segments ? end($segments) : '';
    $tokens = [
        'path-depth:' . template_count_bucket(count($segments)),
        'slug-length:' . template_count_bucket((int)ceil(strlen((string)$slug) / 10)),
        'query:' . (parse_url($url, PHP_URL_QUERY) === null ? '0' : '1'),
        'dated:' . (preg_match('#/(19|20)\d{2}/(?:0?[1-9]|1[0-2])/#', '/' . $path . '/') ? '1' : '0'),
        'numeric-slug:' . (preg_match('/^\d+$/', (string)$slug) ? '1' : '0'),
    ];
    sort($tokens);
    return ['content_type' => $group, 'marker' => '', 'tokens' => $tokens];
}

/** Similarity from 0–1; conflicting explicit template markers never cluster. */
function template_profile_similarity(array $a, array $b): float {
    $aMarker = (string)($a['marker'] ?? '');
    $bMarker = (string)($b['marker'] ?? '');
    if ($aMarker !== '' && $bMarker !== '' && $aMarker !== $bMarker) return 0.0;

    $aTokens = array_fill_keys($a['tokens'] ?? [], true);
    $bTokens = array_fill_keys($b['tokens'] ?? [], true);
    $union = count($aTokens + $bTokens);
    $intersection = count(array_intersect_key($aTokens, $bTokens));
    $structural = $union > 0 ? $intersection / $union : 1.0;

    if ($aMarker !== '' && $aMarker === $bMarker) {
        return 0.45 + (0.55 * $structural);
    }
    if (($aMarker === '') !== ($bMarker === '')) {
        return 0.6 * $structural;
    }
    return $structural;
}

/**
 * Resolve a possibly-relative href against a base URL into an absolute URL,
 * with `.`/`..` normalisation and fragment stripping. Returns null for
 * non-navigational hrefs (mailto:, tel:, javascript:, data:, bare #fragment).
 */
function resolve_url(string $base, string $rel): ?string {
    $rel = trim($rel);
    if ($rel === '' || $rel[0] === '#') return null;                    // empty / same-page
    if (preg_match('~^(mailto|tel|javascript|data|ftp|sms|file):~i', $rel)) return null;
    if (($h = strpos($rel, '#')) !== false) $rel = substr($rel, 0, $h); // drop fragment
    if ($rel === '') return null;
    if (preg_match('#^https?://#i', $rel)) return $rel;                  // already absolute

    $b = parse_url($base);
    if ($b === false || empty($b['host'])) return null;
    $scheme = $b['scheme'] ?? 'https';
    if (strncmp($rel, '//', 2) === 0) return $scheme . ':' . $rel;       // protocol-relative

    $origin = $scheme . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if ($rel[0] === '/') {
        $path = $rel;                                                    // root-relative
    } else {
        $basePath = $b['path'] ?? '/';                                   // relative to dir
        $dir = substr($basePath, 0, strrpos($basePath, '/') + 1);
        $path = ($dir === '' ? '/' : $dir) . $rel;
    }

    $query = '';
    if (($q = strpos($path, '?')) !== false) { $query = substr($path, $q); $path = substr($path, 0, $q); }
    $segments = [];
    foreach (explode('/', $path) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..') { array_pop($segments); continue; }
        $segments[] = $s;
    }
    $normalized = '/' . implode('/', $segments);
    if (substr($path, -1) === '/' && $normalized !== '/') $normalized .= '/';
    return $origin . $normalized . $query;
}

/**
 * Breadth-first crawl of a site's HTML pages, following same-origin <a href>
 * links from a start URL. This is the fallback when a site has no XML sitemap.
 * Returns [urls, urlToGroup, templateProfiles]. The third value lets
 * representative scans reuse HTML already downloaded during discovery.
 *
 * $maxUrls caps the pages discovered (defaults to CRAWL_DEFAULT_CAP when null).
 * $maxDepth limits link depth from the start page (0 = unlimited, bounded by
 * the page cap). $log is an optional progress callback (defaults to echo).
 */
function crawl_site(string $startUrl, ?int $maxUrls = null, int $maxDepth = 0,
                    ?callable $log = null, ?callable $shouldStop = null): array {
    $say = function (string $m) use ($log) { $log ? $log($m) : print($m . "\n"); };

    $startUrl = trim($startUrl);
    if (!preg_match('#^https?://#i', $startUrl)) $startUrl = 'https://' . ltrim($startUrl, '/');
    $b = parse_url($startUrl);
    if ($b === false || empty($b['host'])) return [[], [], []];
    $scheme = $b['scheme'] ?? 'https';
    $host   = strtolower($b['host'] . (isset($b['port']) ? ':' . $b['port'] : ''));
    $origin = $scheme . '://' . $host;
    $cap    = $maxUrls ?? CRAWL_DEFAULT_CAP;

    $urls = [];
    $urlToGroup = [];
    $profiles = [];
    $visited = [$startUrl => true];
    $queue = [[$startUrl, 0]];

    $say("\n🕸  Crawling {$origin} for HTML pages (cap {$cap}) …");

    while ($queue && count($urls) < $cap
           && (!$shouldStop || !$shouldStop())) {
        [$url, $depth] = array_shift($queue);
        try {
            $html = http_get($url, 20);
        } catch (Throwable $e) {
            $say("    ⚠  Skipped {$url}: {$e->getMessage()}");
            continue;
        }
        // Only treat responses that look like HTML as scannable pages.
        if (!preg_match('/<(!doctype|html|head|body|a\b)/i', $html)) continue;

        $urls[] = $url;
        $fallbackGroup = crawl_group_name($url);
        $profiles[$url] = template_profile_from_html($html, $url, $fallbackGroup);
        $urlToGroup[$url] = $profiles[$url]['content_type'] ?: $fallbackGroup;
        $say('  ↳ [' . count($urls) . "] {$url}");

        if (($maxDepth > 0 && $depth >= $maxDepth) || count($urls) >= $cap) continue;

        libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML($html);
        libxml_clear_errors();
        foreach ($doc->getElementsByTagName('a') as $a) {
            if ($shouldStop && $shouldStop()) break;
            $abs = resolve_url($url, $a->getAttribute('href'));
            if ($abs === null || isset($visited[$abs])) continue;
            $ph = parse_url($abs);
            if ($ph === false || empty($ph['host'])) continue;
            $ahost = strtolower($ph['host'] . (isset($ph['port']) ? ':' . $ph['port'] : ''));
            if ($ahost !== $host) continue;                              // same-origin only
            $ext = strtolower(pathinfo($ph['path'] ?? '', PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, CRAWL_SKIP_EXT, true)) continue;
            $visited[$abs] = true;
            $queue[] = [$abs, $depth + 1];
        }
    }

    $groupCount = count(array_unique(array_values($urlToGroup)));
    $say('   Discovered ' . count($urls) . " page URL(s) across $groupCount section(s) by crawling\n");
    return [$urls, $urlToGroup, $profiles];
}

/** Pick a deterministic, URL-diverse probe pool rather than the first N URLs. */
function representative_candidates(array $urls, int $limit = 12): array {
    $urls = array_values(array_unique($urls));
    $count = count($urls);
    if ($count <= $limit) return $urls;

    $chosen = [];
    foreach ([0, .25, .5, .75, 1] as $position) {
        $index = (int)round(($count - 1) * $position);
        $chosen[$urls[$index]] = true;
    }

    $byLength = $urls;
    usort($byLength, function (string $a, string $b): int {
        $aPath = (string)parse_url($a, PHP_URL_PATH);
        $bPath = (string)parse_url($b, PHP_URL_PATH);
        return strlen($aPath) <=> strlen($bPath) ?: strcmp($a, $b);
    });
    $chosen[$byLength[0]] = true;
    $chosen[$byLength[count($byLength) - 1]] = true;

    // A stable hash fill spreads the remaining probes without relying on
    // sitemap order and produces the same sample for identical URL sets.
    $byHash = $urls;
    usort($byHash, fn(string $a, string $b): int =>
        strcmp(hash('sha256', $a), hash('sha256', $b)));
    foreach ($byHash as $url) {
        if (count($chosen) >= $limit) break;
        $chosen[$url] = true;
    }

    return array_values(array_filter(
        $urls, fn(string $url): bool => isset($chosen[$url])
    ));
}

/**
 * Fetch representative probe pages concurrently. These are ordinary HTML
 * requests; they do not render pages or run axe-core.
 */
function fetch_template_profiles(array $urls, array $urlToGroup,
                                 array $knownProfiles = [], ?callable $log = null,
                                 ?callable $shouldStop = null): array {
    $profiles = $knownProfiles;
    $queue = [];
    foreach (array_values(array_unique($urls)) as $url) {
        if (!isset($profiles[$url])) $queue[] = $url;
    }
    if (!$queue) return $profiles;

    $say = function (string $message) use ($log): void {
        $log ? $log($message) : print($message . "\n");
    };
    $say('🔬 Comparing ' . count($queue) . ' candidate page template(s)…');

    $multi = curl_multi_init();
    $active = [];
    $next = 0;
    $concurrency = min(6, count($queue));

    $startOne = function (string $url) use ($multi, &$active): void {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
                                    . 'AppleWebKit/537.36 (KHTML, like Gecko) '
                                    . 'Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING       => '',
        ]);
        curl_multi_add_handle($multi, $ch);
        $id = is_object($ch) ? spl_object_id($ch) : (int)$ch;
        $active[$id] = ['handle' => $ch, 'url' => $url];
    };

    while ($next < $concurrency && (!$shouldStop || !$shouldStop())) {
        $startOne($queue[$next++]);
    }

    do {
        if ($shouldStop && $shouldStop()) {
            foreach ($active as $job) {
                curl_multi_remove_handle($multi, $job['handle']);
            }
            $active = [];
            break;
        }
        do {
            $status = curl_multi_exec($multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while ($info = curl_multi_info_read($multi)) {
            $ch = $info['handle'];
            $id = is_object($ch) ? spl_object_id($ch) : (int)$ch;
            $url = $active[$id]['url'];
            $body = curl_multi_getcontent($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $group = $urlToGroup[$url] ?? 'Pages';

            if ($info['result'] === CURLE_OK && $code < 400 && is_string($body)
                && preg_match('/<(!doctype|html|head|body|main|section|article)\b/i', $body)) {
                $profiles[$url] = template_profile_from_html($body, $url, $group);
            } else {
                $profiles[$url] = template_profile_from_url($url, $group);
                $say("    ⚠  Could not inspect {$url}; using URL structure only.");
            }

            curl_multi_remove_handle($multi, $ch);
            unset($active[$id]);
            if ($next < count($queue) && (!$shouldStop || !$shouldStop())) {
                $startOne($queue[$next++]);
            }
        }

        if ($running > 0) {
            $selected = curl_multi_select($multi, 0.5);
            if ($selected === -1) usleep(10000);
        }
    } while ($running > 0 || $active);

    curl_multi_close($multi);
    return $profiles;
}

/** Greedy structural clustering with a deterministic candidate order. */
function cluster_template_profiles(array $urls, array $profiles,
                                   float $threshold = 0.72): array {
    $clusters = [];
    foreach ($urls as $url) {
        $profile = $profiles[$url] ?? template_profile_from_url($url);
        $bestIndex = null;
        $bestSimilarity = -1.0;
        foreach ($clusters as $index => $cluster) {
            $sum = 0.0;
            foreach ($cluster as $member) {
                $sum += template_profile_similarity($profile, $profiles[$member]);
            }
            $similarity = $sum / count($cluster);
            if ($similarity >= $threshold && $similarity > $bestSimilarity) {
                $bestIndex = $index;
                $bestSimilarity = $similarity;
            }
        }
        if ($bestIndex === null) {
            $clusters[] = [$url];
        } else {
            $clusters[$bestIndex][] = $url;
        }
    }
    return $clusters;
}

/** Select a medoid, a structural counter-example, and an optional third outlier. */
function select_cluster_representatives(array $cluster, array $profiles,
                                        int $maximum): array {
    if (count($cluster) <= 2 || count($cluster) <= $maximum) return $cluster;

    $averageSimilarity = [];
    foreach ($cluster as $url) {
        $sum = 0.0;
        foreach ($cluster as $other) {
            if ($url === $other) continue;
            $sum += template_profile_similarity($profiles[$url], $profiles[$other]);
        }
        $averageSimilarity[$url] = $sum / max(1, count($cluster) - 1);
    }
    uasort($averageSimilarity, fn(float $a, float $b): int => $b <=> $a);
    $medoid = (string)array_key_first($averageSimilarity);
    $selected = [$medoid];

    $remaining = array_values(array_diff($cluster, $selected));
    usort($remaining, function (string $a, string $b) use ($medoid, $profiles): int {
        $aSimilarity = template_profile_similarity($profiles[$medoid], $profiles[$a]);
        $bSimilarity = template_profile_similarity($profiles[$medoid], $profiles[$b]);
        return $aSimilarity <=> $bSimilarity ?: strcmp($a, $b);
    });
    $selected[] = array_shift($remaining);

    if ($maximum >= 3 && $remaining) {
        $best = null;
        $bestDistance = -1.0;
        foreach ($remaining as $url) {
            $nearest = 1.0;
            foreach ($selected as $chosen) {
                $nearest = min(
                    $nearest,
                    template_profile_similarity($profiles[$url], $profiles[$chosen])
                );
            }
            $distance = 1.0 - $nearest;
            if ($distance > $bestDistance) {
                $best = $url;
                $bestDistance = $distance;
            }
        }
        // Two pages are enough when the cluster is extremely uniform.
        if ($best !== null && $bestDistance >= 0.12) $selected[] = $best;
    }

    $order = array_flip($cluster);
    usort($selected, fn(string $a, string $b): int => $order[$a] <=> $order[$b]);
    return $selected;
}

/** Apply a global scan cap without allowing the first sitemap group to starve others. */
function limit_urls_round_robin(array $urls, array $urlToGroup, ?int $maximum): array {
    if ($maximum === null || count($urls) <= $maximum) return array_values($urls);

    $queues = [];
    foreach ($urls as $url) {
        $queues[$urlToGroup[$url] ?? 'Other'][] = $url;
    }
    $selected = [];
    while (count($selected) < $maximum) {
        $added = false;
        foreach ($queues as &$queue) {
            if (!$queue) continue;
            $selected[] = array_shift($queue);
            $added = true;
            if (count($selected) >= $maximum) break;
        }
        unset($queue);
        if (!$added) break;
    }
    return $selected;
}

/**
 * Reduce discovered pages to a transparent, template-aware representative set.
 * Returns [selected URLs, selected group map, coverage metadata, profiles].
 */
function representative_sample(array $urls, array $urlToGroup, int $maximum,
                               ?int $maxUrls = null, array $knownProfiles = [],
                               ?callable $log = null,
                               ?callable $shouldStop = null): array {
    $groups = [];
    foreach ($urls as $url) {
        $groups[$urlToGroup[$url] ?? 'Other'][] = $url;
    }

    $candidates = [];
    foreach ($groups as $groupUrls) {
        foreach (representative_candidates($groupUrls) as $url) $candidates[$url] = true;
    }
    $profiles = fetch_template_profiles(
        array_keys($candidates), $urlToGroup, $knownProfiles, $log, $shouldStop
    );
    foreach (array_keys($candidates) as $url) {
        if (!isset($profiles[$url])) {
            $profiles[$url] = template_profile_from_url(
                $url, $urlToGroup[$url] ?? 'Pages'
            );
        }
    }

    $selected = [];
    $coverageGroups = [];
    foreach ($groups as $group => $groupUrls) {
        if (count($groupUrls) <= $maximum) {
            $groupSelected = $groupUrls;
            $clusters = cluster_template_profiles($groupUrls, $profiles);
        } else {
            $groupCandidates = array_values(array_filter(
                $groupUrls, fn(string $url): bool => isset($candidates[$url])
            ));
            $clusters = cluster_template_profiles($groupCandidates, $profiles);
            $groupSelected = [];
            foreach ($clusters as $cluster) {
                array_push(
                    $groupSelected,
                    ...select_cluster_representatives($cluster, $profiles, $maximum)
                );
            }
        }
        $groupSelected = array_values(array_unique($groupSelected));
        foreach ($groupSelected as $url) $selected[$url] = true;
        $coverageGroups[$group] = [
            'discovered' => count($groupUrls),
            'selected'   => count($groupSelected),
            'skipped'    => max(0, count($groupUrls) - count($groupSelected)),
            'template_skipped' => max(0, count($groupUrls) - count($groupSelected)),
            'limit_skipped' => 0,
            'templates'  => count($clusters),
        ];
    }

    $selectedUrls = array_values(array_filter(
        $urls, fn(string $url): bool => isset($selected[$url])
    ));
    $representativeCount = count($selectedUrls);
    $selectedUrls = limit_urls_round_robin($selectedUrls, $urlToGroup, $maxUrls);
    $selectedSet = array_fill_keys($selectedUrls, true);
    $selectedGroups = array_intersect_key($urlToGroup, $selectedSet);

    // Reconcile group counts if the global cap removed representatives.
    foreach ($coverageGroups as $group => &$stats) {
        $beforeLimit = $stats['selected'];
        $actual = 0;
        foreach ($selectedUrls as $url) {
            if (($urlToGroup[$url] ?? 'Other') === $group) $actual++;
        }
        $stats['selected'] = $actual;
        $stats['skipped'] = max(0, $stats['discovered'] - $actual);
        $stats['limit_skipped'] = max(0, $beforeLimit - $actual);
    }
    unset($stats);

    $coverage = [
        'enabled'       => true,
        'discovered'    => count($urls),
        'selected'      => count($selectedUrls),
        'skipped'       => max(0, count($urls) - count($selectedUrls)),
        'template_skipped' => max(0, count($urls) - $representativeCount),
        'limit_skipped' => max(0, $representativeCount - count($selectedUrls)),
        'content_types' => count($groups),
        'templates'     => array_sum(array_column($coverageGroups, 'templates')),
        'maximum'       => $maximum,
        'groups'        => $coverageGroups,
    ];
    return [$selectedUrls, $selectedGroups, $coverage, $profiles];
}

// ─────────────────────────────────────────────────────────────────────────────
//  axe-core engine via the Node runner (streamed NDJSON)
// ─────────────────────────────────────────────────────────────────────────────

const IMPACTS = ['critical', 'serious', 'moderate', 'minor'];

// Rules that are design decisions (contrast) rather than code fixes. These are
// reported separately as "out of scope" for a code-focused engagement. Edit
// this list to reclassify — everything not listed here is treated as "code".
const DESIGN_RULES = ['color-contrast', 'color-contrast-enhanced'];

/** Category for an axe rule id: 'design' (contrast) or 'code' (everything else). */
function rule_category(string $ruleId): string {
    return in_array($ruleId, DESIGN_RULES, true) ? 'design' : 'code';
}

/**
 * Check the runtime prerequisites. Returns a human-readable problem string,
 * or null if everything is in place. Shared by the CLI preflight() and the
 * web frontend so both report the same diagnostics.
 */
function preflight_problem(array $args): ?string {
    // Node present?
    $ver = trim((string)@shell_exec(escapeshellarg($args['node']) . ' --version 2>/dev/null'));
    if ($ver === '') {
        return "Node.js not found (looked for '{$args['node']}'). "
             . "Install Node 18+ and re-run, or pass --node=/path/to/node.";
    }
    // Runner present?
    if (!is_file($args['runner'])) {
        return "axe runner not found at {$args['runner']} (use --runner=PATH).";
    }
    // Dependencies installed?
    $nm = dirname($args['runner']) . '/node_modules/@axe-core/playwright';
    if (!is_dir($nm)) {
        return "Node dependencies missing. In " . dirname($args['runner']) . " run:\n"
             . "  npm install\n"
             . "  npx playwright install chromium";
    }
    return null;
}

function preflight(array $args): void {
    $problem = preflight_problem($args);
    if ($problem !== null) {
        fwrite(STDERR, "❌  " . str_replace("\n", "\n    ", $problem) . "\n");
        exit(1);
    }
}

/**
 * Launch the Node runner once and stream back NDJSON.
 * Returns [results(map url=>row), engineVersion].
 */
function scan_all(array $urls, array $urlToGroup, array $args, ?callable $onEvent = null, ?callable $shouldStop = null): array {
    $payload = [];
    foreach ($urls as $u) {
        $payload[] = ['url' => $u, 'group' => $urlToGroup[$u] ?? null];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'axe_urls_');
    file_put_contents($tmp, json_encode($payload));

    $cmd = implode(' ', array_map('escapeshellarg', [
        $args['node'], $args['runner'],
        '--input', $tmp,
        '--concurrency', (string)$args['concurrency'],
        '--tags', $args['tags'],
        '--timeout', (string)$args['timeout'],
    ]));

    if ($onEvent) {
        $onEvent(['phase' => 'scan-start', 'total' => count($urls),
                  'concurrency' => $args['concurrency'], 'tags' => $args['tags']]);
    } else {
        echo "⚡  Scanning " . count($urls) . " pages with axe-core "
           . "(concurrency {$args['concurrency']}, tags {$args['tags']}) …\n\n";
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes, dirname($args['runner']));
    if (!is_resource($proc)) {
        @unlink($tmp);
        fwrite(STDERR, "❌  Failed to launch the Node runner.\n");
        exit(1);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $results = [];
    $engine  = null;
    $buf     = '';
    $stopped = false;
    $open    = [1 => $pipes[1], 2 => $pipes[2]];

    $handleLine = function (string $line) use (&$results, &$engine, $onEvent): void {
        $line = trim($line);
        if ($line === '') return;
        $obj = json_decode($line, true);
        if (!is_array($obj)) return;
        $type = $obj['type'] ?? '';
        if ($type === 'result') {
            if ($engine === null && !empty($obj['engine'])) $engine = $obj['engine'];
            $results[$obj['url']] = $obj;
            if ($onEvent) {
                $onEvent([
                    'phase'   => 'page',
                    'done'    => count($results),
                    'url'     => $obj['url'],
                    'ok'      => $obj['ok'] ?? false,
                    'error'   => $obj['error'] ?? null,
                    'counts'  => $obj['counts'] ?? null,
                ]);
            }
        }
    };

    while ($open) {
        if ($shouldStop && $shouldStop()) {
            $stopped = true;
            proc_terminate($proc);
            break;
        }
        $read = $open; $w = null; $e = null;
        if (@stream_select($read, $w, $e, 1, 0) === false) break;
        foreach ($read as $stream) {
            $chunk = fread($stream, 65536);
            if ($chunk === '' || $chunk === false) {
                if (feof($stream)) {
                    $key = array_search($stream, $open, true);
                    if ($key !== false) { fclose($stream); unset($open[$key]); }
                }
                continue;
            }
            if ($stream === $pipes[2]) {
                fwrite(STDERR, $chunk);          // pass runner progress through
            } else {
                $buf .= $chunk;
                while (($nl = strpos($buf, "\n")) !== false) {
                    $handleLine(substr($buf, 0, $nl));
                    $buf = substr($buf, $nl + 1);
                }
            }
        }
    }
    if ($buf !== '') $handleLine($buf);

    // If we terminated the runner on a stop request, close its pipes so
    // proc_close() doesn't block waiting on the (now killed) child.
    foreach ($open as $stream) { @fclose($stream); }

    $code = proc_close($proc);
    @unlink($tmp);
    if (!$stopped && $code !== 0 && !$results) {
        fwrite(STDERR, "❌  Runner exited with code $code and produced no results.\n");
        exit(1);
    }
    return [$results, $engine, $stopped];
}

// ─────────────────────────────────────────────────────────────────────────────
//  Aggregation
// ─────────────────────────────────────────────────────────────────────────────

function aggregate(array $results): array {
    $tot = ['critical'=>0,'serious'=>0,'moderate'=>0,'minor'=>0,
            'violations'=>0,'incomplete'=>0];
    $pagesWithIssues = 0; $cleanPages = 0; $errorPages = 0; $okPages = 0;

    // rule id => [help, impact, helpUrl, category, pages, elements]
    $rules = [];
    $review = [];

    // Per-category (code / design) tallies of element instances by impact.
    $catBase = ['critical'=>0,'serious'=>0,'moderate'=>0,'minor'=>0,
                'violations'=>0, 'pagesWithIssues'=>0, 'uniqueRules'=>0];
    $catTotals = ['code'=>$catBase, 'design'=>$catBase];

    foreach ($results as $r) {
        if (empty($r['ok'])) { $errorPages++; continue; }
        $okPages++;
        $c = $r['counts'] ?? [];
        foreach (IMPACTS as $imp) $tot[$imp] += (int)($c[$imp] ?? 0);
        $tot['violations'] += (int)($c['violations'] ?? 0);
        $tot['incomplete'] += (int)($c['incomplete'] ?? 0);

        if ((int)($c['violations'] ?? 0) > 0) $pagesWithIssues++;
        else $cleanPages++;

        $pageCats = ['code'=>false, 'design'=>false];  // did this page hit each category?
        foreach (($r['violations'] ?? []) as $v) {
            $id  = $v['id'];
            $cat = rule_category($id);
            $imp = $v['impact'];
            $n   = (int)($v['nodeCount'] ?? 1);
            if (!isset($rules[$id])) {
                $rules[$id] = ['help'=>$v['help'],'impact'=>$imp,'helpUrl'=>$v['helpUrl'],
                               'category'=>$cat,'pages'=>0,'elements'=>0];
            }
            $rules[$id]['pages']++;
            $rules[$id]['elements'] += $n;
            if (isset($catTotals[$cat][$imp])) $catTotals[$cat][$imp] += $n;
            $catTotals[$cat]['violations'] += $n;
            $pageCats[$cat] = true;
        }
        foreach ($pageCats as $cat => $hit) {
            if ($hit) $catTotals[$cat]['pagesWithIssues']++;
        }
        foreach (($r['incomplete'] ?? []) as $v) {
            $id = $v['id'];
            if (!isset($review[$id])) {
                $review[$id] = ['help'=>$v['help'],'impact'=>$v['impact'],'helpUrl'=>$v['helpUrl'],
                                'category'=>rule_category($id),'pages'=>0,'elements'=>0];
            }
            $review[$id]['pages']++;
            $review[$id]['elements'] += (int)($v['nodeCount'] ?? 1);
        }
    }

    $impactRank = ['critical'=>0,'serious'=>1,'moderate'=>2,'minor'=>3,''=>4];
    $cmp = function ($a, $b) use ($impactRank) {
        return $b['pages'] <=> $a['pages']
            ?: ($impactRank[(string)$a['impact']] ?? 5) <=> ($impactRank[(string)$b['impact']] ?? 5)
            ?: $b['elements'] <=> $a['elements'];
    };
    uasort($rules, $cmp);
    uasort($review, $cmp);

    // Split the sorted rule map by category (order preserved).
    $codeRules = array_filter($rules, fn ($a) => $a['category'] === 'code');
    $designRules = array_filter($rules, fn ($a) => $a['category'] === 'design');
    $catTotals['code']['uniqueRules']   = count($codeRules);
    $catTotals['design']['uniqueRules'] = count($designRules);

    return [
        'totals' => $tot,
        'pagesWithIssues' => $pagesWithIssues,
        'cleanPages' => $cleanPages,
        'errorPages' => $errorPages,
        'okPages' => $okPages,
        'uniqueRules' => count($rules),
        'rules' => $rules,
        'codeRules' => $codeRules,
        'designRules' => $designRules,
        'catTotals' => $catTotals,
        'review' => $review,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
//  Snapshots + comparison (measure improvement between two runs)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * A stable, machine-readable snapshot of a run — the durable record used to
 * diff two scans. $meta carries run context (generatedAt, sitemap, tags,
 * engine, pages).
 */
function build_snapshot(array $agg, array $meta): array {
    $t   = $agg['totals'];
    $cat = $agg['catTotals'] ?? [];

    $rules = [];
    foreach (($agg['rules'] ?? []) as $id => $a) {
        $rules[$id] = [
            'help'     => $a['help'],
            'impact'   => $a['impact'],
            'category' => $a['category'] ?? rule_category($id),
            'pages'    => (int)$a['pages'],
            'elements' => (int)$a['elements'],
        ];
    }

    $cats = [];
    foreach (['code', 'design'] as $c) {
        $x = $cat[$c] ?? [];
        $cats[$c] = [
            'critical'        => (int)($x['critical'] ?? 0),
            'serious'         => (int)($x['serious'] ?? 0),
            'moderate'        => (int)($x['moderate'] ?? 0),
            'minor'           => (int)($x['minor'] ?? 0),
            'violations'      => (int)($x['violations'] ?? 0),
            'uniqueRules'     => (int)($x['uniqueRules'] ?? 0),
            'pagesWithIssues' => (int)($x['pagesWithIssues'] ?? 0),
        ];
    }

    return [
        'schema'          => 1,
        'generatedAt'     => (string)($meta['generatedAt'] ?? ''),
        'sitemap'         => (string)($meta['sitemap'] ?? ''),
        'tags'            => (string)($meta['tags'] ?? ''),
        'engine'          => $meta['engine'] ?? null,
        'pages'           => (int)($meta['pages'] ?? 0),
        'representativeScan' => !empty($meta['sampling']['enabled']),
        'discoveredPages' => (int)($meta['sampling']['discovered'] ?? $meta['pages'] ?? 0),
        'skippedPages'    => (int)($meta['sampling']['skipped'] ?? 0),
        'detectedTemplates' => isset($meta['sampling']['templates'])
            ? (int)$meta['sampling']['templates'] : null,
        'pagesWithIssues' => (int)$agg['pagesWithIssues'],
        'cleanPages'      => (int)$agg['cleanPages'],
        'errorPages'      => (int)$agg['errorPages'],
        'totals'          => [
            'critical'   => (int)$t['critical'], 'serious' => (int)$t['serious'],
            'moderate'   => (int)$t['moderate'], 'minor'   => (int)$t['minor'],
            'violations' => (int)$t['violations'], 'incomplete' => (int)$t['incomplete'],
        ],
        'categories'      => $cats,
        'rules'           => $rules,
    ];
}

/**
 * Diff two snapshots (baseline vs current). Returns per-category deltas and a
 * per-rule status map: fixed | new | improved | worse | unchanged.
 */
function compare_snapshots(array $base, array $cur): array {
    $catDelta = [];
    foreach (['code', 'design'] as $c) {
        $b = (int)($base['categories'][$c]['violations'] ?? 0);
        $n = (int)($cur['categories'][$c]['violations'] ?? 0);
        $rb = (int)($base['categories'][$c]['uniqueRules'] ?? 0);
        $rn = (int)($cur['categories'][$c]['uniqueRules'] ?? 0);
        $catDelta[$c] = [
            'base' => $b, 'cur' => $n, 'delta' => $n - $b,
            'rulesBase' => $rb, 'rulesCur' => $rn, 'rulesDelta' => $rn - $rb,
        ];
    }

    $baseRules = $base['rules'] ?? [];
    $curRules  = $cur['rules'] ?? [];
    $ids = array_unique(array_merge(array_keys($baseRules), array_keys($curRules)));
    $counts = ['fixed'=>0, 'new'=>0, 'improved'=>0, 'worse'=>0, 'unchanged'=>0];
    $rules = [];
    foreach ($ids as $id) {
        $b = $baseRules[$id] ?? null;
        $n = $curRules[$id] ?? null;
        $be = $b ? (int)$b['elements'] : 0;
        $ne = $n ? (int)$n['elements'] : 0;
        if     ($b && !$n) $status = 'fixed';
        elseif (!$b && $n) $status = 'new';
        elseif ($ne < $be) $status = 'improved';
        elseif ($ne > $be) $status = 'worse';
        else               $status = 'unchanged';
        $counts[$status]++;
        $rules[$id] = [
            'help'     => $n['help'] ?? $b['help'] ?? $id,
            'impact'   => $n['impact'] ?? $b['impact'] ?? null,
            'category' => $n['category'] ?? $b['category'] ?? rule_category($id),
            'base'     => $be, 'cur' => $ne, 'delta' => $ne - $be,
            'status'   => $status,
        ];
    }
    // Order: changed rules first (fixed, worse, new, improved), then unchanged;
    // within that, by magnitude of change.
    $rank = ['fixed'=>0, 'worse'=>1, 'new'=>2, 'improved'=>3, 'unchanged'=>4];
    uasort($rules, fn($a, $b) =>
        ($rank[$a['status']] <=> $rank[$b['status']])
        ?: (abs($b['delta']) <=> abs($a['delta'])));

    return [
        'baseGeneratedAt' => (string)($base['generatedAt'] ?? ''),
        'baseSitemap'     => (string)($base['sitemap'] ?? ''),
        'categories'      => $catDelta,
        'totalsDelta'     => (int)($cur['totals']['violations'] ?? 0)
                           - (int)($base['totals']['violations'] ?? 0),
        'ruleCounts'      => $counts,
        'rules'           => $rules,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
//  HTML report helpers
// ─────────────────────────────────────────────────────────────────────────────

function impact_color(?string $impact): string {
    switch ($impact) {
        case 'critical': return '#cf4a3a';
        case 'serious':  return '#d97a2b';
        case 'moderate': return '#d99a2b';
        case 'minor':    return '#2a78d6';
        default:         return '#9a958c';
    }
}

/**
 * Darker impact shades for COLOURED TEXT on the light theme. The vivid
 * impact_color() values are tuned for white-on-colour badges; as text on a
 * white background several of them fall below WCAG contrast, so number cells
 * and big scores use these higher-contrast variants instead.
 */
function impact_text_color(?string $impact): string {
    switch ($impact) {
        case 'critical': return '#c23a2c';
        case 'serious':  return '#b25f18';
        case 'moderate': return '#a9761b';
        case 'minor':    return '#2a78d6';
        default:         return '#888888';
    }
}

function impact_badge(?string $impact): string {
    $c = impact_color($impact);
    $label = $impact ? ucfirst($impact) : 'n/a';
    return "<span style=\"background:$c;color:#fff;padding:2px 8px;border-radius:12px;"
         . "font-weight:700;font-size:0.72rem;text-transform:capitalize\">$label</span>";
}

function count_badge(int $n, string $color): string {
    $dim = $n === 0 ? 'opacity:.35;' : '';
    return "<span style=\"$dim color:$color;font-weight:700\">$n</span>";
}

/** The four impact cards (element-instance counts) for one issue set. */
function impact_cards(array $totals): string {
    $cards = [
        ['Critical', (int)($totals['critical'] ?? 0), impact_text_color('critical')],
        ['Serious',  (int)($totals['serious']  ?? 0), impact_text_color('serious')],
        ['Moderate', (int)($totals['moderate'] ?? 0), impact_text_color('moderate')],
        ['Minor',    (int)($totals['minor']    ?? 0), impact_text_color('minor')],
    ];
    $html = '';
    foreach ($cards as [$label, $n, $color]) {
        $html .= <<<CARD

      <div class="card">
        <div class="card-label">$label</div>
        <div class="card-score" style="color:$color">$n</div>
        <div class="card-sub">element instances</div>
      </div>
CARD;
    }
    return "<div class=\"cards\">$html</div>";
}

/** A ranked rule table for one issue set (rules already sorted), or an empty note. */
function issues_table(array $rules, int $totalPages, string $emptyMsg): string {
    if (!$rules) {
        return "<p class=\"scope-empty\">$emptyMsg</p>";
    }
    $rows = '';
    foreach ($rules as $id => $a) {
        $help   = htmlspecialchars($a['help']);
        $idEsc  = htmlspecialchars($id);
        $url    = htmlspecialchars($a['helpUrl']);
        $title  = $url !== ''
            ? "<a href=\"$url\" target=\"_blank\" rel=\"noopener\">$help</a>"
            : $help;
        $pct    = round($a['pages'] / max(1, $totalPages) * 100);
        $barW   = max(2, $pct);
        $color  = impact_color($a['impact']);
        $rows .= "<tr>"
               . "<td class=\"opp-title\">$title<div class=\"rule-id\">$idEsc</div></td>"
               . "<td>" . impact_badge($a['impact']) . "</td>"
               . "<td><div class=\"pgbar\"><div class=\"pgfill\" style=\"width:{$barW}%;background:$color\"></div>"
               . "<span class=\"pgtext\">{$a['pages']}/{$totalPages} ({$pct}%)</span></div></td>"
               . "<td>{$a['elements']}</td></tr>";
    }
    return <<<HTML
<div class="table-wrap" style="margin-top:10px">
  <table>
    <thead>
      <tr><th style="text-align:left">Rule</th><th>Impact</th>
          <th>Pages affected</th><th>Total elements</th></tr>
    </thead>
    <tbody>$rows</tbody>
  </table>
</div>
HTML;
}

/**
 * One full tab panel for a category ('code' or 'design'), composing every
 * section — summary cards, rules table, by-sitemap-group, needs-manual-review
 * and the per-page results — all filtered to that category.
 */
function tab_panel(string $category, array $agg, array $results,
                   array $urlToGroup, int $totalPages, bool $active): string {
    $cat     = $agg['catTotals'][$category] ?? [];
    $rules   = $category === 'design' ? ($agg['designRules'] ?? []) : ($agg['codeRules'] ?? []);
    $pwi     = (int)($cat['pagesWithIssues'] ?? 0);
    $uniq    = (int)($cat['uniqueRules'] ?? 0);
    $errs    = $category === 'code' ? (int)($agg['errorPages'] ?? 0) : 0;
    $errLine = $errs > 0 ? " &nbsp;|&nbsp; ⚠ {$errs} page(s) failed to load" : '';

    if ($category === 'design') {
        $intro   = 'Colour-contrast issues that require <strong>design decisions</strong> (palette, tokens). '
                 . 'These sit outside the current code-fix scope and are collected here for your design team.';
        $emptyRules = 'No colour-contrast issues detected — nothing to hand to the design team.';
    } else {
        $intro   = 'Issues we can resolve in the site’s <strong>markup and templates</strong> — the focus of this engagement.';
        $emptyRules = 'No automated code-side WCAG violations detected. Manual testing is still required for full coverage.';
    }

    $cards   = impact_cards($cat);
    $table   = issues_table($rules, $totalPages, $emptyRules);
    $group   = group_breakdown($results, $urlToGroup, $category);
    $review  = review_table($agg, $totalPages, $category);
    $detail  = results_section($results, $urlToGroup, $category);

    $hidden = $active ? '' : ' hidden';
    return <<<HTML
<section class="tab-panel" id="panel-$category"$hidden role="tabpanel">
  <p class="scope-note">$intro</p>

  <div class="section-title">Summary</div>
  $cards
  <div class="stats">
    <span><strong style="color:#c23a2c">$pwi</strong> / $totalPages pages affected</span>
    <span><strong>$uniq</strong> unique rules</span>$errLine
  </div>

  <div class="section-title">Top Issues (by pages affected)</div>
  $table
  $group
  $review
  $detail
</section>
HTML;
}

function review_table(array $agg, int $totalPages, string $category): string {
    $review = array_filter($agg['review'] ?? [], fn ($a) => ($a['category'] ?? 'code') === $category);
    if (!$review) return '';
    $rows = '';
    foreach (array_slice($review, 0, 15, true) as $id => $a) {
        $help  = htmlspecialchars($a['help']);
        $url   = htmlspecialchars($a['helpUrl']);
        $idEsc = htmlspecialchars($id);
        $title = $url !== ''
            ? "<a href=\"$url\" target=\"_blank\" rel=\"noopener\">$help</a>"
            : $help;
        $pct   = round($a['pages'] / max(1, $totalPages) * 100);
        $barW  = max(2, $pct);
        $rows .= "<tr><td class=\"opp-title\">$title<div class=\"rule-id\">$idEsc</div></td>"
               . "<td><div class=\"pgbar\"><div class=\"pgfill\" style=\"width:{$barW}%;background:#888888\"></div>"
               . "<span class=\"pgtext\">{$a['pages']}/{$totalPages} ({$pct}%)</span></div></td>"
               . "<td>{$a['elements']}</td></tr>";
    }
    return <<<HTML

<div class="section-title">Needs Manual Review (axe could not decide)</div>
<div class="table-wrap" style="margin-top:10px">
  <table>
    <thead><tr><th style="text-align:left">Check</th>
        <th>Pages affected</th><th>Total elements</th></tr></thead>
    <tbody>$rows</tbody>
  </table>
</div>
HTML;
}

function group_breakdown(array $results, array $urlToGroup, string $category): string {
    $groups = [];
    $anyIssues = false;
    foreach ($results as $r) {
        if (empty($r['ok'])) continue;
        $g = $urlToGroup[$r['url']] ?? 'Other';
        if (!isset($groups[$g])) {
            $groups[$g] = ['pages'=>0,'violations'=>0,'critical'=>0,'serious'=>0];
        }
        $groups[$g]['pages']++;
        // Tally only this category's violations (element instances) for the group.
        foreach (($r['violations'] ?? []) as $v) {
            if (rule_category($v['id']) !== $category) continue;
            $n = (int)($v['nodeCount'] ?? 1);
            $groups[$g]['violations'] += $n;
            if ($v['impact'] === 'critical') $groups[$g]['critical'] += $n;
            elseif ($v['impact'] === 'serious') $groups[$g]['serious'] += $n;
            $anyIssues = true;
        }
    }
    if (count($groups) <= 1 || !$anyIssues) return '';
    ksort($groups);

    $rows = '';
    foreach ($groups as $g => $d) {
        $gEsc = htmlspecialchars($g);
        $avg  = $d['pages'] ? round($d['violations'] / $d['pages'], 1) : 0;
        $avgColor = $avg == 0 ? '#24824a' : ($avg <= 5 ? '#a9761b' : '#c23a2c');
        $rows .= "<tr><td class=\"gname\">$gEsc</td><td>{$d['pages']}</td>"
               . "<td>{$d['violations']}</td>"
               . "<td>" . count_badge($d['critical'], impact_text_color('critical')) . "</td>"
               . "<td>" . count_badge($d['serious'], impact_text_color('serious')) . "</td>"
               . "<td><span style=\"color:$avgColor;font-weight:700\">$avg</span></td></tr>";
    }
    return <<<HTML

<div class="section-title">By Sitemap Group</div>
<div class="table-wrap" style="margin-top:10px">
  <table>
    <thead><tr><th>Sitemap group</th><th>Pages</th><th>Total issues</th>
        <th>Critical</th><th>Serious</th><th>Avg / page</th></tr></thead>
    <tbody>$rows</tbody>
  </table>
</div>
HTML;
}

/**
 * Unified per-page results table. Every page is one row showing its impact
 * counts; rows that have violations are clickable and expand an inline detail
 * row listing each issue (the old "Issues Per Page" view, folded in here).
 */
function results_section(array $results, array $urlToGroup, string $category): string {
    $hasGroups = count(array_unique(array_values($urlToGroup))) > 1;
    $groupHead = $hasGroups ? '<th class="th-left" onclick="sortTable(this)">Group</th>' : '';
    $colspan   = $hasGroups ? 9 : 8;   // every column, for the detail row
    $rank = ['critical'=>0,'serious'=>1,'moderate'=>2,'minor'=>3];
    $rows = '';
    $i = 0;
    foreach ($results as $r) {
        $i++;
        $url    = $r['url'];
        $urlEsc = htmlspecialchars($url);
        $short  = htmlspecialchars(preg_replace('#^https?://#', '', $url));
        $shortLc= htmlspecialchars(strtolower(preg_replace('#^https?://#', '', $url)));
        $gName  = htmlspecialchars($urlToGroup[$url] ?? '');
        $g      = $hasGroups ? "<td class=\"gname\" data-sort=\"$gName\">$gName</td>" : '';

        if (empty($r['ok'])) {
            $err = htmlspecialchars(mb_substr((string)($r['error'] ?? 'error'), 0, 120));
            $rows .= "<tr class=\"error-row\"><td class=\"num\" data-sort=\"$i\">$i</td>"
                   . "<td class=\"url-cell\" data-sort=\"$shortLc\"><a href=\"$urlEsc\" target=\"_blank\" rel=\"noopener\">$short</a></td>"
                   . "$g<td colspan=\"6\" style=\"color:#c23a2c;font-size:0.72rem;text-align:left\">⚠ $err</td></tr>";
            continue;
        }

        // Category-filtered per-page tallies (element instances).
        $viol = array_values(array_filter($r['violations'] ?? [],
            fn($v) => rule_category($v['id']) === $category));
        $cnts = ['critical'=>0,'serious'=>0,'moderate'=>0,'minor'=>0];
        $total = 0;
        foreach ($viol as $v) {
            $n = (int)($v['nodeCount'] ?? 1);
            $total += $n;
            if (isset($cnts[$v['impact']])) $cnts[$v['impact']] += $n;
        }
        $incomplete = 0;
        foreach (($r['incomplete'] ?? []) as $v) {
            if (rule_category($v['id']) === $category) $incomplete += (int)($v['nodeCount'] ?? 1);
        }
        $cell = fn($k, $col) => '<td data-sort="' . $cnts[$k] . '">'
            . count_badge($cnts[$k], $col) . '</td>';
        $totColor = $total === 0 ? '#24824a' : '#1a1a1a';

        // Per-page issue list (shown in the expandable detail row).
        usort($viol, fn($a, $b) =>
            ($rank[$a['impact']] ?? 9) <=> ($rank[$b['impact']] ?? 9)
            ?: $b['nodeCount'] <=> $a['nodeCount']);
        $lis = '';
        foreach ($viol as $v) {
            $help = htmlspecialchars($v['help']);
            $url2 = htmlspecialchars($v['helpUrl']);
            $name = $url2 !== ''
                ? "<a href=\"$url2\" target=\"_blank\" rel=\"noopener\">$help</a>" : $help;
            $cnt  = (int)($v['nodeCount'] ?? 1);
            $cntS = $cnt > 1 ? " <span class=\"opp-savings\">$cnt elements</span>" : '';
            $sample = '';
            if (!empty($v['samples'][0]['target'])) {
                $sel = htmlspecialchars(mb_substr($v['samples'][0]['target'], 0, 80));
                $sample = "<div class=\"sel\">$sel</div>";
            }
            $lis .= "<li>" . impact_badge($v['impact']) . " $name$cntS$sample</li>";
        }

        $expandable = $total > 0 && $lis !== '';
        $caret   = $expandable ? '<span class="caret">▸</span>' : '';
        $rowAttr = $expandable ? ' class="row expandable" onclick="toggleRow(this)"' : '';

        $rows .= "<tr$rowAttr><td class=\"num\" data-sort=\"$i\">$caret$i</td>"
               . "<td class=\"url-cell\" data-sort=\"$shortLc\"><a href=\"$urlEsc\" target=\"_blank\" rel=\"noopener\" onclick=\"event.stopPropagation()\">$short</a></td>"
               . "$g"
               . $cell('critical', impact_text_color('critical'))
               . $cell('serious',  impact_text_color('serious'))
               . $cell('moderate', impact_text_color('moderate'))
               . $cell('minor',    impact_text_color('minor'))
               . "<td data-sort=\"$total\" style=\"color:$totColor;font-weight:700\">$total</td>"
               . "<td data-sort=\"$incomplete\">" . count_badge($incomplete, '#888888') . "</td></tr>";
        if ($expandable) {
            $rows .= "<tr class=\"detail-row\" hidden><td colspan=\"$colspan\">"
                   . "<ul class=\"opp-list\">$lis</ul></td></tr>";
        }
    }
    return <<<HTML

<div class="section-title" id="results-$category">Results
  <span class="hint-inline">— click a row with issues to see the details, or a column header to sort</span></div>
<div class="table-wrap">
  <table class="sortable">
    <thead><tr>
      <th onclick="sortTable(this)">#</th>
      <th class="th-left" onclick="sortTable(this)">URL</th>$groupHead
      <th onclick="sortTable(this)">Critical</th><th onclick="sortTable(this)">Serious</th>
      <th onclick="sortTable(this)">Moderate</th><th onclick="sortTable(this)">Minor</th>
      <th onclick="sortTable(this)">Total</th><th onclick="sortTable(this)">Review</th>
    </tr></thead>
    <tbody>$rows</tbody>
  </table>
</div>
HTML;
}

/** "Changes since baseline" block, rendered above the tabs when comparing. */
function comparison_section(array $diff, bool $client = false): string {
    $fmtDelta = function (int $d): string {
        if ($d < 0) return '<span class="delta good">▼ ' . abs($d) . '</span>';
        if ($d > 0) return '<span class="delta bad">▲ ' . $d . '</span>';
        return '<span class="delta flat">±0</span>';
    };
    $tile = function (string $label, array $d) use ($fmtDelta): string {
        $delta = $fmtDelta((int)$d['delta']);
        return "<div class=\"diff-tile\"><div class=\"rm-label\">$label</div>"
             . "<div class=\"diff-nums\"><span class=\"was\">{$d['base']}</span>"
             . "<span class=\"arrow\">→</span><strong>{$d['cur']}</strong> $delta</div></div>";
    };

    $codeTile   = $tile('Code issues (in scope)', $diff['categories']['code']);
    $designTile = $tile('Design issues', $diff['categories']['design']);
    $c = $diff['ruleCounts'];
    $baseLabel = htmlspecialchars($diff['baseGeneratedAt'] !== '' ? $diff['baseGeneratedAt'] : 'the baseline');

    $rows = '';
    foreach ($diff['rules'] as $id => $r) {
        if ($r['status'] === 'unchanged') continue;
        $idEsc = htmlspecialchars($id);
        $help  = htmlspecialchars($r['help']);
        $catBadge = $r['category'] === 'design'
            ? '<span class="scope-tag out">Design</span>'
            : '<span class="scope-tag in">Code</span>';
        $rows .= "<tr><td class=\"opp-title\">$help<div class=\"rule-id\">$idEsc</div></td>"
               . "<td>$catBadge</td><td>{$r['base']}</td><td>{$r['cur']}</td>"
               . '<td>' . $fmtDelta((int)$r['delta']) . '</td>'
               . "<td><span class=\"diff-status s-{$r['status']}\">{$r['status']}</span></td></tr>";
    }
    $table = $rows === ''
        ? '<p class="scope-empty">No rule-level changes since the baseline.</p>'
        : "<div class=\"table-wrap\" style=\"margin-top:10px\"><table>"
        . "<thead><tr><th style=\"text-align:left\">Rule</th><th>Scope</th>"
        . "<th>Baseline</th><th>Now</th><th>&Delta;</th><th>Status</th></tr></thead>"
        . "<tbody>$rows</tbody></table></div>";

    $fixed = (int)$c['fixed']; $newc = (int)$c['new'];
    $improved = (int)$c['improved']; $worse = (int)$c['worse'];
    $heading = $client ? 'Progress since your last review' : 'Changes since baseline';
    return <<<HTML
<section class="diff-section">
  <div class="section-title">$heading <span class="hint-inline">— compared with $baseLabel</span></div>
  <div class="diff-tiles">
    $codeTile
    $designTile
  </div>
  <div class="stats">
    <span><strong style="color:#24824a">$fixed</strong> rules fixed</span>
    <span><strong style="color:#24824a">$improved</strong> improved</span>
    <span><strong style="color:#c23a2c">$newc</strong> new</span>
    <span><strong style="color:#c23a2c">$worse</strong> worse</span>
  </div>
  $table
</section>
HTML;
}

/**
 * Plain-language title + one-line recommendation for a rule, for the
 * client-facing report. Falls back to axe's own help text for rules not in
 * the curated map. Keep entries short and non-technical.
 */
function client_finding(string $ruleId, string $axeHelp): array {
    static $map = [
        'image-alt'          => ['Images missing alternative text', 'Add descriptive alt text so screen-reader users know what each image shows.'],
        'color-contrast'     => ['Low colour contrast', 'Increase the contrast between text and its background so it is easy to read.'],
        'color-contrast-enhanced' => ['Low colour contrast (AAA)', 'Raise text/background contrast to the enhanced (AAA) level.'],
        'link-name'          => ['Links without a clear label', 'Give every link meaningful text that describes where it goes.'],
        'button-name'        => ['Buttons without a label', 'Ensure each button has a clear, descriptive name.'],
        'label'              => ['Form fields without labels', 'Associate a visible label with each form field.'],
        'landmark-one-main'  => ['Missing main landmark', 'Wrap each page’s primary content in a <main> landmark.'],
        'region'             => ['Content outside landmarks', 'Place all content inside landmark regions (header, nav, main, footer).'],
        'heading-order'      => ['Skipped heading levels', 'Use headings in order (h1 → h2 → h3) so the page outline is logical.'],
        'page-has-heading-one' => ['Missing top-level heading', 'Give each page a single, descriptive <h1>.'],
        'html-has-lang'      => ['Page language not set', 'Set the page language (e.g. lang="en") so assistive tech reads it correctly.'],
        'document-title'     => ['Missing page title', 'Give every page a unique, descriptive title.'],
        'duplicate-id'       => ['Duplicate element IDs', 'Make element IDs unique so assistive tech and scripts behave predictably.'],
        'duplicate-id-active' => ['Duplicate IDs on interactive elements', 'Make IDs unique, especially on links, buttons and form fields.'],
        'list'               => ['Malformed lists', 'Use proper list markup so grouped items are announced as a list.'],
        'listitem'           => ['List items outside a list', 'Ensure list items sit inside a proper <ul>/<ol>.'],
        'aria-required-attr' => ['Incomplete ARIA attributes', 'Provide the ARIA attributes each component needs to work with assistive tech.'],
        'aria-required-children' => ['Incomplete ARIA structure', 'Give ARIA components their required child roles.'],
        'link-in-text-block' => ['Links not distinguishable from text', 'Make links visually distinct from surrounding text (not by colour alone).'],
        'aria-hidden-focus'  => ['Hidden elements still focusable', 'Keep hidden content out of the keyboard tab order.'],
        'frame-title'        => ['Frames without a title', 'Give each iframe a descriptive title.'],
    ];
    return isset($map[$ruleId])
        ? ['title' => $map[$ruleId][0], 'rec' => $map[$ruleId][1]]
        : ['title' => $axeHelp, 'rec' => 'Review and resolve the issues flagged for this check.'];
}

/**
 * Render findings grouped by severity as short, client-friendly lists. Caps
 * each severity to $cap distinct issues and summarises the remainder.
 */
function findings_by_severity(array $rules, int $cap = 5): string {
    $buckets = ['critical'=>[], 'serious'=>[], 'moderate'=>[], 'minor'=>[]];
    foreach ($rules as $id => $a) {
        $imp = $a['impact'] ?? 'minor';
        if (!isset($buckets[$imp])) $imp = 'minor';
        $buckets[$imp][$id] = $a;
    }
    $labels = ['critical'=>'Critical', 'serious'=>'Serious', 'moderate'=>'Moderate', 'minor'=>'Minor'];
    $html = '';
    foreach ($buckets as $imp => $set) {
        if (!$set) continue;
        $items = ''; $shown = 0;
        foreach ($set as $id => $a) {
            if ($shown >= $cap) break;
            $f     = client_finding($id, $a['help'] ?? $id);
            $title = htmlspecialchars($f['title']);
            $rec   = htmlspecialchars($f['rec']);
            $url   = htmlspecialchars($a['helpUrl'] ?? '');
            $pages = (int)($a['pages'] ?? 0);
            $pageStr = $pages > 0 ? "<span class=\"finding-pages\">on $pages page" . ($pages === 1 ? '' : 's') . '</span>' : '';
            $learn = $url !== '' ? " <a href=\"$url\" target=\"_blank\" rel=\"noopener\">Learn more →</a>" : '';
            $items .= "<li class=\"finding\"><div class=\"finding-title\">$title $pageStr</div>"
                    . "<div class=\"finding-rec\">$rec$learn</div></li>";
            $shown++;
        }
        $more = count($set) - $shown;
        $moreLine = $more > 0
            ? "<li class=\"finding-more\">+ $more more {$labels[$imp]} item" . ($more === 1 ? '' : 's') . '</li>'
            : '';
        $color = impact_color($imp);
        $html .= "<div class=\"sev-group\"><div class=\"sev-head\">"
               . "<span class=\"sev-dot\" style=\"background:$color\"></span>{$labels[$imp]}"
               . "<span class=\"sev-count\">" . count($set) . "</span></div>"
               . "<ul class=\"finding-list\">$items$moreLine</ul></div>";
    }
    return $html !== '' ? $html : '<p class="scope-empty">No issues found in this area.</p>';
}

/** Explain reduced scan scope whenever representative template sampling is active. */
function sampling_coverage_section(array $sampling): string {
    if (empty($sampling['enabled'])) return '';

    $rows = '';
    foreach (($sampling['groups'] ?? []) as $group => $stats) {
        $groupEsc = htmlspecialchars((string)$group);
        $discovered = (int)($stats['discovered'] ?? 0);
        $templates = (int)($stats['templates'] ?? 0);
        $selected = (int)($stats['selected'] ?? 0);
        $templateSkipped = (int)($stats['template_skipped'] ?? $stats['skipped'] ?? 0);
        $limitSkipped = (int)($stats['limit_skipped'] ?? 0);
        $rows .= <<<HTML

      <tr>
        <td class="gname">$groupEsc</td>
        <td>$discovered</td>
        <td>$templates</td>
        <td>$selected</td>
        <td>$templateSkipped</td>
        <td>$limitSkipped</td>
      </tr>
HTML;
    }

    $maximum = (int)($sampling['maximum'] ?? 3);
    return <<<HTML

<section class="sampling-coverage">
  <div class="section-title">Representative Scan Coverage</div>
  <div class="sampling-note">
    <strong>Template-aware sampling is active.</strong>
    Findings summarize the selected representative pages, not every discovered URL.
    Up to $maximum structurally diverse pages were selected from each detected template.
  </div>
  <div class="table-wrap coverage-table">
    <table>
      <thead><tr><th>Content type</th><th>Discovered</th><th>Templates</th><th>Tested</th><th>Template duplicates</th><th>Scan limit</th></tr></thead>
      <tbody>$rows</tbody>
    </table>
  </div>
</section>
HTML;
}

/** One-line plain-language verdict derived from the totals. */
function verdict_line(array $agg): string {
    $total = (int)($agg['totals']['violations'] ?? 0);
    $code  = $agg['catTotals']['code'] ?? [];
    $high  = (int)($code['critical'] ?? 0) + (int)($code['serious'] ?? 0);
    if ($total === 0) return 'No automated accessibility issues were detected — a strong result. Manual checks are still recommended for full coverage.';
    if ($high === 0)  return 'A solid foundation — the recommended fixes are mostly moderate and quick to address.';
    if ($high <= 3)   return 'Good overall, with a few high-priority fixes recommended below.';
    return 'Several high-priority accessibility fixes are recommended — start with the Critical and Serious items below.';
}

function build_html(array $results, array $urlToGroup, array $agg,
                    string $sitemapUrl, string $generatedAt,
                    string $tags, ?string $engine, ?array $diff = null,
                    array $sampling = []): string {
    $totalPages = count($results);
    $cat        = $agg['catTotals'] ?? ['code'=>[], 'design'=>[]];

    // Two tab panels — each carries its own full set of sections, filtered to
    // that category ('code' = in scope, 'design' = out of scope / contrast).
    $codePanel   = tab_panel('code',   $agg, $results, $urlToGroup, $totalPages, true);
    $designPanel = tab_panel('design', $agg, $results, $urlToGroup, $totalPages, false);

    $codeViol   = (int)($cat['code']['violations'] ?? 0);
    $designViol = (int)($cat['design']['violations'] ?? 0);

    $diffHtml  = $diff ? comparison_section($diff) : '';
    $coverageHtml = sampling_coverage_section($sampling);
    $pagesLabel = !empty($sampling['enabled']) ? 'Representative pages tested' : 'Pages tested';
    $sitemapEsc= htmlspecialchars($sitemapUrl);
    $tagsEsc   = htmlspecialchars($tags);
    $stdLabel  = htmlspecialchars(standard_label($tags));
    $engineEsc = htmlspecialchars($engine ?? 'axe-core');

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Accessibility Report — $generatedAt</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700&family=Source+Sans+3:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
  /* ── Website Health Check report theme (teal) ── */
  :root {
    --ink: #0F1E33; --body: #33415C; --muted: #64748B; --soft: #94A3B8;
    --line: #E6EAF1; --line-strong: #C9D4E5; --bg: #ffffff; --bg-soft: #F5F7FA;
    --accent: #0D8A7E; --accent-tint: #E6F4F2; --accent-line: #BFE3DE;
    --good: #1F9D5B; --warn: #E3A11F; --bad: #D64541;
  }
  *, *::before, *::after { box-sizing: border-box; }
  body  { font-family: 'Source Sans 3', system-ui, Helvetica, Arial, sans-serif;
          background: var(--bg-soft); color: var(--body); margin: 0; padding: 0 28px 40px;
          line-height: 1.55; }
  .brandbar { display: flex; align-items: center; gap: 14px; padding: 18px 0 16px;
              margin-bottom: 24px; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .brandbar .logo { width: 30px; height: 30px; border-radius: 50%; flex: none;
    background: conic-gradient(var(--good) 0 76%, var(--line) 76% 100%);
    display: grid; place-items: center; }
  .brandbar .logo::before { content: ''; width: 20px; height: 20px; border-radius: 50%;
    background: var(--bg-soft); }
  .brandbar .brandname { font-family: 'Poppins', sans-serif; font-weight: 700;
    font-size: 17px; color: var(--ink); }
  .brandbar .brandctx { color: var(--soft); font-size: 13px; }
  .brandbar .sp { flex: 1; }
  h1    { font-family: 'Poppins', sans-serif; font-size: 1.6rem; margin: 6px 0 4px; color: var(--ink); }
  .meta { font-size: 0.8rem; color: var(--muted); margin-bottom: 22px; line-height: 1.6; }
  .meta strong { color: var(--ink); }

  /* friendly run-metadata card row */
  .report-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
                 gap: 12px; margin: 14px 0 26px; }
  .rm-item { background: var(--bg); border: 1px solid var(--line); border-radius: 12px;
             padding: 12px 16px; min-width: 0; }
  .rm-label { font-size: 0.68rem; text-transform: uppercase; letter-spacing: .07em;
              color: var(--soft); font-weight: 600; }
  .rm-value { font-family: 'Poppins', sans-serif; font-weight: 600; color: var(--ink);
              font-size: 0.95rem; margin-top: 3px; overflow-wrap: anywhere; }
  .rm-site { grid-column: 1 / -1; }
  .rm-site .rm-value { word-break: break-all; }
  .rm-value a { color: var(--accent); text-decoration: none; }
  .rm-value a:hover { text-decoration: underline; }

  /* tabs */
  .tabs { display: flex; gap: 6px; border-bottom: 2px solid var(--line);
          margin: 26px 0 4px; flex-wrap: wrap; }
  .tab { font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 0.92rem;
         cursor: pointer; background: none; border: 0; color: var(--muted);
         padding: 11px 18px; border-radius: 10px 10px 0 0; margin-bottom: -2px;
         border-bottom: 2px solid transparent; transition: color .15s, border-color .15s; }
  .tab:hover { color: var(--ink); }
  .tab.active { color: var(--accent); border-bottom-color: var(--accent); }
  .tab-count { display: inline-block; min-width: 20px; padding: 1px 7px; margin-left: 6px;
               font-size: 0.72rem; font-weight: 700; border-radius: 999px;
               background: var(--bg-soft); color: var(--muted); }
  .tab.active .tab-count { background: var(--accent-tint); color: var(--accent); }
  .tab-panel[hidden] { display: none; }
  .scope-note { color: var(--body); font-size: 0.9rem; margin: 16px 0 4px; max-width: 780px; }
  .scope-empty { color: var(--good); font-size: 0.9rem; margin: 8px 0 0; }

  /* changes-since-baseline block */
  .diff-section { border: 1px solid var(--accent-line); background: var(--accent-tint);
                  border-radius: 14px; padding: 6px 18px 18px; margin: 20px 0 6px; }
  .diff-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
                gap: 12px; margin-top: 6px; }
  .diff-tile { background: var(--bg); border: 1px solid var(--line); border-radius: 12px; padding: 12px 16px; }
  .diff-nums { font-family: 'Poppins', sans-serif; font-size: 1.1rem; color: var(--ink); margin-top: 4px;
               display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .diff-nums .was { color: var(--soft); font-weight: 600; }
  .diff-nums .arrow { color: var(--soft); }
  .delta { font-size: 0.85rem; font-weight: 700; }
  .delta.good { color: #24824a; }
  .delta.bad  { color: #c23a2c; }
  .delta.flat { color: var(--soft); }
  .diff-status { display: inline-block; font-size: 0.66rem; font-weight: 700; padding: 2px 8px;
                 border-radius: 999px; text-transform: capitalize; }
  .s-fixed, .s-improved { background: #E6F4EA; color: #24824a; }
  .s-new, .s-worse { background: #FBEAEA; color: #c23a2c; }
  .s-unchanged { background: var(--bg-soft); color: var(--muted); }

  /* mobile: keep the two tabs side by side on one row */
  @media (max-width: 600px) {
    body { padding: 0 14px 32px; }
    .tabs { flex-wrap: nowrap; gap: 4px; }
    .tab { flex: 1 1 0; min-width: 0; padding: 10px 6px; font-size: 0.85rem;
           text-align: center; white-space: nowrap; }
    .tab-count { margin-left: 5px; padding: 1px 6px; }
    .report-meta { gap: 8px; }
  }
  .section-title { font-family: 'Poppins', sans-serif; font-size: 0.8rem; font-weight: 700;
                   color: var(--muted); text-transform: uppercase; letter-spacing: .1em; margin: 32px 0 10px; }
  .cards { display: flex; flex-wrap: wrap; gap: 12px; }
  .card  { background: var(--bg); border: 1px solid var(--line); border-radius: 12px;
           padding: 16px 22px; min-width: 148px; flex: 1; }
  a.card { text-decoration: none; color: inherit; transition: border-color .15s, box-shadow .15s; }
  a.card:hover { border-color: var(--accent-line); box-shadow: 0 2px 10px rgba(13,138,126,.12); }
  .card-label { font-size: 0.72rem; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; }
  .card-score { font-family: 'Poppins', sans-serif; font-size: 2.4rem; font-weight: 700;
                line-height: 1.1; margin: 4px 0; color: var(--ink); }
  .card-sub   { font-size: 0.7rem; color: var(--soft); }
  .stats { display: flex; flex-wrap: wrap; gap: 18px; margin-top: 12px;
           font-size: 0.85rem; color: var(--muted); }
  .table-wrap { overflow-x: auto; border-radius: 12px; background: var(--bg);
                border: 1px solid var(--line); margin-top: 4px; }
  .sampling-coverage { margin: 6px 0 26px; }
  .sampling-note { background: var(--accent-tint); border: 1px solid var(--accent-line);
                   border-radius: 10px; padding: 10px 14px; margin: 8px 0 10px;
                   color: var(--body); font-size: .86rem; }
  .coverage-table td.gname { font-weight: 600; color: var(--ink); }
  table  { width: 100%; border-collapse: collapse; font-size: 0.77rem; color: var(--body); }
  th, td { padding: 8px 10px; text-align: center; border-bottom: 1px solid var(--line); }
  th     { background: var(--bg-soft); color: var(--muted); font-weight: 600;
           text-transform: uppercase; letter-spacing: .05em; white-space: nowrap; }
  table.sortable th { cursor: pointer; user-select: none; }
  table.sortable th:hover { color: var(--accent); }
  th.th-left { text-align: left; }
  th.sort-asc::after  { content: " ▲"; font-size: 0.6rem; opacity: .7; }
  th.sort-desc::after { content: " ▼"; font-size: 0.6rem; opacity: .7; }
  td.url-cell { text-align: left; max-width: 320px; overflow: hidden;
                text-overflow: ellipsis; white-space: nowrap; }
  td.url-cell a { color: var(--accent); text-decoration: none; }
  td.url-cell a:hover { text-decoration: underline; }
  td.gname { text-align: left; font-size: 0.72rem; color: var(--muted); white-space: nowrap; }
  td.num   { color: var(--soft); width: 44px; white-space: nowrap; }
  tr:hover td { background: var(--accent-tint); }
  tr.expandable { cursor: pointer; }
  .caret { display: inline-block; margin-right: 4px; color: var(--accent);
           font-size: 0.7rem; transition: transform .15s; }
  tr.open .caret { transform: rotate(90deg); }
  .detail-row > td { text-align: left; background: var(--bg-soft); padding: 4px 14px 10px; }
  .detail-row:hover > td { background: var(--bg-soft); }
  .hint-inline { font-weight: 400; text-transform: none; letter-spacing: 0; color: var(--soft); }
  td.opp-title { text-align: left; }
  td.opp-title a { color: var(--accent); text-decoration: none; }
  td.opp-title a:hover { text-decoration: underline; }
  .rule-id { font-size: 0.66rem; color: var(--soft); font-family: 'IBM Plex Mono', ui-monospace, monospace; margin-top: 2px; }
  .pgbar  { position: relative; background: var(--bg-soft); border: 1px solid var(--line);
            border-radius: 6px; height: 18px; min-width: 160px; overflow: hidden; }
  .pgfill { height: 100%; border-radius: 6px; opacity: .85; }
  .pgtext { position: absolute; inset: 0; display: flex; align-items: center;
            justify-content: center; font-size: 0.7rem; color: var(--ink); }
  .opp-container { display: flex; flex-direction: column; gap: 6px; }
  .opp-details   { background: var(--bg-soft); border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px; }
  .opp-details summary { cursor: pointer; font-size: 0.82rem; }
  .opp-details summary a { color: var(--accent); text-decoration: none; }
  .opp-details summary a:hover { text-decoration: underline; }
  .opp-body { margin-top: 8px; }
  .opp-list { margin: 4px 0 0; padding-left: 4px; font-size: 0.8rem; list-style: none; }
  .opp-list li { margin: 7px 0; line-height: 1.5; }
  .opp-savings { color: var(--warn); font-size: 0.72rem; }
  .sel { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 0.68rem; color: var(--soft);
         margin: 2px 0 0 6px; word-break: break-all; }
  .mini { display: inline-block; min-width: 18px; padding: 1px 6px; border-radius: 8px;
          color: #fff; font-size: 0.68rem; font-weight: 700; margin-left: 4px; }
  .badge-err { background: var(--bad); color: #fff; padding: 1px 8px; border-radius: 8px; font-size: 0.68rem; }
  .err-msg { color: var(--bad); font-size: 0.78rem; }
  .legend { margin-top: 22px; font-size: 0.72rem; color: var(--muted); }
  .dot { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:4px; vertical-align:middle; }
  .disclaimer { font-size: 0.72rem; color: var(--soft); margin-top: 8px; max-width: 760px; }
  @media print {
    body { padding: 0; background: #fff; }
    a.card, .card, .table-wrap { box-shadow: none; }
    table.sortable th { cursor: auto; }
    th.sort-asc::after, th.sort-desc::after { content: ""; }
    .caret { display: none; }
    .section-title { break-after: avoid; }
    tr, .opp-details, .card { break-inside: avoid; }
    .table-wrap { overflow: visible; }
    .hint-inline { display: none; }
  }
</style>
</head>
<body>
<header class="brandbar">
  <span class="logo"></span>
  <span class="brandname">Website Health Check</span>
  <span class="sp"></span>
  <span class="brandctx">Accessibility report · powered by 2create</span>
</header>
<h1>Accessibility Bulk Report</h1>
<div class="report-meta">
  <div class="rm-item rm-site">
    <div class="rm-label">Site / sitemap</div>
    <div class="rm-value"><a href="$sitemapEsc" target="_blank" rel="noopener">$sitemapEsc</a></div>
  </div>
  <div class="rm-item">
    <div class="rm-label">$pagesLabel</div>
    <div class="rm-value">$totalPages</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Standard</div>
    <div class="rm-value" title="$tagsEsc">$stdLabel</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Engine</div>
    <div class="rm-value">axe-core $engineEsc</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Generated</div>
    <div class="rm-value">$generatedAt</div>
  </div>
</div>

$coverageHtml

$diffHtml

<div class="tabs" role="tablist">
  <button class="tab active" role="tab" aria-selected="true" aria-controls="panel-code"
          onclick="showTab('code', this)">Code related <span class="tab-count">$codeViol</span></button>
  <button class="tab" role="tab" aria-selected="false" aria-controls="panel-design"
          onclick="showTab('design', this)">Design related <span class="tab-count">$designViol</span></button>
</div>
$codePanel
$designPanel

<div class="legend">
  <span class="dot" style="background:#cf4a3a"></span> Critical &nbsp;
  <span class="dot" style="background:#d97a2b"></span> Serious &nbsp;
  <span class="dot" style="background:#d99a2b"></span> Moderate &nbsp;
  <span class="dot" style="background:#2a78d6"></span> Minor
  <div class="disclaimer">
    ⚠ Automated checks (axe-core, WAVE, Lighthouse) reliably catch only ~30–40% of
    WCAG success criteria. A clean report is not a compliance certificate — full
    ADA / WCAG conformance also requires manual keyboard, screen-reader and
    focus-order testing. "Needs review" items in particular require a human decision.
  </div>
</div>
<script>
function showTab(cat, btn) {
  document.querySelectorAll('.tab-panel').forEach(function (p) {
    p.hidden = (p.id !== 'panel-' + cat);
  });
  document.querySelectorAll('.tab').forEach(function (t) {
    var on = t === btn;
    t.classList.toggle('active', on);
    t.setAttribute('aria-selected', on ? 'true' : 'false');
  });
}

function toggleRow(tr) {
  var d = tr.nextElementSibling;
  if (!d || !d.classList.contains('detail-row')) return;
  if (d.hasAttribute('hidden')) { d.removeAttribute('hidden'); tr.classList.add('open'); }
  else { d.setAttribute('hidden', ''); tr.classList.remove('open'); }
}

function sortTable(th) {
  var table = th.closest('table');
  var tbody = table.tBodies[0];
  var headRow = th.parentNode;
  var col = Array.prototype.indexOf.call(headRow.children, th);
  var asc = !th.classList.contains('sort-asc');
  for (var k = 0; k < headRow.children.length; k++)
    headRow.children[k].classList.remove('sort-asc', 'sort-desc');
  th.classList.add(asc ? 'sort-asc' : 'sort-desc');

  // Pair each main row with its following detail row so they move together.
  var rows = Array.prototype.slice.call(tbody.rows), pairs = [];
  for (var i = 0; i < rows.length; i++) {
    if (rows[i].classList.contains('detail-row')) continue;
    var pair = [rows[i]];
    if (rows[i + 1] && rows[i + 1].classList.contains('detail-row')) { pair.push(rows[i + 1]); i++; }
    pairs.push(pair);
  }

  function keyOf(pair) {
    var c = pair[0].cells[col];
    if (!c) return { n: null, s: '' };
    var raw = c.hasAttribute('data-sort') ? c.getAttribute('data-sort') : c.textContent.trim();
    var numeric = raw !== '' && /^-?[0-9.]+$/.test(raw);
    return { n: numeric ? parseFloat(raw) : null, s: raw.toLowerCase() };
  }

  var dir = asc ? 1 : -1;
  pairs.sort(function (a, b) {
    var errA = a[0].classList.contains('error-row'), errB = b[0].classList.contains('error-row');
    if (errA !== errB) return errA ? 1 : -1;            // load errors always last
    var ka = keyOf(a), kb = keyOf(b);
    if (ka.n !== null && kb.n !== null) return (ka.n - kb.n) * dir;
    if (ka.s !== kb.s) return (ka.s < kb.s ? -1 : 1) * dir;
    return 0;
  });

  pairs.forEach(function (p) { p.forEach(function (r) { tbody.appendChild(r); }); });
}
</script>
</body>
</html>
HTML;
}

function build_client_html(array $results, array $urlToGroup, array $agg,
                    string $sitemapUrl, string $generatedAt,
                    string $tags, ?string $engine, ?array $diff = null,
                    array $sampling = []): string {
    $totalPages = count($results);
    $cat        = $agg['catTotals'] ?? ['code'=>[], 'design'=>[]];

    // Concise, client-facing sections: code = in scope (primary), design =
    // separate scope. Findings are grouped by severity as short lists.
    $verdict       = verdict_line($agg);
    $glanceCards   = impact_cards($agg['totals']);
    $codeFindings  = findings_by_severity($agg['codeRules'] ?? []);
    $designHasIssues = !empty($agg['designRules']);
    $designFindings = $designHasIssues
        ? findings_by_severity($agg['designRules'])
        : '<p class="scope-empty">No colour-contrast issues were found — no design changes are needed for contrast at this time.</p>';
    $codeViol      = (int)($cat['code']['violations'] ?? 0);
    $designViol    = (int)($cat['design']['violations'] ?? 0);

    $diffHtml  = $diff ? comparison_section($diff, true) : '';
    $coverageHtml = sampling_coverage_section($sampling);
    $pagesLabel = !empty($sampling['enabled']) ? 'Representative pages tested' : 'Pages tested';
    $sitemapEsc= htmlspecialchars($sitemapUrl);
    $tagsEsc   = htmlspecialchars($tags);
    $stdLabel  = htmlspecialchars(standard_label($tags));
    $engineEsc = htmlspecialchars($engine ?? 'axe-core');

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Accessibility Report — $generatedAt</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700&family=Source+Sans+3:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
  /* ── Website Health Check report theme (teal) ── */
  :root {
    --ink: #0F1E33; --body: #33415C; --muted: #64748B; --soft: #94A3B8;
    --line: #E6EAF1; --line-strong: #C9D4E5; --bg: #ffffff; --bg-soft: #F5F7FA;
    --accent: #0D8A7E; --accent-tint: #E6F4F2; --accent-line: #BFE3DE;
    --good: #1F9D5B; --warn: #E3A11F; --bad: #D64541;
  }
  *, *::before, *::after { box-sizing: border-box; }
  body  { font-family: 'Source Sans 3', system-ui, Helvetica, Arial, sans-serif;
          background: var(--bg-soft); color: var(--body); margin: 0; padding: 0 28px 40px;
          line-height: 1.55; }
  .brandbar { display: flex; align-items: center; gap: 14px; padding: 18px 0 16px;
              margin-bottom: 24px; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .brandbar .logo { width: 30px; height: 30px; border-radius: 50%; flex: none;
    background: conic-gradient(var(--good) 0 76%, var(--line) 76% 100%);
    display: grid; place-items: center; }
  .brandbar .logo::before { content: ''; width: 20px; height: 20px; border-radius: 50%;
    background: var(--bg-soft); }
  .brandbar .brandname { font-family: 'Poppins', sans-serif; font-weight: 700;
    font-size: 17px; color: var(--ink); }
  .brandbar .brandctx { color: var(--soft); font-size: 13px; }
  .brandbar .sp { flex: 1; }
  h1    { font-family: 'Poppins', sans-serif; font-size: 1.6rem; margin: 6px 0 4px; color: var(--ink); }
  .meta { font-size: 0.8rem; color: var(--muted); margin-bottom: 22px; line-height: 1.6; }
  .meta strong { color: var(--ink); }

  /* friendly run-metadata card row */
  .report-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
                 gap: 12px; margin: 14px 0 26px; }
  .rm-item { background: var(--bg); border: 1px solid var(--line); border-radius: 12px;
             padding: 12px 16px; min-width: 0; }
  .rm-label { font-size: 0.68rem; text-transform: uppercase; letter-spacing: .07em;
              color: var(--soft); font-weight: 600; }
  .rm-value { font-family: 'Poppins', sans-serif; font-weight: 600; color: var(--ink);
              font-size: 0.95rem; margin-top: 3px; overflow-wrap: anywhere; }
  .rm-site { grid-column: 1 / -1; }
  .rm-site .rm-value { word-break: break-all; }
  .rm-value a { color: var(--accent); text-decoration: none; }
  .rm-value a:hover { text-decoration: underline; }

  /* tabs */
  .tabs { display: flex; gap: 6px; border-bottom: 2px solid var(--line);
          margin: 26px 0 4px; flex-wrap: wrap; }
  .tab { font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 0.92rem;
         cursor: pointer; background: none; border: 0; color: var(--muted);
         padding: 11px 18px; border-radius: 10px 10px 0 0; margin-bottom: -2px;
         border-bottom: 2px solid transparent; transition: color .15s, border-color .15s; }
  .tab:hover { color: var(--ink); }
  .tab.active { color: var(--accent); border-bottom-color: var(--accent); }
  .tab-count { display: inline-block; min-width: 20px; padding: 1px 7px; margin-left: 6px;
               font-size: 0.72rem; font-weight: 700; border-radius: 999px;
               background: var(--bg-soft); color: var(--muted); }
  .tab.active .tab-count { background: var(--accent-tint); color: var(--accent); }
  .tab-panel[hidden] { display: none; }
  .scope-note { color: var(--body); font-size: 0.9rem; margin: 4px 0 14px; max-width: 780px; }
  .scope-empty { color: var(--good); font-size: 0.9rem; margin: 8px 0 0; }

  /* client-format sections */
  .verdict { font-family: 'Poppins', sans-serif; font-size: 1.05rem; color: var(--ink);
             margin: 6px 0 16px; max-width: 820px; }
  .scope { margin: 30px 0; }
  .scope-out { background: var(--bg-soft); border: 1px solid var(--line); border-radius: 14px;
               padding: 4px 20px 20px; }
  .scope-tag { display: inline-block; font-family: 'Poppins', sans-serif; font-size: 0.6rem;
               font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
               padding: 3px 9px; border-radius: 999px; vertical-align: middle; margin-right: 8px; }
  .scope-tag.in  { background: var(--accent-tint); color: var(--accent); }
  .scope-tag.out { background: #FBF1DC; color: #9a6a12; }
  .sev-group { margin: 14px 0; }
  .sev-head { font-family: 'Poppins', sans-serif; font-weight: 600; font-size: 0.95rem;
              color: var(--ink); display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
  .sev-dot { width: 10px; height: 10px; border-radius: 50%; flex: none; }
  .sev-count { font-size: 0.72rem; font-weight: 700; color: var(--muted);
               background: var(--bg-soft); border-radius: 999px; padding: 1px 8px; }
  .finding-list { list-style: none; margin: 0; padding: 0; }
  .finding { border: 1px solid var(--line); border-radius: 10px; background: var(--bg);
             padding: 12px 15px; margin: 8px 0; }
  .finding-title { font-family: 'Poppins', sans-serif; font-weight: 600; color: var(--ink); font-size: 0.95rem; }
  .finding-pages { font-family: 'Source Sans 3', sans-serif; font-weight: 400; font-size: 0.78rem; color: var(--soft); }
  .finding-rec { font-size: 0.88rem; color: var(--body); margin-top: 3px; }
  .finding-rec a { color: var(--accent); text-decoration: none; white-space: nowrap; }
  .finding-rec a:hover { text-decoration: underline; }
  .finding-more { color: var(--muted); font-size: 0.82rem; margin: 6px 0 0 2px; }

  /* changes-since-baseline block */
  .diff-section { border: 1px solid var(--accent-line); background: var(--accent-tint);
                  border-radius: 14px; padding: 6px 18px 18px; margin: 20px 0 6px; }
  .diff-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
                gap: 12px; margin-top: 6px; }
  .diff-tile { background: var(--bg); border: 1px solid var(--line); border-radius: 12px; padding: 12px 16px; }
  .diff-nums { font-family: 'Poppins', sans-serif; font-size: 1.1rem; color: var(--ink); margin-top: 4px;
               display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .diff-nums .was { color: var(--soft); font-weight: 600; }
  .diff-nums .arrow { color: var(--soft); }
  .delta { font-size: 0.85rem; font-weight: 700; }
  .delta.good { color: #24824a; }
  .delta.bad  { color: #c23a2c; }
  .delta.flat { color: var(--soft); }
  .diff-status { display: inline-block; font-size: 0.66rem; font-weight: 700; padding: 2px 8px;
                 border-radius: 999px; text-transform: capitalize; }
  .s-fixed, .s-improved { background: #E6F4EA; color: #24824a; }
  .s-new, .s-worse { background: #FBEAEA; color: #c23a2c; }
  .s-unchanged { background: var(--bg-soft); color: var(--muted); }

  /* mobile: keep the two tabs side by side on one row */
  @media (max-width: 600px) {
    body { padding: 0 14px 32px; }
    .tabs { flex-wrap: nowrap; gap: 4px; }
    .tab { flex: 1 1 0; min-width: 0; padding: 10px 6px; font-size: 0.85rem;
           text-align: center; white-space: nowrap; }
    .tab-count { margin-left: 5px; padding: 1px 6px; }
    .report-meta { gap: 8px; }
  }
  .section-title { font-family: 'Poppins', sans-serif; font-size: 0.8rem; font-weight: 700;
                   color: var(--muted); text-transform: uppercase; letter-spacing: .1em; margin: 32px 0 10px; }
  .cards { display: flex; flex-wrap: wrap; gap: 12px; }
  .card  { background: var(--bg); border: 1px solid var(--line); border-radius: 12px;
           padding: 16px 22px; min-width: 148px; flex: 1; }
  a.card { text-decoration: none; color: inherit; transition: border-color .15s, box-shadow .15s; }
  a.card:hover { border-color: var(--accent-line); box-shadow: 0 2px 10px rgba(13,138,126,.12); }
  .card-label { font-size: 0.72rem; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; }
  .card-score { font-family: 'Poppins', sans-serif; font-size: 2.4rem; font-weight: 700;
                line-height: 1.1; margin: 4px 0; color: var(--ink); }
  .card-sub   { font-size: 0.7rem; color: var(--soft); }
  .stats { display: flex; flex-wrap: wrap; gap: 18px; margin-top: 12px;
           font-size: 0.85rem; color: var(--muted); }
  .table-wrap { overflow-x: auto; border-radius: 12px; background: var(--bg);
                border: 1px solid var(--line); margin-top: 4px; }
  .sampling-coverage { margin: 6px 0 26px; }
  .sampling-note { background: var(--accent-tint); border: 1px solid var(--accent-line);
                   border-radius: 10px; padding: 10px 14px; margin: 8px 0 10px;
                   color: var(--body); font-size: .86rem; }
  .coverage-table td.gname { font-weight: 600; color: var(--ink); }
  table  { width: 100%; border-collapse: collapse; font-size: 0.77rem; color: var(--body); }
  th, td { padding: 8px 10px; text-align: center; border-bottom: 1px solid var(--line); }
  th     { background: var(--bg-soft); color: var(--muted); font-weight: 600;
           text-transform: uppercase; letter-spacing: .05em; white-space: nowrap; }
  table.sortable th { cursor: pointer; user-select: none; }
  table.sortable th:hover { color: var(--accent); }
  th.th-left { text-align: left; }
  th.sort-asc::after  { content: " ▲"; font-size: 0.6rem; opacity: .7; }
  th.sort-desc::after { content: " ▼"; font-size: 0.6rem; opacity: .7; }
  td.url-cell { text-align: left; max-width: 320px; overflow: hidden;
                text-overflow: ellipsis; white-space: nowrap; }
  td.url-cell a { color: var(--accent); text-decoration: none; }
  td.url-cell a:hover { text-decoration: underline; }
  td.gname { text-align: left; font-size: 0.72rem; color: var(--muted); white-space: nowrap; }
  td.num   { color: var(--soft); width: 44px; white-space: nowrap; }
  tr:hover td { background: var(--accent-tint); }
  tr.expandable { cursor: pointer; }
  .caret { display: inline-block; margin-right: 4px; color: var(--accent);
           font-size: 0.7rem; transition: transform .15s; }
  tr.open .caret { transform: rotate(90deg); }
  .detail-row > td { text-align: left; background: var(--bg-soft); padding: 4px 14px 10px; }
  .detail-row:hover > td { background: var(--bg-soft); }
  .hint-inline { font-weight: 400; text-transform: none; letter-spacing: 0; color: var(--soft); }
  td.opp-title { text-align: left; }
  td.opp-title a { color: var(--accent); text-decoration: none; }
  td.opp-title a:hover { text-decoration: underline; }
  .rule-id { font-size: 0.66rem; color: var(--soft); font-family: 'IBM Plex Mono', ui-monospace, monospace; margin-top: 2px; }
  .pgbar  { position: relative; background: var(--bg-soft); border: 1px solid var(--line);
            border-radius: 6px; height: 18px; min-width: 160px; overflow: hidden; }
  .pgfill { height: 100%; border-radius: 6px; opacity: .85; }
  .pgtext { position: absolute; inset: 0; display: flex; align-items: center;
            justify-content: center; font-size: 0.7rem; color: var(--ink); }
  .opp-container { display: flex; flex-direction: column; gap: 6px; }
  .opp-details   { background: var(--bg-soft); border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px; }
  .opp-details summary { cursor: pointer; font-size: 0.82rem; }
  .opp-details summary a { color: var(--accent); text-decoration: none; }
  .opp-details summary a:hover { text-decoration: underline; }
  .opp-body { margin-top: 8px; }
  .opp-list { margin: 4px 0 0; padding-left: 4px; font-size: 0.8rem; list-style: none; }
  .opp-list li { margin: 7px 0; line-height: 1.5; }
  .opp-savings { color: var(--warn); font-size: 0.72rem; }
  .sel { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 0.68rem; color: var(--soft);
         margin: 2px 0 0 6px; word-break: break-all; }
  .mini { display: inline-block; min-width: 18px; padding: 1px 6px; border-radius: 8px;
          color: #fff; font-size: 0.68rem; font-weight: 700; margin-left: 4px; }
  .badge-err { background: var(--bad); color: #fff; padding: 1px 8px; border-radius: 8px; font-size: 0.68rem; }
  .err-msg { color: var(--bad); font-size: 0.78rem; }
  .legend { margin-top: 22px; font-size: 0.72rem; color: var(--muted); }
  .dot { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:4px; vertical-align:middle; }
  .disclaimer { font-size: 0.72rem; color: var(--soft); margin-top: 8px; max-width: 760px; }
  @media print {
    body { padding: 0; background: #fff; }
    a.card, .card, .table-wrap { box-shadow: none; }
    table.sortable th { cursor: auto; }
    th.sort-asc::after, th.sort-desc::after { content: ""; }
    .caret { display: none; }
    .section-title { break-after: avoid; }
    tr, .opp-details, .card, .finding, .sev-group, .rm-item,
    .diff-tile, .scope-out { break-inside: avoid; }
    .scope { break-inside: auto; }
    .table-wrap { overflow: visible; }
    .hint-inline { display: none; }
  }
</style>
</head>
<body>
<header class="brandbar">
  <span class="logo"></span>
  <span class="brandname">Website Health Check</span>
  <span class="sp"></span>
  <span class="brandctx">Accessibility report · powered by 2create</span>
</header>
<h1>Accessibility Bulk Report</h1>
<div class="report-meta">
  <div class="rm-item rm-site">
    <div class="rm-label">Site / sitemap</div>
    <div class="rm-value"><a href="$sitemapEsc" target="_blank" rel="noopener">$sitemapEsc</a></div>
  </div>
  <div class="rm-item">
    <div class="rm-label">$pagesLabel</div>
    <div class="rm-value">$totalPages</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Standard</div>
    <div class="rm-value" title="$tagsEsc">$stdLabel</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Engine</div>
    <div class="rm-value">axe-core $engineEsc</div>
  </div>
  <div class="rm-item">
    <div class="rm-label">Generated</div>
    <div class="rm-value">$generatedAt</div>
  </div>
</div>

$coverageHtml

$diffHtml

<div class="section-title">At a glance</div>
<p class="verdict">$verdict</p>
$glanceCards
<div class="stats">
  <span><strong>$totalPages</strong> pages tested</span>
  <span><strong style="color:#c23a2c">$codeViol</strong> code issues (in scope)</span>
  <span><strong>$designViol</strong> design issues (separate scope)</span>
</div>

<section class="scope scope-in">
  <div class="section-title"><span class="scope-tag in">In scope</span> Code improvements</div>
  <p class="scope-note">Issues we can resolve in the site’s markup and templates — the focus of this engagement. Grouped by priority; start at the top.</p>
  $codeFindings
</section>

<section class="scope scope-out">
  <div class="section-title"><span class="scope-tag out">Separate scope</span> Design-related updates</div>
  <p class="scope-note">These colour-contrast findings call for design changes (palette, tokens) rather than code fixes. If you’d like, we can optimise the designs for you as a separate scope.</p>
  $designFindings
</section>

<div class="legend">
  <span class="dot" style="background:#cf4a3a"></span> Critical &nbsp;
  <span class="dot" style="background:#d97a2b"></span> Serious &nbsp;
  <span class="dot" style="background:#d99a2b"></span> Moderate &nbsp;
  <span class="dot" style="background:#2a78d6"></span> Minor
  <div class="disclaimer">
    ⚠ Automated checks (axe-core, WAVE, Lighthouse) reliably catch only ~30–40% of
    WCAG success criteria. A clean report is not a compliance certificate — full
    ADA / WCAG conformance also requires manual keyboard, screen-reader and
    focus-order testing. "Needs review" items in particular require a human decision.
  </div>
</div>
<script>
function showTab(cat, btn) {
  document.querySelectorAll('.tab-panel').forEach(function (p) {
    p.hidden = (p.id !== 'panel-' + cat);
  });
  document.querySelectorAll('.tab').forEach(function (t) {
    var on = t === btn;
    t.classList.toggle('active', on);
    t.setAttribute('aria-selected', on ? 'true' : 'false');
  });
}

function toggleRow(tr) {
  var d = tr.nextElementSibling;
  if (!d || !d.classList.contains('detail-row')) return;
  if (d.hasAttribute('hidden')) { d.removeAttribute('hidden'); tr.classList.add('open'); }
  else { d.setAttribute('hidden', ''); tr.classList.remove('open'); }
}

function sortTable(th) {
  var table = th.closest('table');
  var tbody = table.tBodies[0];
  var headRow = th.parentNode;
  var col = Array.prototype.indexOf.call(headRow.children, th);
  var asc = !th.classList.contains('sort-asc');
  for (var k = 0; k < headRow.children.length; k++)
    headRow.children[k].classList.remove('sort-asc', 'sort-desc');
  th.classList.add(asc ? 'sort-asc' : 'sort-desc');

  // Pair each main row with its following detail row so they move together.
  var rows = Array.prototype.slice.call(tbody.rows), pairs = [];
  for (var i = 0; i < rows.length; i++) {
    if (rows[i].classList.contains('detail-row')) continue;
    var pair = [rows[i]];
    if (rows[i + 1] && rows[i + 1].classList.contains('detail-row')) { pair.push(rows[i + 1]); i++; }
    pairs.push(pair);
  }

  function keyOf(pair) {
    var c = pair[0].cells[col];
    if (!c) return { n: null, s: '' };
    var raw = c.hasAttribute('data-sort') ? c.getAttribute('data-sort') : c.textContent.trim();
    var numeric = raw !== '' && /^-?[0-9.]+$/.test(raw);
    return { n: numeric ? parseFloat(raw) : null, s: raw.toLowerCase() };
  }

  var dir = asc ? 1 : -1;
  pairs.sort(function (a, b) {
    var errA = a[0].classList.contains('error-row'), errB = b[0].classList.contains('error-row');
    if (errA !== errB) return errA ? 1 : -1;            // load errors always last
    var ka = keyOf(a), kb = keyOf(b);
    if (ka.n !== null && kb.n !== null) return (ka.n - kb.n) * dir;
    if (ka.s !== kb.s) return (ka.s < kb.s ? -1 : 1) * dir;
    return 0;
  });

  pairs.forEach(function (p) { p.forEach(function (r) { tbody.appendChild(r); }); });
}
</script>
</body>
</html>
HTML;
}

// ─────────────────────────────────────────────────────────────────────────────
//  CSV export
// ─────────────────────────────────────────────────────────────────────────────

function build_csv(array $results, array $urlToGroup): string {
    $fields = ['url','sitemap_group','status','critical','serious','moderate','minor',
               'total_violations','code_violations','design_violations','needs_review',
               'top_issues','error'];
    $fh = fopen('php://temp', 'r+');
    // Explicit escape: PHP 8.4 deprecates omitting it (default is being removed).
    fputcsv($fh, $fields, escape: '\\');
    foreach ($results as $r) {
        $url = $r['url'];
        if (empty($r['ok'])) {
            fputcsv($fh, [$url, $urlToGroup[$url] ?? '', 'error',
                          '', '', '', '', '', '', '', '', '', (string)($r['error'] ?? 'error')], escape: '\\');
            continue;
        }
        $c = $r['counts'] ?? [];
        // Split this page's violation instances into code vs design.
        $codeV = 0; $designV = 0;
        foreach (($r['violations'] ?? []) as $v) {
            $n = (int)($v['nodeCount'] ?? 1);
            if (rule_category($v['id']) === 'design') $designV += $n; else $codeV += $n;
        }
        $top = array_slice($r['violations'] ?? [], 0, 8);
        // Emit the stable axe rule id (e.g. "image-alt"), not the help text: the
        // platform tallies pages-affected per rule and maps ids to plain-language
        // sentences. A per-page node-count suffix would fragment that tally.
        $topStr = implode(' | ', array_map(fn ($v) => $v['id'], $top));
        fputcsv($fh, [
            $url, $urlToGroup[$url] ?? '', 'ok',
            (int)($c['critical'] ?? 0), (int)($c['serious'] ?? 0),
            (int)($c['moderate'] ?? 0), (int)($c['minor'] ?? 0),
            (int)($c['violations'] ?? 0), $codeV, $designV, (int)($c['incomplete'] ?? 0),
            $topStr, '',
        ], escape: '\\');
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

// ─────────────────────────────────────────────────────────────────────────────
//  PDF export (renders the finished HTML report via headless Chromium)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Render an already-written HTML report file to PDF using the Node helper
 * (html-to-pdf.js), which drives the same headless Chromium as the scan.
 * Returns true on success; on failure it forwards the helper's stderr and
 * returns false (the HTML/CSV outputs are unaffected).
 */
function render_pdf(string $htmlPath, string $pdfPath, string $node, string $script): bool {
    if (!is_file($script)) {
        fwrite(STDERR, "⚠  PDF helper not found at $script\n");
        return false;
    }
    $cmd = implode(' ', array_map('escapeshellarg', [$node, $script, $htmlPath, $pdfPath]));
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "⚠  Could not launch Node to render the PDF.\n");
        return false;
    }
    stream_get_contents($pipes[1]);            // drain stdout
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || !is_file($pdfPath)) {
        if ($err !== '') fwrite(STDERR, $err);
        return false;
    }
    return true;
}

// ─────────────────────────────────────────────────────────────────────────────
//  Console summary
// ─────────────────────────────────────────────────────────────────────────────

function print_diff(array $diff): void {
    $code = $diff['categories']['code'];
    $design = $diff['categories']['design'];
    $c = $diff['ruleCounts'];
    $sign = fn ($d) => ($d > 0 ? '+' : '') . $d;
    echo "\n─── Changes since baseline ──────────────────────────────\n";
    printf("  Code issues   : %d → %d  (%s)\n", $code['base'], $code['cur'], $sign($code['delta']));
    printf("  Design issues : %d → %d  (%s)\n", $design['base'], $design['cur'], $sign($design['delta']));
    printf("  Rules         : %d fixed, %d improved, %d new, %d worse\n",
        $c['fixed'], $c['improved'], $c['new'], $c['worse']);
    echo "─────────────────────────────────────────────────────────\n";
}

function print_summary(array $agg, array $results): void {
    $t = $agg['totals'];
    echo "\n─── Accessibility Summary ───────────────────────────────\n";
    printf("  Pages scanned : %d  (%d clean, %d with issues, %d errors)\n",
        $agg['okPages'] + $agg['errorPages'], $agg['cleanPages'],
        $agg['pagesWithIssues'], $agg['errorPages']);
    printf("  Violations    : %d total  —  🔴 %d critical  🟠 %d serious  🟡 %d moderate  🔵 %d minor\n",
        $t['violations'], $t['critical'], $t['serious'], $t['moderate'], $t['minor']);
    printf("  Needs review  : %d  |  Unique failing rules: %d\n",
        $t['incomplete'], $agg['uniqueRules']);

    if ($agg['rules']) {
        echo "\n  Top issues (by pages affected):\n";
        foreach (array_slice($agg['rules'], 0, 8, true) as $id => $a) {
            printf("    %3d pages  [%-8s] %s\n",
                $a['pages'], $a['impact'] ?? 'n/a', $a['help']);
        }
    }
    echo "─────────────────────────────────────────────────────────\n\n";
}

// ─────────────────────────────────────────────────────────────────────────────
//  Main
// ─────────────────────────────────────────────────────────────────────────────

function main(array $argv): void {
    $args = parse_args($argv);
    preflight($args);

    // 0/1 — Discover pages: from the XML sitemap, or by crawling the site.
    $startUrl = $args['sitemap'];
    $representatives = $args['representatives-per-template'];
    $templateProfiles = [];
    if ($args['crawl']) {
        // Forced crawl — skip sitemap detection entirely.
        [$urls, $urlToGroup, $templateProfiles] = crawl_site(
            $startUrl,
            $representatives > 0 ? null : $args['max-urls'],
            $args['crawl-depth']
        );
    } else {
        $resolved = discover_sitemap($startUrl);
        if ($resolved !== null) {
            $args['sitemap'] = $resolved;
            [$urls, $urlToGroup] = collect_urls(
                $resolved,
                $representatives > 0 ? null : $args['max-urls']
            );
        } else {
            $urls = [];
            $urlToGroup = [];
        }
        // Fall back to crawling when no sitemap was found (or it was empty).
        if (!$urls) {
            fwrite(STDERR, "ℹ  No usable sitemap for '{$startUrl}' — falling back to an HTML crawl.\n");
            $args['sitemap'] = $startUrl;
            [$urls, $urlToGroup, $templateProfiles] = crawl_site(
                $startUrl,
                $representatives > 0 ? null : $args['max-urls'],
                $args['crawl-depth']
            );
        }
    }

    if (!$urls) {
        fwrite(STDERR, "❌  No page URLs found. The site may be unreachable, "
            . "or it may block automated requests.\n");
        exit(1);
    }

    $discoveredCount = count($urls);
    if ($representatives > 0) {
        echo "🧩  Discovered {$discoveredCount} pages. Comparing page templates …\n";
        [$urls, $urlToGroup, $sampling] = representative_sample(
            $urls,
            $urlToGroup,
            $representatives,
            $args['max-urls'],
            $templateProfiles
        );
        echo '   Selected ' . count($urls) . ' representative page'
           . (count($urls) === 1 ? '' : 's') . '; skipped '
           . $sampling['template_skipped'] . ' same-template page'
           . ($sampling['template_skipped'] === 1 ? '' : 's')
           . ($sampling['limit_skipped'] > 0
                ? ' and ' . $sampling['limit_skipped'] . ' additional page'
                  . ($sampling['limit_skipped'] === 1 ? '' : 's') . ' due to the scan limit'
                : '')
           . ".\n\n";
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

    // 2 — Scan with axe-core (Node runner)
    [$resultsMap, $engine] = scan_all($urls, $urlToGroup, $args);

    // Preserve sitemap order
    $results = [];
    foreach ($urls as $u) {
        if (isset($resultsMap[$u])) $results[] = $resultsMap[$u];
    }
    if (!$results) {
        fwrite(STDERR, "❌  No results returned from the scan.\n");
        exit(1);
    }

    // 3 — Aggregate
    $agg = aggregate($results);
    $generatedAt = date('Y-m-d H:i');

    // 3b — Optional comparison against a previous snapshot.
    $diff = null;
    if ($args['compare'] !== null) {
        $baseRaw = @file_get_contents($args['compare']);
        $base = $baseRaw !== false ? json_decode($baseRaw, true) : null;
        if (is_array($base) && isset($base['rules'])) {
            $diff = compare_snapshots($base, build_snapshot($agg, [
                'generatedAt' => $generatedAt, 'sitemap' => $args['sitemap'],
                'tags' => $args['tags'], 'engine' => $engine, 'pages' => count($results),
                'sampling' => $sampling,
            ]));
        } else {
            fwrite(STDERR, "⚠  Could not read baseline snapshot '{$args['compare']}' — skipping comparison.\n");
        }
    }

    // 4 — HTML report (detailed developer view)
    file_put_contents($args['output'],
        build_html($results, $urlToGroup, $agg, $args['sitemap'],
                   $generatedAt, $args['tags'], $engine, $diff, $sampling));
    echo "✅  HTML report → {$args['output']}\n";

    // 5 — CSV
    file_put_contents($args['csv'], build_csv($results, $urlToGroup));
    echo "✅  CSV export  → {$args['csv']}\n";

    // 5a — JSON snapshot (durable record for tracking improvement over time)
    if ($args['snapshot']) {
        file_put_contents($args['snapshot'], json_encode(
            build_snapshot($agg, [
                'generatedAt' => $generatedAt, 'sitemap' => $args['sitemap'],
                'tags' => $args['tags'], 'engine' => $engine, 'pages' => count($results),
                'sampling' => $sampling,
            ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "✅  Snapshot    → {$args['snapshot']}\n";
    }

    // 5b — PDF (optional): the client-facing concise view. Rendered from a
    // temporary client HTML, which is removed afterwards.
    if ($args['pdf']) {
        echo "🖨  Rendering PDF …\n";
        $script = dirname($args['runner']) . '/html-to-pdf.js';
        $clientTmp = preg_replace('/\.html?$/i', '', $args['output']) . '.client.html';
        file_put_contents($clientTmp,
            build_client_html($results, $urlToGroup, $agg, $args['sitemap'],
                              $generatedAt, $args['tags'], $engine, $diff, $sampling));
        if (render_pdf($clientTmp, $args['pdf'], $args['node'], $script)) {
            echo "✅  PDF export  → {$args['pdf']}\n";
        } else {
            fwrite(STDERR, "⚠  PDF export failed; HTML and CSV were still written.\n");
        }
        @unlink($clientTmp);
    }

    // 6 — Console summary
    print_summary($agg, $results);
    if ($diff !== null) print_diff($diff);
}

// Only auto-run when executed directly from the CLI. When this file is
// included (e.g. by the web UI or regression tests) expose the functions only.
if (PHP_SAPI === 'cli' && isset($argv[0])
    && realpath($argv[0]) === realpath(__FILE__)) {
    main($argv);
}
