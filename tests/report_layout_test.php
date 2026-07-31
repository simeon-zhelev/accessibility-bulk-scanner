<?php
declare(strict_types=1);

ob_start();
require dirname(__DIR__) . '/accessibility_scanner.php';
ob_end_clean();

$tests = 0;

function check_report(bool $condition, string $message): void {
    global $tests;
    $tests++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$helpUrl = 'https://dequeuniversity.com/rules/axe/4.12/image-alt';
$results = [
    [
        'url' => 'https://example.test/products/one/?ref=one&x=2',
        'ok' => true,
        'counts' => [
            'critical' => 1, 'serious' => 1, 'moderate' => 0, 'minor' => 0,
            'violations' => 2, 'incomplete' => 0,
        ],
        'violations' => [
            [
                'id' => 'image-alt',
                'help' => 'Images must have alternate text',
                'impact' => 'critical',
                'helpUrl' => $helpUrl,
                'nodeCount' => 2,
                'samples' => [],
            ],
            [
                'id' => 'color-contrast',
                'help' => 'Elements must meet minimum color contrast ratio thresholds',
                'impact' => 'serious',
                'helpUrl' => 'https://dequeuniversity.com/rules/axe/4.12/color-contrast',
                'nodeCount' => 1,
                'samples' => [],
            ],
        ],
        'incomplete' => [],
    ],
    [
        'url' => 'https://example.test/products/two/',
        'ok' => true,
        'counts' => [
            'critical' => 1, 'serious' => 0, 'moderate' => 0, 'minor' => 0,
            'violations' => 1, 'incomplete' => 0,
        ],
        'violations' => [
            [
                'id' => 'image-alt',
                'help' => 'Images must have alternate text',
                'impact' => 'critical',
                'helpUrl' => $helpUrl,
                'nodeCount' => 1,
                'samples' => [],
            ],
        ],
        'incomplete' => [],
    ],
];

$agg = aggregate($results);
$imageAlt = $agg['codeRules']['image-alt'];
check_report($imageAlt['pages'] === 2,
    'Rule aggregation should count each affected page once.');
check_report(
    array_keys($imageAlt['urls']) === [
        'https://example.test/products/one/?ref=one&x=2',
        'https://example.test/products/two/',
    ],
    'Rule aggregation should retain affected URLs in scan order.'
);

$orderingAgg = aggregate([
    [
        'url' => 'https://example.test/critical/',
        'ok' => true,
        'counts' => ['critical'=>1, 'serious'=>0, 'moderate'=>0, 'minor'=>0,
                     'violations'=>1, 'incomplete'=>0],
        'violations' => [[
            'id'=>'critical-rule', 'help'=>'Critical rule', 'impact'=>'critical',
            'helpUrl'=>'', 'nodeCount'=>1, 'samples'=>[],
        ]],
        'incomplete' => [],
    ],
    [
        'url' => 'https://example.test/serious-one/',
        'ok' => true,
        'counts' => ['critical'=>0, 'serious'=>1, 'moderate'=>0, 'minor'=>0,
                     'violations'=>1, 'incomplete'=>0],
        'violations' => [[
            'id'=>'serious-rule', 'help'=>'Serious rule', 'impact'=>'serious',
            'helpUrl'=>'', 'nodeCount'=>1, 'samples'=>[],
        ]],
        'incomplete' => [],
    ],
    [
        'url' => 'https://example.test/serious-two/',
        'ok' => true,
        'counts' => ['critical'=>0, 'serious'=>1, 'moderate'=>0, 'minor'=>0,
                     'violations'=>1, 'incomplete'=>0],
        'violations' => [[
            'id'=>'serious-rule', 'help'=>'Serious rule', 'impact'=>'serious',
            'helpUrl'=>'', 'nodeCount'=>1, 'samples'=>[],
        ]],
        'incomplete' => [],
    ],
]);
check_report(array_keys($orderingAgg['codeRules']) === ['critical-rule', 'serious-rule'],
    'Critical rules should sort before lower-impact rules even when they affect fewer pages.');

$report = build_html(
    $results,
    [
        'https://example.test/products/one/?ref=one&x=2' => 'Products',
        'https://example.test/products/two/' => 'Featured Products',
    ],
    $agg,
    'https://example.test/sitemap.xml',
    '2026-07-31 12:00',
    'wcag22aa',
    '4.12.1'
);

check_report(strpos($report, 'Top Issues (by impact)') !== false
    && strpos($report, 'Top Issues (by pages affected)') === false,
    'The Top Issues heading should describe impact-first ordering.');
check_report(substr_count($report, 'class="affected-pages"') === 2,
    'Each failing rule should have one affected-pages dropdown.');
check_report(strpos($report, 'View 2 affected pages') !== false
    && strpos($report, 'View 1 affected page') !== false,
    'Dropdown summaries should use the correct page counts and grammar.');
check_report(strpos($report, 'products/one/?ref=one&amp;x=2') !== false
    && strpos($report, 'products/two/') !== false,
    'Affected-page links should be present and HTML escaped.');
check_report(strpos($report, 'id="results-') === false
    && strpos($report, '<div class="section-title">Results') === false,
    'The standalone Results sections should be removed.');
check_report(strpos($report, 'By Sitemap Group') === false,
    'The sitemap-group breakdown should be removed.');
check_report(strpos($report, '<table class="issues-table">') !== false
    && strpos($report, 'data-label="Pages affected"') !== false
    && strpos($report, '.issues-table thead { display: none; }') !== false
    && strpos($report, 'grid-template-areas: "rule rule" "impact elements" "pages pages"') !== false,
    'Top Issues should include the responsive mobile table structure and styles.');

echo "OK: {$tests} report layout assertions passed.\n";
