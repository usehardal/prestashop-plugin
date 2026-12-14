<?php

$module = configuredModule();
fillHatProduct();
Configuration::$prices = false;
check($module->buildAddToCartPayload(3, 0, 1) === null, 'group price restriction blocks product');
check($module->buildListedProducts('list', 'List', '3-0') === null, 'group price restriction blocks list');
Configuration::$prices = true;
Configuration::updateValue('PS_CATALOG_MODE', 1);
check(!$module->buildAddToCartPayload(3, 0, 1), 'catalog without prices hides snapshots');
Configuration::updateValue('PS_CATALOG_MODE', 0);
Product::$fixtures[3]['categories'] = [8, 9, 10, 11, 12];
Category::$fixtures += [9 => 'Secret', 10 => 'Inactive', 11 => 'Other shop', 12 => 'Public'];
$item = $module->buildAddToCartPayload(3, 0, 1)['items'][0];
check_eq($item['item_url'], 'https://shop.example/product/3', 'product links omit private query and fragment');
check_eq($item['item_category2'], 'Public', 'extra categories require access, activity and shop');
$module->context->cart->products = [
    ['id_product' => 3, 'id_customization' => 5, 'price_with_reduction_without_tax' => 12, 'cart_quantity' => 1, 'name' => 'Hat'],
    ['id_product' => 3, 'id_customization' => 6, 'price_with_reduction_without_tax' => 15, 'cart_quantity' => 3, 'name' => 'Hat'],
];
check_eq($module->buildAddToCartPayload(3, 0, 2, 3, 6)['value'], 30, 'customization uses exact cart price');
check($module->buildAddToCartPayload(3, 0, 1, 1, 7) === null, 'unknown customization rejected');
Configuration::$prices = false;
check($module->buildCartSnapshot() === null, 'group price restriction blocks cart');
Configuration::$prices = true;
$order = new Order(1);
$order->products = [[
    'product_id' => 3, 'product_name' => 'Hat', 'unit_price_tax_excl' => 3.333333,
    'total_price_tax_excl' => 10, 'product_quantity' => 3, 'original_product_price' => 5,
    'reduction_percent' => 33.33333, 'reduction_amount_tax_excl' => 0,
]];
$payload = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq($payload['value'], 10, 'recorded line total survives unit rounding');
check_eq(count($payload['items']), 2, 'residual cent splits line');
foreach ($payload['items'] as $part) {
    check_eq($part['price'] + $part['discount'], 5, 'percentage discount reconciles to historical regular price');
}
$row = ['product_id' => 3, 'product_name' => 'Hat', 'unit_price_tax_excl' => 3.335,
    'total_price_tax_excl' => 3.335, 'product_quantity' => 1];
$order->products = [$row, $row];
$order->total_products = 6.67;
check_eq($module->purchaseSnapshot($order, 13, 'fixture')['value'], 6.67, 'basket rounding reconciles fractional lines');
$before = Configuration::$store;
Tools::$submitted['submitHardalanalytics'] = true;
Tools::$values = $before;
Tools::$values[Hardalanalytics::KEY_DOMAIN] = 'https://another.example.com';
Tools::$values[Hardalanalytics::KEY_IDENTIFY] = '0';
Configuration::$fail = Hardalanalytics::KEY_IDENTIFY;
check(strpos($module->getContent(), 'Settings could not be saved') !== false, 'partial save displays error');
check_eq(Configuration::$store, $before, 'partial save rolls back all writes');
Configuration::$fail = null;

$module = resetHardalState();
$module->hookActionAuthentication([]);
check_eq(Db::getInstance()->rows, [], 'unconfigured login creates no marker');
$module = configuredModule();
$module->context->customer->id = 7;
$module->context->customer->logged = true;
$module->hookActionAuthentication([]);
$module->hookActionWishlistAddProduct(['customerId' => 7, 'idProduct' => 3]);
$source = Configuration::get(Hardalanalytics::KEY_SOURCE);
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '33333333-3333-4333-8333-333333333333');
check_eq($module->claimDeliveries()['events'], [], 'source change isolates login and wishlist');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, $source);
foreach (Db::getInstance()->rows as &$row) {
    $row['expires'] = time() - 1;
}
unset($row);
check_eq($module->claimDeliveries()['events'], [], 'expired markers ignored');

$module = configuredModule();
fillHatProduct();
$module->context->cart->products = [[
    'id_product' => 3, 'id_product_attribute' => 0, 'id_customization' => 11, 'cart_quantity' => 4,
    'name' => 'Hat', 'price_with_reduction_without_tax' => 12, 'total' => 48,
]];
$_SERVER['HTTP_X_HARDAL_TOKEN'] = hardalRequest($module, 'Authevent', [
    'bootstrap' => '1', 'scope_id' => $module->trackingScope(),
])['token'];
$quantities = hardalRequest($module, 'Snapshot', ['scope' => 'quantities']);
check_eq($quantities['products'], [[
    'id_product' => 3, 'id_product_attribute' => 0, 'id_customization' => 11, 'quantity' => 4,
]], 'restore endpoint returns only line identifiers and quantities');
$cartBody = hardalRequest($module, 'Snapshot', ['scope' => 'cart']);
check_eq($cartBody['cartId'], 1, 'private cart snapshot includes checkout identity');
$params = ['id_product' => '3', 'id_customization' => '11', 'quantity' => '2'];
check_eq(hardalRequest($module, 'Snapshot', $params)['payload']['value'], 24, 'customized snapshot endpoint preserves surcharge');
$module->context->cart->products = [];
check(!hardalRequest($module, 'Snapshot', $params)['denied'], 'removed customization permits prior line fallback');
Product::$fixtures[3]['active'] = false;
check(hardalRequest($module, 'Snapshot', $params)['denied'], 'inactive product prevents customization fallback');
check_eq($module->trackingScope(), '1:11111111-1111-4111-8111-111111111111:22222222-2222-4222-8222-222222222222', 'scope uses configured shop and UUIDs');
Configuration::updateValue(Hardalanalytics::KEY_SOURCE, 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA');
check(strpos($module->trackingScope(), 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa') !== false, 'scope normalizes UUID case');

$db = Db::getInstance();
$db->legacyTable = true;
$db->migrationFails = true;
check(!$module->migrateRefunds() && $db->legacyTable, 'failed migration preserves old refund table');
$db->migrationFails = false;
check($module->migrateRefunds() && !$db->legacyTable && $module->migrateRefunds(), 'refund migration is repeatable');
