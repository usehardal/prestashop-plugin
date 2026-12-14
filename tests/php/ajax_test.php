<?php

$module = configuredModule();
$module->context->cookie->session_id = 'first';
$module->context->currency->iso_code = 'KWD';
$module->context->currency->precision = 3;
$module->context->customer->id = 7;
$module->context->customer->logged = true;
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$_SERVER['REQUEST_METHOD'] = 'GET';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()]), ['ok' => false], 'GET cannot bootstrap');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()]), ['ok' => false], 'foreign origin cannot bootstrap');
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
check_eq(hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => 'old']), ['ok' => false], 'stale cached tenant cannot bootstrap');
$bootstrap = hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()]);
check_eq($module->context->cookie->writes, 0, 'bootstrap never writes storefront cookie');
check_eq([$bootstrap['currency'], $bootstrap['precision']], ['KWD', 3], 'private currency and precision');
$module->context->currency->iso_code = 'EUR';
$module->context->currency->precision = 2;
check(!empty($bootstrap['token']), 'private token bootstrap');
$params = ['bootstrap' => '1', 'scope_id' => $module->trackingScope()];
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
Product::$defaults[3] = 7;
$list = hardalRequest($module, 'Snapshot', [
    'scope' => 'list', 'products' => '3-0', 'item_list_id' => 'tops', 'item_list_name' => 'Tops',
]);
check_eq($list['productKeys'], ['3:0'], 'listing preserves original DOM key');
check_eq($list['payload']['items'][0]['item_id'], 'RED', 'listing uses default combination SKU');
check_eq($list['payload']['items'][0]['item_variant'], 'Color: Red', 'listing uses default variant');
Product::$priceCarts = [];
hardalRequest($module, 'Snapshot', ['id_product' => '3', 'quantity' => '1', 'price_quantity' => '3']);
check_eq(array_slice(Product::$priceCarts, -2), [1, 1], 'both cart prices use the current cart ID');
$module->hookActionWishlistAddProduct(['customerId' => 7, 'idProduct' => 3, 'idProductAttribute' => 7]);
check_eq(array_slice(Product::$priceQuantities, -2), [3, 3], 'regular price uses the same quantity');
$grant = ['consent' => 'granted'];
$cookie = clone $module->context->cookie;
$module->hookActionCustomerAccountAdd([]);
$module->hookActionAuthentication([]);
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(19)]);
check_eq([Configuration::$readShop, Configuration::$readGroup], [1, 9], 'slip resolves order shop and group');
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(19)]);
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(20)]);
check(!hardalRequest($module, 'Authevent', [])['ok'], 'claims require consent');
$module->context->customer->logged = false;
check(!$module->claimEvents('granted')['ok'], 'guests cannot claim');
$module->context->customer->logged = true;
$module->context->customer->id = 8;
check_eq($module->claimEvents('granted')['events'], [], 'another customer cannot claim');
$module->context->customer->id = 7;
$module->context->cookie->session_id = 'second';
check(!hardalRequest($module, 'Identity', $grant)['ok'], 'token bound to session');
$module->context->cookie->session_id = 'first';
$source = Configuration::get(Hardalanalytics::KEY_SOURCE);
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '33333333-3333-4333-8333-333333333333');
check_eq($module->claimEvents('granted')['events'], [], 'another destination cannot claim');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $source);
$events = hardalRequest($module, 'Authevent', $grant)['events'];
check_eq(array_column($events, 'name'), ['add_to_wishlist', 'sign_up', 'refund'], 'signup suppresses login and shipping-only slip ignored');
check_eq($events[0]['payload']['items'][0]['item_id'], 'RED', 'native wishlist keeps combination');
check_eq($events[1]['payload'], ['method' => 'PrestaShop'], 'signup method');
check_eq($events[2]['payload'], ['transaction_id' => 'REF', 'currency' => 'USD', 'value' => 6.75], 'partial products only');
check_eq($module->claimEvents('granted')['events'], [], 'claims consume once');
$module = new Hardalanalytics();
$module->hookActionAuthentication([]);
check_eq($module->claimEvents('granted')['events'], [['name' => 'login', 'payload' => ['method' => 'PrestaShop']]], 'login method');
$module->hookActionAuthentication([]);
foreach (Db::getInstance()->rows as &$record) {
    $record['created'] = 1;
}
unset($record);
check_eq($module->claimEvents('granted')['events'], [], 'account expiry enforced');
for ($i = 21; $i <= 31; ++$i) {
    $module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip($i)]);
}
check_eq(count($module->claimEvents('granted')['events']), 10, 'bounded refund batch');
check_eq($module->claimEvents('granted')['events'][0]['payload']['value'], 12.34, 'full refund excludes shipping');
$order = ['scope' => 'purchase', 'id_cart' => '13', 'proof' => 'invalid'];
check(!hardalRequest($module, 'Snapshot', $order)['ok'], 'invalid proof rejected');
$order['proof'] = hash('sha256', $module->trackingScope() . ':13:fixture');
check_eq(hardalRequest($module, 'Snapshot', $order)['payload']['transaction_id'], 'REF', 'validated purchase returned');
check(!hardalRequest($module, 'Snapshot', $order)['ok'], 'purchase served once');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '33333333-3333-4333-8333-333333333333');
check($module->servePurchase(13, hash('sha256', $module->trackingScope() . ':13:fixture')) !== null, 'purchase guard scoped to destination');
check($module->context->cookie == $cookie, 'all private flows leave the shop cookie untouched');
unset($_SERVER['HTTP_X_REQUESTED_WITH']);
check(!hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()])['ok'], 'XHR header required');

$module = configuredModule();
$module->context->customer->logged = true;
$module->context->customer->id = 7;
for ($id = 100; $id < 110; ++$id) {
    $module->hookActionObjectOrderSlipAddAfter(['object' => (object) ['id' => $id, 'id_order' => 1]]);
}
$module->hookActionObjectOrderSlipAddAfter(['object' => new OrderSlip(18)]);
check_eq($module->claimEvents('granted')['events'], [], 'invalid slips discarded');
check_eq($module->claimEvents('granted')['events'][0]['name'], 'refund', 'invalid slips cannot starve newer refunds');
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['HTTP_ORIGIN'] = 'https://other.example';
$_SERVER['HTTP_HOST'] = 'shop.example';
check(!hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()])['ok'], 'reject foreign Origin');
unset($_SERVER['HTTP_ORIGIN']);
$module->context->customer->logged = false;
$module->context->customer->id = 0;
$_SERVER['HTTP_X_HARDAL_TOKEN'] = hardalRequest($module, 'Authevent', ['bootstrap' => '1', 'scope_id' => $module->trackingScope()])['token'];
$cart = $module->context->cart;
$cart->products = [['id_product' => 3, 'id_product_attribute' => 7, 'id_customization' => 9,
    'name' => 'Hat', 'cart_quantity' => 2, 'price_with_reduction_without_tax' => 11]];
$baseline = hardalRequest($module, 'Snapshot', ['scope' => 'cart']);
check_eq($baseline['keys'], ['3:7:9'], 'cart snapshots keep customization keys');
check_eq($baseline['payload']['items'][0]['price'], 11, 'cart snapshot preserves customization price');
check(!isset($baseline['payload']['items'][0]['cart_key']), 'internal keys stay outside analytics items');
$proof = hash('sha256', $module->trackingScope() . ':13:fixture');
check(hardalRequest($module, 'Snapshot', ['scope' => 'purchase', 'id_cart' => '13', 'proof' => $proof])['ok'], 'guest confirmation can fetch a purchase');
