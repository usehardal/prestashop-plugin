<?php

require dirname(__DIR__) . '/bootstrap.php';

define('_PS_ADMIN_DIR_', '/admin-dev');

$module = configuredModule();
fillHatProduct();
Tools::$values['id_product'] = 3;
$module->context->controller->php_self = 'product';

$header = $module->hookDisplayHeader([]);
$order = new Order();
$order->reference = 'XKBKNABJK';
$order->products = [[
    'product_id' => 3,
    'product_reference' => 'SKU-3',
    'product_name' => 'Hat',
    'unit_price_tax_excl' => 10,
    'product_quantity' => 1,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]];
Tools::$values = ['id_cart' => $order->id_cart, 'key' => $order->secure_key];
$confirmation = $module->hookDisplayOrderConfirmation(['order' => $order]);

if (Db::getInstance()->rows || $header !== '' || $confirmation !== '' || trackerTagCount($header) !== 0) {
    fwrite(STDERR, "Back office constant still rendered storefront output.\n");
    exit(1);
}

echo "PASS back office constant suppresses the tracker and purchase\n";
exit(0);
