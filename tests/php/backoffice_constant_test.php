<?php

require dirname(__DIR__) . '/bootstrap.php';

define('_PS_ADMIN_DIR_', '/admin-dev');

$module = configuredModule();
fillHatProduct();
Tools::$values['id_product'] = 3;
$module->context->controller->php_self = 'product';

$header = $module->hookDisplayHeader([]);

if (Db::getInstance()->rows || $header !== '' || $module->purchaseSnapshot(new Order(1), 13, 'fixture') !== null) {
    fwrite(STDERR, "Back office constant still rendered storefront output.\n");
    exit(1);
}

echo "PASS back office constant suppresses the tracker and purchase\n";
exit(0);
