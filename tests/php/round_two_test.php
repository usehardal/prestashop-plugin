<?php

$module = configuredModule();
Configuration::updateValue('PS_OS_ERROR', 8);
Configuration::updateValue('PS_OS_CANCELED', 6);
$proof = hash('sha256', $module->trackingScope() . ':13:fixture');
foreach ([8, 6] as $state) {
    $order = new Order(1);
    $order->current_state = $state;
    check($module->purchaseSnapshot($order, 13, 'fixture') === null, "state $state blocks purchase");
    $order->id = 2;
    Order::$siblings = [$order];
    check($module->servePurchase(13, $proof) === null, "state $state blocks the entire split purchase");
    check_eq(Db::getInstance()->rows, [], 'rejected parcel consumes no purchase record');
}
Order::$siblings = [];
check_eq($module->servePurchase(13, $proof)['value'], 10, 'pending payment remains eligible');

fillHatProduct();
Product::$attributes['3:7'] = [['group' => 'Color', 'value' => 'Red']];
$order = new Order(1);
$order->products[0] += ['product_attribute_id' => 7, 'product_reference' => 'RED',
    'category_name' => 'Accessories', 'manufacturer_name' => 'Hardal'];
$order->products[0]['product_name'] = 'Hat (Color: Red)';
$item = $module->purchaseSnapshot($order, 13, 'fixture')['items'][0];
check_eq($item['item_name'], 'Hat', 'purchase uses catalog name even with complete order metadata');
check_eq($item['item_variant'], 'Color: Red', 'purchase keeps the combination in item_variant');
unset(Product::$fixtures[3]);
check_eq($module->purchaseSnapshot($order, 13, 'fixture')['items'][0]['item_name'], 'Hat (Color: Red)',
    'missing catalog name falls back to order detail');

$cart = $module->context->cart;
$order->products = [];
foreach ([[3, 7, 5], [4, 8, 10], [4, 9, 5]] as $line) {
    list($id, $attribute, $price) = $line;
    $cart->products[] = ['id_product' => $id, 'id_product_attribute' => $attribute, 'name' => 'Hat',
        'cart_quantity' => 1, 'price_with_reduction_without_tax' => $price, 'reduction_applies' => $attribute === 9];
    $order->products[] = ['product_id' => $id, 'product_attribute_id' => $attribute, 'product_name' => 'Hat',
        'product_quantity' => 1, 'unit_price_tax_excl' => $price, 'reduction_percent' => $attribute === 9 ? 50 : 0];
}
$cart->shipping = $order->total_shipping_tax_excl = 3;
$order->total_products = 20;
$gift = ['gift_product' => 3, 'gift_product_attribute' => 7];
$target = ['reduction_product' => 4, 'reduction_percent' => 20, 'reduction_exclude_special' => 1];
foreach ([
    ['free shipping and gift', $gift, 8, 0, [0, 10, 5]],
    ['excluded special combination', $target, 2, 0, [5, 8, 5]],
    ['free shipping and targeted reduction before general discount', $target, 5, 1.8, [4.5, 7.2, 4.5]],
    ['gift and targeted reduction', $gift + $target, 7, 0, [0, 8, 5]],
    ['gift and general percentage', $gift + ['reduction_percent' => 10], 6.5, 0, [0, 9, 4.5]],
    ['gift and general amount excluding specials', $gift + ['reduction_amount' => 2, 'reduction_exclude_special' => 1], 7, 0, [0, 8, 5]],
    ['gift and general percentage excluding specials', $gift + ['reduction_percent' => 20, 'reduction_exclude_special' => 1], 7, 0, [0, 8, 5]],
] as $case) {
    list($label, $rule, $amount, $extra, $expected) = $case;
    $free = strpos($label, 'free shipping') === 0;
    $cart->discount = $amount + $extra - ($free ? 3 : 0);
    $cart->rules = [$rule + ['value_tax_exc' => $amount, 'free_shipping' => $free]];
    CartRule::$fixtures = [21 => $rule];
    $order->total_discounts_tax_excl = $amount + $extra;
    $order->rules = [['id_cart_rule' => 21, 'value_tax_excl' => $amount, 'free_shipping' => $free]];
    if ($extra) {
        $cart->rules[] = ['value_tax_exc' => $extra];
        $order->rules[] = ['value_tax_excl' => $extra];
    }
    check_eq(array_column($module->buildCartSnapshot()['items'], 'price'), $expected, "cart $label");
    check_eq(array_column($module->purchaseSnapshot($order, 13, 'fixture')['items'], 'price'), $expected, "purchase $label");
}
CartRule::$fixtures = [];

$cart->products[] = ['is_gift' => true] + $cart->products[0];
$cart->discount = 2;
$cart->rules = [$gift + $target + ['value_tax_exc' => 7]];
check_eq(array_column($module->buildCartSnapshot()['items'], 'price'), [5, 8, 5, 0],
    'a separately listed gift does not discount the paid unit of the same combination');
