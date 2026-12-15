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
$module->context->cart->products = [
    ['id_product' => 3, 'id_customization' => 5, 'price_with_reduction_without_tax' => 12, 'cart_quantity' => 1, 'name' => 'Hat'],
    ['id_product' => 3, 'id_customization' => 6, 'price_with_reduction_without_tax' => 15, 'cart_quantity' => 3, 'name' => 'Hat'],
];
check_eq($module->buildAddToCartPayload(3, 0, 2, 3, 6)['value'], 30, 'customization uses exact cart price');
check($module->buildAddToCartPayload(3, 0, 1, 1, 7) === null, 'unknown customization rejected');
Configuration::$prices = false;
check($module->buildCartSnapshot() === null, 'group price restriction blocks cart');
Configuration::$prices = true;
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
$cart->shipping = 3;
$cart->wrapping = 4;
$cart->rules = [['id_cart_rule' => 21]];
CartRule::$fixtures = [21 => ['code' => 'SAVE']];
$cart->discount = 5;
$gift = $module->buildCartSnapshot();
check_eq($gift['coupon'], 'SAVE', 'lookup cart rule code');
CartRule::$fixtures = [];
check_eq($cart->totalCalls, [[false, Cart::ONLY_PRODUCTS], [false, Cart::BOTH_WITHOUT_SHIPPING]], 'exact tax-excluded scopes');
check_eq(array_column($gift['items'], 'price'), [5, 10], 'cart rules do not change unit prices');
check_eq($cart->ruleCalls, [[CartRule::FILTER_ACTION_ALL, false]], 'cart rules never auto-add');
check_eq($gift['value'], 15, 'gift wrapping is absent from merchandise totals');
Product::$fixtures[3]['active'] = false;
check(!$module->buildCartSnapshot(), 'inactive cart products are never priced');
