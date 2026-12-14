<?php

echo "\n# settings validation\n";

$validator = new HardalSettingsValidator();

$valid = $validator->validate([
    'tracking_domain' => ' HTTPS://Analytics.Example.com/ ',
    'tenant_id' => ' 11111111-1111-4111-8111-111111111111 ',
    'source_id' => '22222222-2222-4222-8222-222222222222',
    'auto_track' => '1',
    'spa' => '0',
]);
check($valid['valid'] === true, 'valid settings pass');
check_eq($valid['errors'], [], 'valid settings have no errors');
check_eq($valid['settings']['tracking_domain'], 'https://analytics.example.com', 'trailing slash and case are normalized');
check_eq($valid['settings']['tenant_id'], '11111111-1111-4111-8111-111111111111', 'tenant id is trimmed');
check_eq($valid['settings']['auto_track'], true, 'auto-track on is saved');
check_eq($valid['settings']['spa'], false, 'spa off is saved');

$port = $validator->normalizeDomain('https://analytics.example.com:8443/');
check($port['ok'] === true && $port['value'] === 'https://analytics.example.com:8443', 'https port is allowed and the slash is removed');

$localhost = $validator->normalizeDomain('https://localhost');
check($localhost['ok'] === true && $localhost['value'] === 'https://localhost', 'localhost https URL is allowed');

$cases = [
    '' => 'domain_required',
    '   ' => 'domain_required',
    'http://analytics.example.com' => 'domain_invalid',
    'https://analytics.example.com/tracker.js' => 'domain_invalid',
    'https://analytics.example.com/collect/' => 'domain_invalid',
    'https://analytics.example.com?x=1' => 'domain_invalid',
    'https://analytics.example.com#frag' => 'domain_invalid',
    'https://user:pass@analytics.example.com' => 'domain_invalid',
    'ftp://analytics.example.com' => 'domain_invalid',
    'javascript:alert(1)' => 'domain_invalid',
    'https://' => 'domain_invalid',
    'not a url' => 'domain_invalid',
    'https://analytics.example.com//' => 'domain_invalid',
    'https://analytics.example.com:0' => 'domain_invalid',
];
foreach ($cases as $input => $error) {
    $result = $validator->normalizeDomain($input);
    check($result['ok'] === false && $result['error'] === $error, 'domain "' . $input . '" is ' . $error);
}

check($validator->normalizeId('')['error'] === 'required', 'empty tenant id is required');
check($validator->normalizeId('   ')['error'] === 'required', 'blank tenant id is required');
check($validator->normalizeId('bad id')['error'] === 'invalid', 'tenant id with a space is invalid');
check($validator->normalizeId('<script>')['error'] === 'invalid', 'tenant id with markup is invalid');
check($validator->normalizeId('a"b')['error'] === 'invalid', 'tenant id with a quote is invalid');
check($validator->normalizeId(str_repeat('a', 128))['ok'] === false, '128 character id is invalid');
check($validator->normalizeId(str_repeat('a', 129))['error'] === 'invalid', '129 character id is invalid');
check($validator->normalizeId('ten-ant.1_ok')['ok'] === false, 'tenant slugs are invalid');

$missing = $validator->validate([
    'tracking_domain' => '',
    'tenant_id' => '',
    'source_id' => 'bad id',
]);
check_eq($missing['errors'], ['domain_required', 'tenant_required', 'source_invalid'], 'all missing and invalid fields are reported together');
check($missing['valid'] === false, 'incomplete settings are rejected');

$ready = $validator->ready([
    'tracking_domain' => 'https://analytics.example.com/',
    'tenant_id' => '11111111-1111-4111-8111-111111111111',
    'source_id' => '22222222-2222-4222-8222-222222222222',
]);
check($ready['ok'] === true && $ready['settings']['auto_track'] === true && $ready['settings']['spa'] === true, 'missing switches default to on at output time');

$explicitOff = $validator->ready([
    'tracking_domain' => 'https://analytics.example.com',
    'tenant_id' => '11111111-1111-4111-8111-111111111111',
    'source_id' => '22222222-2222-4222-8222-222222222222',
    'auto_track' => '0',
    'spa' => 0,
]);
check($explicitOff['ok'] === true && $explicitOff['settings']['auto_track'] === false && $explicitOff['settings']['spa'] === false, 'stored 0 keeps a switch off');
$again = $validator->ready($explicitOff['settings']);
check($again['ok'] === true && $again['settings']['auto_track'] === false && $again['settings']['spa'] === false, 'a second validation pass keeps an explicit off');

$blocked = $validator->ready([
    'tracking_domain' => 'https://analytics.example.com/path',
    'tenant_id' => '11111111-1111-4111-8111-111111111111',
    'source_id' => '22222222-2222-4222-8222-222222222222',
    'auto_track' => 1,
    'spa' => 1,
]);
check($blocked['ok'] === false, 'a saved path URL is not ready for output');

$blockedId = $validator->ready([
    'tracking_domain' => 'https://analytics.example.com',
    'tenant_id' => 'tenant 1',
    'source_id' => '22222222-2222-4222-8222-222222222222',
]);
check($blockedId['ok'] === false, 'a saved invalid tenant id is not ready for output');
check(!$validator->normalizeDomain('https://shop..example')['ok'], 'invalid DNS labels are rejected');
