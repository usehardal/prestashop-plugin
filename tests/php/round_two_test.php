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
$order = new Order(1);
$order->products[0] += ['product_attribute_id' => 7, 'product_reference' => 'RED',
    'category_name' => 'Accessories', 'manufacturer_name' => 'Hardal'];
$order->products[0]['product_name'] = 'Hat (Color: Red)';
$item = $module->purchaseSnapshot($order, 13, 'fixture')['items'][0];
check_eq($item['item_name'], 'Hat', 'purchase uses catalog name even with complete order metadata');
unset(Product::$fixtures[3]);
check_eq($module->purchaseSnapshot($order, 13, 'fixture')['items'][0]['item_name'], 'Hat (Color: Red)',
    'missing catalog name falls back to order detail');
