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
check_eq(hardalRequest($module, 'Identity', ['consent' => 'granted']), ['ok' => false, 'error' => 'token'], 'token is scoped to shop');
$module->context->shop->id = 1;
fillHatProduct();
Product::$attributes['3:7'] = [['group' => 'Color', 'name' => 'Red', 'id_attribute' => 8]];
Combination::$fixtures[7] = ['id_product' => 3, 'reference' => 'RED'];
Product::$prices['3:0:7'] = 9.50;
$body = hardalRequest($module, 'Snapshot', ['id_product' => '3', 'quantity' => '1', 'attributes' => '8']);
check_eq($body['payload']['value'], 9.50, 'attribute groups price the selected combination');
check_eq($body['payload']['items'][0]['item_variant'], 'Color: Red', 'group snapshot includes variant');
$module->hookActionWishlistAddProduct(['customerId' => 7, 'idProduct' => 3, 'idProductAttribute' => 7]);
$wish = hardalRequest($module, 'Authevent', [])['events'][0];
check_eq($wish['name'], 'add_to_wishlist', 'wishlist hook queues confirmed addition');
check_eq($wish['payload']['items'][0]['item_id'], 'RED', 'wishlist prices original combination');
check_eq($module->claimDeliveries()['events'], [], 'wishlist is leased once');
$db = Db::getInstance();
$again = hardalRequest($module, 'Authevent', ['resume' => $wish['receipt']])['events'][0];
check_eq($module->claimDeliveries($wish['receipt'])['events'], [], 'transferred lease cannot be replayed twice');
check($again['id'] === $wish['id'] && $again['receipt'] !== $wish['receipt'], 'abandoned wishlist claim rotates receipt');
check(!$module->acknowledgeDelivery($wish['id'], $wish['receipt']), 'stale receipt rejected');
check($module->acknowledgeDelivery($again['id'], $again['receipt']), 'current receipt accepted');
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(17)]);
check_eq(Configuration::$readGroup, 9, 'refund resolves order shop group');
$savedSource = Configuration::get(Hardalanalytics::KEY_SOURCE);
$otherSource = '33333333-3333-4333-8333-333333333333';
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $otherSource);
check_eq($module->claimDeliveries()['events'], [], 'refund never crosses a source change');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $savedSource);
$refund = $module->claimDeliveries()['events'][0];
check_eq($refund['payload'], ['transaction_id' => 'REF', 'currency' => 'USD', 'value' => 12.34], 'credit slip uses original transaction and currency');
check_eq($module->claimDeliveries()['events'], [], 'credit slip is claimed once');
$db->rows[$refund['id']]['lease_end'] = 0;
$retry = hardalRequest($module, 'Authevent', [])['events'][0];
check_eq($retry['id'], $refund['id'], 'unacknowledged refund returns after expiry');
$ack = ['received' => '1', 'receipt' => $retry['receipt'], 'id' => $retry['id']];
$module->context->customer->id = 8;
check(!hardalRequest($module, 'Authevent', $ack)['ok'], 'foreign receipt owner rejected');
$module->context->customer->id = 7;
check(hardalRequest($module, 'Authevent', $ack)['ok'] && hardalRequest($module, 'Authevent', $ack)['ok'], 'refund acknowledgement idempotent');
check_eq($module->claimDeliveries()['events'], [], 'acknowledged refund gone');
for ($id = 100; $id < 110; ++$id) {
    $module->hookActionObjectOrderSlipAddAfter(['object' => (object) ['id' => $id, 'id_order' => 1]]);
}
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(18)]);
$module->claimDeliveries();
check_eq($module->claimDeliveries()['events'][0]['name'], 'refund', 'ten invalid slips cannot starve newer refunds');

$module = configuredModule();
$order = new Order(1);
Tools::$values = ['key' => 'fixture', 'id_cart' => 13];
$module->hookDisplayOrderConfirmation(['order' => $order]);
$module->hookDisplayOrderConfirmation(['order' => $order]);
$module->context->cookie = new HardalTestCookie();
$module = new Hardalanalytics();
$purchase = hardalRequest($module, 'Authevent', [])['events'];
check(count($purchase) === 1 && $purchase[0]['name'] === 'purchase', 'confirmation persists once before bootstrap');
$ack = ['received' => '1', 'id' => $purchase[0]['id'], 'receipt' => $purchase[0]['receipt']];
check(hardalRequest($module, 'Authevent', $ack)['ok'], 'purchase acknowledged off confirmation');
check($module->purchaseSnapshot($order, 13, 'fixture') === null, 'receipt updates server history after guest logout');
Tools::$values = ['key' => 'fixture', 'id_cart' => 13];
$module->hookDisplayOrderConfirmation(['order' => $order]);
check_eq($module->claimDeliveries()['events'], [], 'same source suppresses claimed purchase');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $otherSource);
$module->hookDisplayOrderConfirmation(['order' => $order]);
check_eq($module->claimDeliveries()['events'][0]['payload']['transaction_id'], 'REF', 'new source eligible after purchase acknowledgement');
