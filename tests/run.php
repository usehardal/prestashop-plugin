<?php

session_start(['use_cookies' => 0]);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/php/settings_test.php';
require __DIR__ . '/php/script_tag_test.php';
require __DIR__ . '/php/events_test.php';
require __DIR__ . '/php/module_test.php';

if (isset($argv[1])) {
    file_put_contents($argv[1], json_encode($GLOBALS['storefrontCases']));
}
require __DIR__ . '/php/ajax_test.php';
require __DIR__ . '/php/round_one_test.php';
require __DIR__ . '/php/round_two_test.php';
require __DIR__ . '/php/round_three_test.php';

$login = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/php/login_redirect_test.php');
passthru($login, $loginStatus);
check_eq($loginStatus, 0, 'redirect opens the platform session after login');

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
