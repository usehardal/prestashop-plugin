<?php

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/php/settings_test.php';
require __DIR__ . '/php/script_tag_test.php';
require __DIR__ . '/php/events_test.php';
require __DIR__ . '/php/purchase_dedup_test.php';
require __DIR__ . '/php/ajax_fixture.php';
require __DIR__ . '/php/module_test.php';

if (isset($argv[1])) {
    file_put_contents($argv[1], json_encode($GLOBALS['storefrontCases']));
}
require __DIR__ . '/php/ajax_test.php';
require __DIR__ . '/php/round_one_test.php';

$backoffice = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/php/backoffice_constant_test.php');
passthru($backoffice, $backofficeStatus);
if ($backofficeStatus !== 0) {
    $GLOBALS['hardal_failed']++;
    echo "FAIL back office constant subprocess\n";
} else {
    $GLOBALS['hardal_passed']++;
}

echo "\n{$GLOBALS['hardal_passed']} passed, {$GLOBALS['hardal_failed']} failed\n";
exit($GLOBALS['hardal_failed'] > 0 ? 1 : 0);
