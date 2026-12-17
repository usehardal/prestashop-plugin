<?php

function renderedConfig($module)
{
    return configFromHtml($module->hookDisplayHeader([]) . $module->hookDisplayBeforeBodyClosingTag([]));
}

$module = configuredModule();
$cookie = $module->context->cookie;
$cookie->session_id = 12;
$customer = $module->context->customer;
$customer->id = 7;
$customer->logged = true;
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
$customer->is_guest = true;
$module->hookActionAuthentication(['customer' => $customer]);
$customer->is_guest = false;
$module->hookActionCustomerAccountAdd(['newCustomer' => (object) ['is_guest' => true]]);
$module->hookActionCustomerAccountAdd([]);
$db = Db::getInstance();
check_eq(renderedConfig(new Hardalanalytics())['accountEvent'], null, 'guest checkout and missing customer leave no event');
$module->hookActionAuthentication([]);
$module->hookActionCustomerAccountAdd(['newCustomer' => $customer]);
$module->hookActionAuthentication([]);
foreach (['id' => $customer, 'session_id' => $cookie] as $field => $object) {
    ++$object->$field;
    check_eq(renderedConfig(new Hardalanalytics())['accountEvent'], null, 'account scoped to ' . $field);
    --$object->$field;
}
$module->context->controller->ajax = true;
check_eq($module->hookDisplayHeader([]), '', 'AJAX cannot consume account event');
$module->context->controller->ajax = false;
$module->context->shop->id = 2;
check_eq(renderedConfig(new Hardalanalytics())['accountEvent'], null, 'account scoped to shop');
$module->context->shop->id = 1;
$config = renderedConfig($module);
check_eq($config['accountEvent'], 'sign_up', 'registration wins in either hook order');
check_eq($config['identity']['userId'], '7', 'enabled account event has identity');
check_eq($db->rows, [], 'no account storage in module tables');
check_eq(renderedConfig(new Hardalanalytics())['identity'], null, 'no repeat identity');
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 0);
$module->hookActionAuthentication([]);
$config = renderedConfig(new Hardalanalytics());
check_eq([$config['accountEvent'], $config['identity']], ['login', null], 'login without opt-in');
$module->hookActionAuthentication([]);
$_SESSION['hardalanalytics_account'][1]['expires'] = time() - 1;
check_eq(renderedConfig(new Hardalanalytics())['accountEvent'], null, 'expired event ignored');
check_eq($cookie->writes, 0, 'account hooks never write cookies');

$db->grant = true;
check(!renderedConfig(new Hardalanalytics())['savedGrant'], 'no cross-shop consent');
Shop::$multishop = false;
check(renderedConfig(new Hardalanalytics())['savedGrant'], 'saved customer grant');
check(strpos(end($db->sql), 'request_type = 1 AND id_module = 19 AND id_customer = 7 AND id_guest = 0') !== false, 'customer and module filtered');
$customer->logged = false;
$cookie->id_guest = 23;
check(renderedConfig(new Hardalanalytics())['savedGrant'], 'saved guest grant');
check(strpos(end($db->sql), 'id_customer = 0 AND id_guest = 23') !== false, 'guest filtered');
$module = new Hardalanalytics();
check(strpos($module->hookDisplayHeader([]), 'data-consent="granted"') !== false, 'a stored grant starts the tracker granted');
$cookie->hardalanalytics_denied = '2026-12-16 10:00:00';
renderedConfig(new Hardalanalytics());
check(strpos(end($db->sql), "AND date_add > '2026-12-16 10:00:00'") !== false, 'a recorded withdrawal only lets a later grant count');
$cookie->hardalanalytics_denied = "x' OR 1=1";
renderedConfig(new Hardalanalytics());
check(strpos(end($db->sql), 'OR 1=1') === false, 'a malformed withdrawal value never reaches SQL');
unset($cookie->hardalanalytics_denied);
check_eq(renderedConfig(new Hardalanalytics())['withdrawUrl'], 'https://shop.example/module/hardalanalytics/withdraw?ajax=1', 'withdraw URL asks PrestaShop for the ajax response');
check_eq(renderedConfig(new Hardalanalytics())['grantUrl'], 'https://shop.example/module/hardalanalytics/grant?ajax=1', 'grant URL asks PrestaShop for the ajax response');
$db->grant = false;
check(!renderedConfig(new Hardalanalytics())['savedGrant'], 'missing record leaves consent unknown');

