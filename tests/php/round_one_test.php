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

$cart = $module->context->cart;
$cart->products = [
    ['id_product' => 3, 'cart_quantity' => 2, 'name' => 'Hat', 'price_with_reduction_without_tax' => 5],
    ['id_product' => 4, 'cart_quantity' => 1, 'name' => 'Scarf', 'price_with_reduction_without_tax' => 10],
];
$cart->wrapping = 4;
$cart->discount = 5;
$cart->rules = [['gift_product' => 3, 'gift_product_attribute' => 0, 'value_tax_exc' => 5]];
$gift = $module->buildCartSnapshot();
check_eq($cart->ruleCalls, [[CartRule::FILTER_ACTION_ALL, false]], 'cart rules never auto-add');
check_eq(array_column($gift['items'], 'price'), [0, 5, 10], 'gift only discounts a single unit');
check_eq($gift['value'], 15, 'gift wrapping is absent from merchandise totals');
$cart->rules = [['reduction_product' => 4, 'value_tax_exc' => 5]];
check_eq(array_column($module->buildCartSnapshot()['items'], 'price'), [5, 5], 'targeted voucher');
$cart->rules = [];
$module->context->currency->precision = 3;
$cart->discount = 0.003;
$cart->products[] = ['id_product' => 5, 'cart_quantity' => 1, 'name' => 'Gift',
    'price_with_reduction_without_tax' => 8, 'is_gift' => true];
$basket = $module->buildCartSnapshot();
check_eq($basket['value'], 19.997, 'three decimal allocation excludes an already split gift');
check_eq(array_sum(array_map(function ($item) {
    return $item['price'] * $item['quantity'];
}, $basket['items'])), 19.997, 'discounted lines reconcile');
Product::$fixtures[3]['active'] = false;
check(!$module->buildCartSnapshot(), 'inactive cart products are never priced');

$module = configuredModule();
$order = new Order(1);
$order->products[] = ['product_id' => 4, 'product_attribute_id' => 7, 'product_name' => 'Scarf',
    'unit_price_tax_excl' => 8, 'product_quantity' => 2];
$order->total_products = 26;
$order->total_discounts_tax_excl = 11;
CartRule::$fixtures = [
    21 => ['code' => 'SAVE', 'reduction_product' => 3],
    22 => ['gift_product' => 4, 'gift_product_attribute' => 7],
];
$order->rules = [
    ['id_cart_rule' => 21, 'value_tax_excl' => 3],
    ['id_cart_rule' => 22, 'value_tax_excl' => 8],
];
$purchase = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq(array_column($purchase['items'], 'price'), [7, 0, 8], 'recorded reduction and gift target their order lines');
check_eq($purchase['value'], 15, 'purchase preserves recorded discount total');
check_eq($purchase['coupon'], 'SAVE', 'purchase retains voucher code');
CartRule::$fixtures = [];
