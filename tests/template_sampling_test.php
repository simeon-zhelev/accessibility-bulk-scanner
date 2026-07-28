<?php
declare(strict_types=1);

ob_start();
require dirname(__DIR__) . '/accessibility_scanner.php';
ob_end_clean();

$tests = 0;

function check_sampling(bool $condition, string $message): void {
    global $tests;
    $tests++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function fixture_profile(string $marker, array $tokens): array {
    sort($tokens);
    return ['content_type' => 'Post', 'marker' => $marker, 'tokens' => $tokens];
}

$homogeneousUrls = [];
$homogeneousGroups = [];
$homogeneousProfiles = [];
for ($i = 1; $i <= 100; $i++) {
    $url = "https://example.test/posts/post-{$i}/";
    $homogeneousUrls[] = $url;
    $homogeneousGroups[$url] = 'Posts';
    $homogeneousProfiles[$url] = fixture_profile(
        'single|single-post',
        ['tag:main:1', 'tag:article:1', 'tag:section:2-4', 'tag:h1:1', 'tag:h2:2-4']
    );
}

[$selected, $groups, $coverage] = representative_sample(
    $homogeneousUrls, $homogeneousGroups, 3, null, $homogeneousProfiles
);
check_sampling(count($selected) === 2,
    'A uniform large content type should need only two representatives.');
check_sampling($coverage['discovered'] === 100 && $coverage['skipped'] === 98,
    'Coverage should report discovered and skipped homogeneous pages.');
check_sampling($coverage['template_skipped'] === 98 && $coverage['limit_skipped'] === 0,
    'Template and global-limit omissions should be reported separately.');
check_sampling($coverage['templates'] === 1,
    'Homogeneous pages should form one template cluster.');
check_sampling(count($groups) === count($selected),
    'The selected group map must contain selected URLs only.');

$mixedUrls = [];
$mixedGroups = [];
$mixedProfiles = [];
for ($i = 1; $i <= 40; $i++) {
    $url = "https://example.test/content/item-{$i}/";
    $mixedUrls[] = $url;
    $mixedGroups[$url] = 'Pages';
    $mixedProfiles[$url] = $i % 2 === 0
        ? fixture_profile(
            'page-template|page-template-landing-php',
            ['tag:main:1', 'tag:section:9-16', 'component:hero', 'component:cta']
        )
        : fixture_profile(
            'page-template|page-template-standard-php',
            ['tag:main:1', 'tag:section:2-4', 'component:sidebar']
        );
}
[$mixedSelected, , $mixedCoverage] = representative_sample(
    $mixedUrls, $mixedGroups, 3, null, $mixedProfiles
);
check_sampling($mixedCoverage['templates'] === 2,
    'Different templates inside one content type must not be collapsed together.');
check_sampling(count($mixedSelected) === 4,
    'Two uniform template clusters should each retain two representatives.');

[$limitedSelected, , $limitedCoverage] = representative_sample(
    $mixedUrls, $mixedGroups, 3, 2, $mixedProfiles
);
check_sampling(count($limitedSelected) === 2 && $limitedCoverage['limit_skipped'] === 2,
    'A global page cap should be applied after representative selection and reported separately.');

$smallUrls = array_slice($homogeneousUrls, 0, 3);
$smallGroups = array_intersect_key($homogeneousGroups, array_fill_keys($smallUrls, true));
$smallProfiles = array_intersect_key($homogeneousProfiles, array_fill_keys($smallUrls, true));
[$smallSelected] = representative_sample(
    $smallUrls, $smallGroups, 3, null, $smallProfiles
);
check_sampling($smallSelected === $smallUrls,
    'Groups at or below the maximum must keep every page.');

$roundRobinUrls = ['a1', 'a2', 'a3', 'b1', 'b2'];
$roundRobinGroups = ['a1' => 'A', 'a2' => 'A', 'a3' => 'A', 'b1' => 'B', 'b2' => 'B'];
check_sampling(
    limit_urls_round_robin($roundRobinUrls, $roundRobinGroups, 3) === ['a1', 'b1', 'a2'],
    'The global URL limit should be distributed across groups.'
);

$htmlA = <<<'HTML'
<!doctype html><html><body class="single single-product product-template-default">
<main><article><h1>First product</h1><section class="hero">Text</section><section>Details</section></article></main>
</body></html>
HTML;
$htmlB = <<<'HTML'
<!doctype html><html><body class="single single-product product-template-default">
<main><article><h1>A different title</h1><section class="hero">Much longer body copy here</section><section>Other details</section></article></main>
</body></html>
HTML;
$profileA = template_profile_from_html(
    $htmlA, 'https://example.test/products/a/', 'Products'
);
$profileB = template_profile_from_html(
    $htmlB, 'https://example.test/products/b/', 'Products'
);
check_sampling($profileA['content_type'] === 'Product',
    'WordPress single-product should refine the content type.');
check_sampling(template_profile_similarity($profileA, $profileB) >= 0.9,
    'Different page text should not split an otherwise shared template.');

$landing = template_profile_from_html(
    '<html><body class="page-template page-template-landing-php"><main><section></section></main></body></html>',
    'https://example.test/landing/', 'Pages'
);
check_sampling(template_profile_similarity($profileA, $landing) === 0.0,
    'Conflicting explicit template markers should never cluster.');

$candidateA = representative_candidates($homogeneousUrls);
$candidateB = representative_candidates($homogeneousUrls);
check_sampling($candidateA === $candidateB && count($candidateA) === 12,
    'Candidate selection should be deterministic and bounded.');

$coverageHtml = sampling_coverage_section([
    'enabled' => true,
    'maximum' => 3,
    'groups' => [
        'Pages & Landing' => [
            'discovered' => 10,
            'templates' => 2,
            'selected' => 1,
            'template_skipped' => 9,
            'limit_skipped' => 0,
        ],
    ],
]);
check_sampling(strpos($coverageHtml, 'Representative Scan Coverage') !== false,
    'Sampled reports should include the coverage section.');
check_sampling(strpos($coverageHtml, 'Pages &amp; Landing') !== false,
    'Coverage labels must remain HTML escaped.');
check_sampling(sampling_coverage_section(['enabled' => false]) === '',
    'Full scans should not show a representative-coverage section.');

$sampleResult = [[
    'url' => 'https://example.test/a/',
    'group' => 'Pages',
    'ok' => true,
    'violations' => [],
    'incomplete' => [],
]];
$sampleAgg = aggregate($sampleResult);
$sampleCoverage = [
    'enabled' => true,
    'discovered' => 10,
    'selected' => 1,
    'skipped' => 9,
    'template_skipped' => 9,
    'limit_skipped' => 0,
    'templates' => 2,
    'maximum' => 3,
    'groups' => [
        'Pages' => [
            'discovered' => 10,
            'templates' => 2,
            'selected' => 1,
            'template_skipped' => 9,
            'limit_skipped' => 0,
        ],
    ],
];
$developerReport = build_html(
    $sampleResult,
    ['https://example.test/a/' => 'Pages'],
    $sampleAgg,
    'https://example.test/sitemap.xml?a=1&b=2',
    '2026-07-28 12:00',
    'wcag22aa',
    '4.12.1',
    null,
    $sampleCoverage
);
$clientReport = build_client_html(
    $sampleResult,
    ['https://example.test/a/' => 'Pages'],
    $sampleAgg,
    'https://example.test/sitemap.xml?a=1&b=2',
    '2026-07-28 12:00',
    'wcag22aa',
    '4.12.1',
    null,
    $sampleCoverage
);
check_sampling(
    strpos($developerReport, 'Representative Scan Coverage') !== false
        && strpos($clientReport, 'Representative Scan Coverage') !== false,
    'Both report views should disclose representative coverage.'
);
check_sampling(
    strpos($developerReport, 'a=1&amp;b=2') !== false
        && strpos($developerReport, 'Representative pages tested') !== false,
    'The detailed report should escape its target and label representative scope.'
);

$snapshot = build_snapshot($sampleAgg, [
    'generatedAt' => '2026-07-28 12:00',
    'sitemap' => 'https://example.test/sitemap.xml',
    'tags' => 'wcag22aa',
    'engine' => '4.12.1',
    'pages' => 1,
    'sampling' => $sampleCoverage,
]);
check_sampling(
    $snapshot['representativeScan'] === true
        && $snapshot['discoveredPages'] === 10
        && $snapshot['skippedPages'] === 9
        && $snapshot['detectedTemplates'] === 2,
    'Snapshots should retain representative scan scope.'
);

echo "OK: {$tests} template sampling assertions passed.\n";