GDPRLog::$logs = [];
$cookie->hardalanalytics_denied = '2026-12-16 10:00:00';
$writes = $cookie->writes;
check((new Hardalanalytics())->recordGrant(), 'guest grant recorded');
check_eq(GDPRLog::$logs, [[0, 'consent', 19, 23]], 'guest grant logged for this module and guest only');
check_eq([$cookie->hardalanalytics_denied, $cookie->writes], ['2026-12-16 10:00:00', $writes], 'a grant leaves the visitor cookie alone');
$customer->logged = true;
check((new Hardalanalytics())->recordGrant(), 'customer grant recorded');
check_eq(end(GDPRLog::$logs), [7, 'consent', 19, 0], 'customer grant logged without the guest');
$customer->logged = false;
GDPRLog::$result = false;
check(!(new Hardalanalytics())->recordGrant(), 'failed log reports no grant');
GDPRLog::$result = true;
unset($cookie->hardalanalytics_denied);
$guest = $cookie->id_guest;
$cookie->id_guest = 0;
$count = count(GDPRLog::$logs);
check(!(new Hardalanalytics())->recordGrant(), 'no visitor, no grant');
$cookie->id_guest = $guest;
Shop::$multishop = true;
check(!(new Hardalanalytics())->recordGrant(), 'no grant in multishop, matching the saved-grant lookup');
Shop::$multishop = false;
foreach (['1.4.5', '1.4.6', '2.0.1'] as $version) {
    Module::$psgdprVersion = $version;
    check(!(new Hardalanalytics())->recordGrant(), 'no Hardal grant row with psgdpr ' . $version);
}
Module::$psgdprVersion = '1.4.4';
check_eq(count(GDPRLog::$logs), $count, 'refused grants write nothing');

