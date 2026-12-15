<?php

echo "\n# script tag and output guard\n";

$builder = new HardalScriptTagBuilder(new HardalSettingsValidator());

$tag = $builder->renderTag(
    'https://analytics.example.com',
    'a"b<c>',
    'd&e',
    true,
    false
);
check($tag === '<script type="application/json" id="hardalanalytics-tracker" data-src="https://analytics.example.com/tracker.js" data-tenant-id="a&quot;b&lt;c&gt;" data-source-id="d&amp;e" data-auto-track="true" data-spa="false"></script>', 'attributes are escaped and switches match');
check(strpos($tag, 'data-consent') === false, 'the tag does not set data-consent');
check(substr_count($tag, '<script') === 1, 'renderTag emits one script tag');

$ready = $builder->renderIfReady([
    'tracking_domain' => 'https://analytics.example.com/',
    'tenant_id' => '11111111-1111-4111-8111-111111111111',
    'source_id' => '22222222-2222-4222-8222-222222222222',
]);
check(strpos($ready, 'src="https://analytics.example.com/tracker.js"') !== false, 'ready tag uses the normalized domain');
check(strpos($ready, 'data-tenant-id="11111111-1111-4111-8111-111111111111"') !== false, 'ready tag includes the tenant id');
check(strpos($ready, 'data-source-id="22222222-2222-4222-8222-222222222222"') !== false, 'ready tag includes the source id');
check(strpos($ready, 'data-auto-track="true"') !== false, 'auto-track defaults to true');
check(strpos($ready, 'data-spa="true"') !== false, 'spa defaults to true');
check(substr_count($ready, '/tracker.js') === 1, 'ready output contains one tracker src');

$off = $builder->renderIfReady([
    'tracking_domain' => 'https://analytics.example.com',
    'tenant_id' => '11111111-1111-4111-8111-111111111111',
    'source_id' => '22222222-2222-4222-8222-222222222222',
    'auto_track' => 0,
    'spa' => '0',
]);
check(strpos($off, 'data-auto-track="false"') !== false && strpos($off, 'data-spa="false"') !== false, 'explicit off switches are written as false');

foreach ([
    ['tracking_domain' => '', 'tenant_id' => '11111111-1111-4111-8111-111111111111', 'source_id' => '22222222-2222-4222-8222-222222222222'],
    ['tracking_domain' => 'https://analytics.example.com', 'tenant_id' => '', 'source_id' => '22222222-2222-4222-8222-222222222222'],
    ['tracking_domain' => 'https://analytics.example.com', 'tenant_id' => '11111111-1111-4111-8111-111111111111', 'source_id' => ''],
    ['tracking_domain' => 'http://analytics.example.com', 'tenant_id' => '11111111-1111-4111-8111-111111111111', 'source_id' => '22222222-2222-4222-8222-222222222222'],
    ['tracking_domain' => 'https://analytics.example.com/path', 'tenant_id' => '11111111-1111-4111-8111-111111111111', 'source_id' => '22222222-2222-4222-8222-222222222222'],
    ['tracking_domain' => 'https://analytics.example.com', 'tenant_id' => 'bad id', 'source_id' => '22222222-2222-4222-8222-222222222222'],
] as $settings) {
    check($builder->renderIfReady($settings) === '', 'output guard blocks ' . json_encode($settings));
}
