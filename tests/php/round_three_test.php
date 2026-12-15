<?php

$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
$module->context->cookie->session_id = 12;
$customer = $module->context->customer;
$customer->id = 7;
$customer->logged = true;
$module->context->controller->php_self = 'authentication';
$module->hookActionAuthentication(['customer' => $customer]);
// AuthController builds the header, then redirects without rendering the body.
check(configFromHtml($module->hookDisplayHeader([])) === null, 'discarded login header cannot consume identity');
$module->context->controller->php_self = 'my-account';
$config = renderedConfig(new Hardalanalytics());
check_eq([$config['accountEvent'], $config['identity']['userId']], ['login', '7'], 'redirect delivers login');
$config = renderedConfig(new Hardalanalytics());
check_eq([$config['accountEvent'], $config['identity']], [null, null], 'login is consumed once');

foreach (['', '<a href="/fr/confirmation?id_cart=13&amp;key=fixture">FR</a>'] as $link) {
    $module = configuredModule();
    $module->context->controller->php_self = 'order-confirmation';
    $_SERVER['QUERY_STRING'] = 'id_cart=13&key=fixture';
    $_GET = ['id_cart' => '13', 'key' => 'fixture'];
    Tools::$values = $_GET;
    foreach ([true, false] as $first) {
        $page = new Hardalanalytics();
        $html = $page->hookDisplayHeader([]) . $link;
        $page->hookActionOutputHTMLBefore(['html' => &$html]);
        check_eq(substr_count($html, 'data-auto-track="true"'), 1, 'one automatic tracker per receipt load');
        check_eq((bool) configFromHtml($html)['purchase'], $first, 'only first receipt includes purchase');
    }
    $html .= '<a href="/other?key=unrelated">Other</a>';
    $page->hookActionOutputHTMLBefore(['html' => &$html]);
    check(strpos($html, 'data-auto-track="false"') !== false, 'unrelated sensitive links remain protected');
    $_GET = [];
    unset($_SERVER['QUERY_STRING']);
}