require_once dirname(__DIR__, 2) . '/hardalanalytics/controllers/front/grant.php';
$grant = new HardalanalyticsGrantModuleFrontController();
$grant->module = new Hardalanalytics();
$server = $_SERVER;
foreach ([
    'same-origin fetch metadata' => [['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], 1],
    'cross-site fetch metadata' => [['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://shop.example'], 0],
    'matching origin without fetch metadata' => [['REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://SHOP.example'], 1],
    'same-site fetch metadata' => [['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'same-site', 'HTTP_ORIGIN' => 'https://shop.example'], 0],
    'foreign origin' => [['REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://evil.example'], 0],
    'null origin' => [['REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'null'], 0],
    'origin on another port' => [['REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://shop.example:8443'], 0],
    'no origin' => [['REQUEST_METHOD' => 'POST'], 0],
    'GET' => [['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], 0],
] as $name => [$headers, $added]) {
    $_SERVER = ['HTTP_HOST' => 'shop.example'] + $headers;
    $count = count(GDPRLog::$logs);
    $grant->displayAjax();
    check_eq(count(GDPRLog::$logs) - $count, $added, 'grant controller: ' . $name);
}
$_SERVER = $server;
check(strpos((new Hardalanalytics())->hookDisplayHeader([]), 'data-consent') === false, 'no stored grant leaves the tag without consent');
Shop::$multishop = true;

$module = configuredModule();
foreach ($module->hooks as $hook) {
    check(method_exists($module, 'hook' . $hook), 'registered hook exists ' . $hook);
}
fillHatProduct();
Product::$attributes['3:7'] = [['group' => 'Color', 'name' => 'Red', 'id_attribute' => 8]];
Combination::$fixtures[7] = ['id_product' => 3, 'reference' => 'RED'];
Product::$prices['3:0:7'] = 9.50;
Tools::$values = ['id_product' => 3, 'group' => [1 => 8]];
$module->context->controller->php_self = 'product';
$body = configFromHtml($module->hookDisplayHeader([]))['product'];
check_eq($body['payload']['value'], 9.50, 'attribute groups price the selected combination');
$json = '{"id_product_attribute":7,"details":{}}';
$module->hookActionAjaxDieProductControllerDisplayAjaxRefreshBefore(['value' => &$json]);
check_eq(json_decode($json, true)['hardal'], $body, 'native product refresh contains server product');
check(strpos($json, '"details":{}') !== false, 'unchanged native JSON');
Product::$defaults[3] = 7;
$module->context->controller->php_self = 'category';
$json = '{"products":[{"id_product":3}]}';
$module->hookActionAjaxDieCategoryControllerDoProductSearchBefore(['value' => &$json]);
$list = json_decode($json, true)['hardal'];
check_eq($list['keys'], ['3:0'], 'listing preserves original DOM key');
check_eq($list['payload']['items'][0]['item_id'], 'RED', 'listing uses default combination SKU');
Product::$priceCarts = [];
$module->buildAddToCartPayload(3, 0, 1, 3);
check_eq(Product::$priceCarts, [1], 'product price uses the current cart ID');
check_eq(array_slice(Product::$priceQuantities, -1), [3], 'price uses requested quantity');

$module = configuredModule();
$cart = $module->context->cart;
$cart->products = [['id_product' => 3, 'id_product_attribute' => 7, 'id_customization' => 9,
    'name' => 'Hat', 'cart_quantity' => 2, 'price_with_reduction_without_tax' => 11]];
$json = '{"success":true}';
$module->hookActionAjaxDieCartControllerDisplayAjaxUpdateBefore(['value' => &$json]);
$baseline = json_decode($json, true)['hardal'];
$json = '{"preview":"summary"}';
$module->hookActionAjaxDieOrderControllerDisplayAjaxSelectDeliveryOptionBefore(['value' => &$json]);
check_eq(json_decode($json, true)['hardal'], $baseline, 'delivery response refreshes checkout totals');
check_eq($baseline['keys'], ['3:7:9'], 'cart snapshots keep customization keys');
check_eq($baseline['payload']['items'][0]['price'], 11, 'cart snapshot preserves customization price');
check(!isset($baseline['payload']['items'][0]['cart_key']), 'internal keys stay outside analytics items');
check(!$module->servePurchase(13, 'invalid'), 'invalid key rejected');
check_eq($module->servePurchase(13, 'fixture')['transaction_id'], 'REF', 'guest confirmation can fetch a purchase');
check(!$module->servePurchase(13, 'fixture'), 'purchase served once');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '33333333-3333-4333-8333-333333333333');
check($module->servePurchase(13, 'fixture') !== null, 'purchase guard scoped to destination');

$module = configuredModule();
$module->context->controller->php_self = 'order-confirmation';
$header = $module->hookDisplayHeader([]);
$cleanup = strpos($header, 'history.replaceState');
check($cleanup !== false && $cleanup < strpos($header, '/tracker.js'),
    'confirmation drops the receipt parameters from the address before the tracker loads');
check(strpos($header, '"id_cart","key","secure_key"') !== false, 'cart ID and order key are both removed');
$module = configuredModule();
check(strpos($module->hookDisplayHeader([]), 'replaceState') === false, 'other pages keep their address');

foreach (['password', 'password-reset'] as $page) {
    $module = configuredModule();
    $module->context->controller->php_self = $page;
    check_eq($module->hookDisplayHeader([]), '', 'no tracker on ' . $page);
}
$_SERVER['QUERY_STRING'] = 'reset_token=fixture';
check_eq(configuredModule()->hookDisplayHeader([]), '', 'credential URLs excluded');
unset($_SERVER['QUERY_STRING']);

foreach (['<a href="/cart?x=1&amp;token=fixture">', "<area href='/reset?key=fixture'>"] as $link) {
    $module = configuredModule();
    $html = $module->hookDisplayHeader([]) . $link;
    $module->hookActionOutputHTMLBefore(['html' => &$html]);
    check(strpos($html, 'data-auto-track="false"') !== false && strpos($html, $link) !== false,
        'sensitive links suppress automatic tracking without rewriting the URL');
}
