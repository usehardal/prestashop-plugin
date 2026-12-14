<?php

class ModuleFrontController
{
    public $module;
    public $context;
}

foreach (['authevent', 'identity', 'snapshot'] as $controller) {
    require_once dirname(__DIR__, 2) . '/hardalanalytics/controllers/front/' . $controller . '.php';
}

function hardalRequest($module, $name, $params)
{
    $class = 'Hardalanalytics' . $name . 'ModuleFrontController';
    $controller = new $class();
    $controller->module = $module;
    $controller->context = $module->context;
    $_POST = Tools::$values = $params;
    ob_start();
    $controller->displayAjax();

    return json_decode(ob_get_clean(), true);
}

$module = configuredModule();
$module->context->customer->id = 7;
$module->context->customer->logged = true;
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['REQUEST_METHOD'] = 'GET';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1']), ['ok' => false], 'GET cannot bootstrap');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1']), ['ok' => false], 'foreign origin cannot bootstrap');
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => 'old']), ['ok' => false], 'stale cached tenant cannot bootstrap');
$bootstrap = hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()]);
check(!empty($bootstrap['token']), 'private token bootstrap');
check_eq(hardalRequest($module, 'Identity', ['consent' => 'granted']), ['ok' => false], 'identity requires token');
$_SERVER['HTTP_X_HARDAL_TOKEN'] = $bootstrap['token'];
check_eq(hardalRequest($module, 'Identity', []), ['ok' => false], 'identity requires consent signal');
check_eq(hardalRequest($module, 'Identity', ['consent' => 'granted'])['userId'], '7', 'identity uses session customer');
$module->context->shop->id = 2;
check_eq(hardalRequest($module, 'Identity', ['consent' => 'granted']), ['ok' => false], 'token is scoped to shop');
$module->context->shop->id = 1;
fillHatProduct();
Product::$attributes['3:7'] = [['group' => 'Color', 'name' => 'Red', 'id_attribute' => 8]];
Combination::$fixtures[7] = ['id_product' => 3, 'reference' => 'RED'];
Product::$prices['3:0:7'] = 9.50;
$body = hardalRequest($module, 'Snapshot', ['id_product' => '3', 'quantity' => '1', 'attributes' => '8']);
check_eq($body['payload']['value'], 9.50, 'attribute groups price the selected combination');
check_eq($body['payload']['items'][0]['item_variant'], 'Color: Red', 'group snapshot includes variant');
$module->hookActionWishlistAddProduct(['customerId' => 7, 'idProduct' => 3, 'idProductAttribute' => 7]);
check_eq(hardalRequest($module, 'Authevent', [])['wishlist'], [[3, 7]], 'wishlist hook queues confirmed addition');
check_eq($module->consumeWishlist(), [], 'wishlist is consumed once');
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(17)]);
$savedSource = Configuration::get(Hardalanalytics::KEY_SOURCE);
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '33333333-3333-4333-8333-333333333333');
check_eq($module->consumeRefunds(), [], 'refund never crosses a source change');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $savedSource);
check_eq($module->consumeRefunds(), [['transaction_id' => 'REF', 'currency' => 'USD', 'value' => 12.34]], 'credit slip uses original transaction and currency');
check_eq($module->consumeRefunds(), [], 'credit slip is claimed once');
