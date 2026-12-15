<?php

require dirname(__DIR__) . '/bootstrap.php';

$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
$module->context->cookie->session_id = 12;
$customer = $module->context->customer;
$customer->id = 7;
$customer->logged = true;
$module->context->controller->php_self = 'authentication';
$module->hookActionAuthentication(['customer' => $customer]);
$module->hookDisplayHeader([]);

// Simulate redirectWithNotifications opening the session after the login hook.
// Run after the module's shutdown callback, then reopen the session like the next request.
register_shutdown_function(function () use ($module) {
    session_write_close();
    session_start();
    $module->context->controller->php_self = 'my-account';
    $page = new Hardalanalytics();
    $page->hookDisplayHeader([]);
    $config = configFromHtml($page->hookDisplayBeforeBodyClosingTag([]));
    session_destroy();
    if (($config['accountEvent'] ?? null) !== 'login' || ($config['identity']['userId'] ?? null) !== '7') {
        exit(1);
    }
});
session_start(['use_cookies' => 0]);
