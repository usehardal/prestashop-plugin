<?php

echo "\n# module lifecycle and storefront guard\n";

$module = resetHardalState();
check($module->install() === true, 'install succeeds');
check_eq($module->hooks, [
    'displayHeader', 'displayBeforeBodyClosingTag', 'registerGDPRConsent', 'actionAuthentication',
    'actionCustomerAccountAdd', 'actionOutputHTMLBefore', 'actionAjaxDieCartControllerdisplayAjaxUpdateBefore',
    'actionAjaxDieOrderControllerdisplayAjaxselectDeliveryOptionBefore',
    'actionAjaxDieProductControllerdisplayAjaxRefreshBefore', 'actionAjaxDieCategoryControllerdoProductSearchBefore',
    'actionAjaxDieSearchControllerdoProductSearchBefore', 'actionAjaxDieManufacturerControllerdoProductSearchBefore',
    'actionAjaxDieSupplierControllerdoProductSearchBefore', 'actionAjaxDieNewProductsControllerdoProductSearchBefore',
    'actionAjaxDieBestSalesControllerdoProductSearchBefore', 'actionAjaxDiePricesDropControllerdoProductSearchBefore',
], 'install registers the storefront, GDPR and native update hooks');
check(Configuration::get(Hardalanalytics::KEY_AUTO) == 1, 'auto-track defaults to on');
check(Configuration::get(Hardalanalytics::KEY_SPA) == 1, 'spa defaults to on');
check(Configuration::get(Hardalanalytics::KEY_IDENTIFY) === 0, 'identify defaults to off');
check($module->hookDisplayHeader([]) === '', 'nothing is output before settings are saved');

Tools::$submitted['submitHardalanalytics'] = true;
$empty = $module->getContent();
check_eq(substr_count($empty, 'module_error'), 3, 'each missing field gets a separate alert');
check(!empty(HelperForm::$last['forms'][0]['form']['description']), 'setup guidance appears before configuration');
check(strpos($empty, 'HTTPS tracking origin is required.') !== false, 'missing tracking domain is explained');
check(strpos($empty, 'Tenant ID is required.') !== false, 'missing tenant id is explained');
check(strpos($empty, 'Source ID is required.') !== false, 'missing source id is explained');
check(strpos($empty, 'tracker.js') === false, 'the configuration page does not print the tracker');
check(Configuration::get(Hardalanalytics::KEY_AUTO) == 1, 'a rejected save keeps the auto-track default');

Tools::$values = [
    Hardalanalytics::KEY_DOMAIN => 'https://Analytics.Example.com/',
    Hardalanalytics::KEY_TENANT => '11111111-1111-4111-8111-111111111111',
    Hardalanalytics::KEY_SOURCE => '22222222-2222-4222-8222-222222222222',
    Hardalanalytics::KEY_AUTO => '0',
    Hardalanalytics::KEY_SPA => '1',
    Hardalanalytics::KEY_IDENTIFY => '1',
];
$saved = $module->getContent();
check(empty(HelperForm::$last['forms'][0]['form']['description']), 'valid settings hide the setup hint');
check_eq(HelperForm::$last['forms'][0]['form']['input'][0]['label'], 'HTTPS tracking origin', 'origin matches Setup');
check(strpos(HelperForm::$last['forms'][0]['form']['input'][0]['desc'], 'duplicate events') !== false, 'setup warns about duplicate tracking');
check(strpos($saved, 'id_module=' . (int) $module->id) !== false, 'consent example includes the installed module ID');
check(strpos($saved, 'Settings saved.') !== false, 'valid settings save');
check(Configuration::get('HARDALANALYTICS_IDENTIFY_OPT_IN') === 1, 'form saves the identify opt-in');
check(Configuration::get(Hardalanalytics::KEY_DOMAIN) === 'https://analytics.example.com', 'the saved domain has no trailing slash');

$previous = Configuration::get(Hardalanalytics::KEY_DOMAIN);
Tools::$values[Hardalanalytics::KEY_DOMAIN] = 'https://analytics.example.com/collect';
Tools::$values[Hardalanalytics::KEY_TENANT] = 'new tenant';
Tools::$values[Hardalanalytics::KEY_SOURCE] = 'new source';
Tools::$values[Hardalanalytics::KEY_IDENTIFY] = '0';
$rejected = $module->getContent();
foreach (Tools::$values as $field => $value) {
    check_eq((string) HelperForm::$last['values'][$field], $value, 'invalid form redisplays ' . $field);
}
check_eq(Configuration::get(Hardalanalytics::KEY_IDENTIFY), 1, 'invalid form leaves identification unchanged');
check(strpos($rejected, 'HTTPS tracking origin must be an HTTPS URL') !== false, 'a path is rejected with the reason');
check(Configuration::get(Hardalanalytics::KEY_DOMAIN) === $previous, 'an invalid save does not replace the stored domain');

Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com');
Configuration::updateValue(Hardalanalytics::KEY_AUTO, 0);
Configuration::updateValue(Hardalanalytics::KEY_SPA, 0);
$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_AUTO, 0);
Configuration::updateValue(Hardalanalytics::KEY_SPA, 0);
$html = $module->hookDisplayHeader([]);
check(trackerSettingsCount($html) === 1, 'a configured storefront gets one set of tracker settings');
check(strpos($html, 'data-auto-track="false"') !== false && strpos($html, 'data-spa="false"') !== false, 'saved switches are written on the tag');
check(strpos($html, 'data-consent') === false, 'the module does not set data-consent itself');
check($module->hookDisplayHeader([]) === '', 'the tracker is not printed twice in one request');

$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
$customer = new Customer();
$customer->id = 7;
$customer->logged = true;
$customer->email = 'alex@example.com';
$customer->firstname = 'Alex';
$customer->lastname = 'Rivera';
$module->context->customer = $customer;
$module->context->cart->id_address_delivery = 4;
Address::$fixtures[4] = [
    'id' => 4,
    'id_customer' => 7,
    'phone' => '',
    'phone_mobile' => '+33102030405',
    'city' => 'Paris',
    'postcode' => '75002',
    'id_state' => 11,
    'id_country' => 8,
];
State::$fixtures[11] = 'Île-de-France';
Country::$fixtures[8] = 'France';
$withCustomer = $module->hookDisplayHeader([]);
check(strpos($withCustomer, 'alex@example.com') === false, 'logged-in PII is not written into the page');
check(strpos($withCustomer, 'Rivera') === false, 'the customer name is not written into the page');
$identity = $module->buildIdentity();
check($identity['userId'] === '7', 'identify uses the stable customer id');
check($identity['traits']['email'] === 'alex@example.com', 'identify includes email');
check($identity['traits']['firstName'] === 'Alex', 'identify includes firstName');
check($identity['traits']['phone'] === '+33102030405', 'phone falls back to the mobile number');
check($identity['traits']['city'] === 'Paris', 'identify includes city');
check($identity['traits']['state'] === 'Île-de-France', 'identify includes state');
check($identity['traits']['zip'] === '75002', 'identify includes zip');
check($identity['traits']['country'] === 'FR', 'identify includes country ISO code');
Address::$fixtures[4]['phone_mobile'] = '';
$identity = $module->buildIdentity();
check(!array_key_exists('phone', $identity['traits']), 'both phone fields empty omits phone');

$customer->logged = false;
check($module->buildIdentity() === null, 'a guest produces no identity payload');
$customer->logged = true;
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 0);
check($module->buildIdentity() === null, 'identify stays off when the switch is off');
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);

$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
fillHatProduct();
Tools::$values['id_product'] = 3;
$module->context->controller->php_self = 'product';
Product::$prices['3:0:0'] = 73.61;
$productHtml = $module->hookDisplayHeader([]);
$productConfig = configFromHtml($productHtml);
check($productConfig['page'] === 'product' && $productConfig['product']['id'] === 3, 'product data is rendered');
check(strpos($productHtml, '73.61') !== false && strpos($productHtml, 'SKU-3') !== false, 'server renders price and SKU');

function storefrontSnapshot($config, $event)
{
    $response = $event === 'view_item' ? $config['product'] : $config['cart'];
    check(!empty($response['payload']), $event . ' rendered payload');
    $GLOBALS['storefrontCases'][] = compact('config', 'response', 'event');

    return $response['payload'];
}

$productPayload = storefrontSnapshot($productConfig, 'view_item');
check_eq($productPayload['value'], 73.61, 'view_item value is the tax-excluded price');
check_eq($productPayload['items'][0]['item_id'], 'SKU-3', 'view_item item_id is the reference');
check_eq($productPayload['items'][0]['quantity'], 1, 'view_item quantity is 1');
check($productConfig['identity'] === null, 'non-account pages omit identity');
check(strpos($productHtml, 'page_view') === false, 'the module does not send its own page_view');

foreach ([0 => 'SKU-M', 8 => 'SKU-L'] as $requested => $sku) {
    $module = configuredModule();
    fillHatProduct();
    Product::$defaults[3] = 7;
    Combination::$fixtures[7] = ['reference' => 'SKU-M'];
    Combination::$fixtures[8] = ['reference' => 'SKU-L'];
    Tools::$values['id_product'] = 3;
    if ($requested) {
        Tools::$values['id_product_attribute'] = $requested;
    }
    $module->context->controller->php_self = 'product';
    $config = configFromHtml($module->hookDisplayHeader([]));
    $item = storefrontSnapshot($config, 'view_item')['items'][0];
    check_eq($item['item_id'], $sku, 'view_item uses the requested or default combination');
    $added = $module->buildAddToCartPayload(3, $requested ?: 7, 1);
    check_eq($item['item_id'], $added['items'][0]['item_id'], 'view and cart SKUs agree');
}

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'cart';
$module->context->cart->products = [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_with_reduction_without_tax' => 10,
    'price_wt' => 12,
    'price_amount' => 12,
    'cart_quantity' => 2,
    'category' => 'accessories',
    'manufacturer_name' => 'Hardal',
]];
$cartConfig = configFromHtml($module->hookDisplayHeader([]));
check($cartConfig['page'] === 'cart' && !isset($cartConfig['events']), 'cart HTML renders view_cart');
$snapshot = storefrontSnapshot($cartConfig, 'view_cart');
check_eq($snapshot['items'][0]['item_category'], 'Accessories', 'localized category replaces cart slug');
check_eq($snapshot['value'], 20.0, 'view_cart excludes tax');

$module = configuredModule();
$module->context->controller->php_self = 'order';
$module->context->cart->products = [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_with_reduction_without_tax' => 10,
    'price_wt' => 12,
    'cart_quantity' => 1,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]];
$module->context->cart->rules = [['code' => 'WELCOME10']];
$checkout = configFromHtml($module->hookDisplayHeader([]));
check($checkout['page'] === 'order' && !isset($checkout['events']), 'checkout renders begin_checkout');
$snapshot = storefrontSnapshot($checkout, 'begin_checkout');
check_eq($snapshot['coupon'], 'WELCOME10', 'begin_checkout includes the cart rule code');
check_eq($snapshot['value'], 10.0, 'begin_checkout value excludes shipping and tax');

$savedPost = $_POST;
$_POST = [];
$module = configuredModule();
$module->context->controller->php_self = 'contact';
check_eq(configFromHtml($module->hookDisplayHeader([]))['contactSent'], false, 'plain contact page has no lead');

$_POST = ['submitMessage' => '', 'from' => 'private@example.test', 'message' => 'private inquiry'];
foreach ([
    [[], [], false],
    [['Invalid'], [], false],
    [['Failed'], ['Other success'], false],
    [[], ['Sent'], true],
] as list($errors, $success, $sent)) {
    $module = configuredModule();
    $controller = $module->context->controller = (object) ['php_self' => 'contact'];
    check(configFromHtml($module->hookDisplayHeader([])) === null, 'contact POST waits for the widget');
    $controller->errors = $errors;
    $controller->success = $success;
    $footer = $module->hookDisplayBeforeBodyClosingTag([]);
    check_eq(configFromHtml($footer)['contactSent'], $sent, 'only confirmed contact submissions produce a lead');
    check(strpos($footer, 'private') === false, 'contact details stay out of the config');
}
$_POST = $savedPost;

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'search';
$module->context->smarty = new HardalTestSmarty();
Tools::$values['s'] = 'hat';
$header = $module->hookDisplayHeader([]);
check(trackerSettingsCount($header) === 1 && strpos($header, 'hardal-events.js') !== false, 'listing scripts stay in the header');
foreach (['cart', 'consent', 'catalog', 'events'] as $script) {
    check(strpos($header, 'hardal-' . $script . '.js?v=1.0.0-3"') !== false, $script . ' uses the shared asset revision');
}
check(configFromHtml($header) === null, 'listing config waits for product search');
$module->context->smarty->vars['listing'] = [
    'label' => 'Search',
    'products' => [
        ['id_product' => 3, 'id_product_attribute' => 0],
    ],
];
$footer = $module->hookDisplayBeforeBodyClosingTag([]);
check(trackerSettingsCount($footer) === 0, 'footer does not repeat the tracker');
check($module->hookDisplayBeforeBodyClosingTag([]) === '', 'listing config is printed once');
$search = configFromHtml($footer);
check($search['page'] === 'search' && !isset($search['events']), 'search term comes from browser URL only');
check_eq($search['list']['payload']['item_list_id'], 'search', 'search list id');
check_eq($search['list']['keys'], ['3:0'], 'search supplies product keys');
$listEvent = $search['list']['payload'];
check_eq($listEvent['items'][0]['index'], 0, 'listing items are indexed');

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'category';
$module->context->smarty = new HardalTestSmarty();
Tools::$values['id_category'] = 8;
$module->hookDisplayHeader([]);
$module->context->smarty->vars['listing'] = ['products' => [['id_product' => 3]]];
$module->context->employee = (object) ['id' => 4];
check($module->hookDisplayBeforeBodyClosingTag([]) === '', 'the late hook checks the output guard');
$module->context->employee = null;
$category = configFromHtml($module->hookDisplayBeforeBodyClosingTag([]));
check_eq($category['list']['keys'], ['3:0'], 'category requests one list after search');
check_eq($category['list']['payload']['item_list_id'], 'category-8', 'category map uses the category id');

// ArrayObject implements ArrayAccess, IteratorAggregate and Countable.
final class HardalTestProductListingLazyArray extends ArrayObject
{
}

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'search';
$module->context->smarty = new HardalTestSmarty();
unset(Tools::$values['s']);
$module->hookDisplayHeader([]);
Product::$fixtures[4] = array_merge(Product::$fixtures[3], ['reference' => 'SKU-4']);
$module->context->smarty->vars['listing'] = new ArrayObject([
    'search_query' => 'caps',
    'products' => new ArrayIterator([
        new HardalTestProductListingLazyArray(['id_product' => 4, 'id_product_attribute' => 7]),
        new HardalTestProductListingLazyArray(['id_product' => 3]),
    ]),
]);
$lazyConfig = configFromHtml($module->hookDisplayBeforeBodyClosingTag([]));
check_eq($lazyConfig['list']['keys'], ['4:7', '3:0'], 'lazy products supply ordered combination ids');
$lazyItems = $lazyConfig['list']['payload']['items'];
check_eq(array_column($lazyItems, 'item_id'), ['SKU-4', 'SKU-3'], 'lazy products populate view_item_list');
check_eq(array_column($lazyItems, 'index'), [0, 1], 'lazy products keep their displayed positions');
check(strpos(json_encode($lazyConfig), 'caps') === false, 'lazy query stays out of config');
$filtered = $module->buildListedProducts('search', 'Search Results', '0-0,4-7,3-0', $productKeys);
check_eq(array_column($filtered['items'], 'index'), [1, 2], 'filtered list retains displayed positions');
check_eq($productKeys, ['4:7', '3:0'], 'snapshot keys omit skipped products and preserve combinations');


$module = configuredModule();
fillHatProduct();
$order = new Order();
$order->id_currency = 2;
$order->reference = 'XKBKNABJK';
$order->total_shipping_tax_excl = 5.99;
$order->total_paid_tax_excl = 20;
$order->total_paid_tax_incl = 26.2;
$order->rules = [['code' => 'SUMMER20']];
$order->products = [[
    'product_id' => 3,
    'product_reference' => 'SKU-3',
    'product_name' => 'Hat',
    'unit_price_tax_excl' => 10,
    'unit_price_tax_incl' => 12,
    'product_quantity' => 2,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]];
check($module->purchaseSnapshot($order, 13, 'wrong') === null, 'wrong confirmation key is denied');
check($module->purchaseSnapshot($order, 12, 'fixture') === null, 'wrong cart is denied');
$order->id_shop = 2;
check($module->purchaseSnapshot($order, 13, 'fixture') === null, 'foreign shop order is denied');
$order->id_shop = 1;
$order->id_carrier = 5;
$order->payment = 'Card';
$first = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq($first['shipping_tier'], 'Express', 'purchase uses the order carrier');
check_eq($first['payment_type'], 'Card', 'purchase uses the order payment label');
check_eq($first['currency'], 'USD', 'purchase uses the USD order despite the EUR storefront');
check_eq($first['transaction_id'], 'XKBKNABJK', 'purchase uses the order reference');
check_eq($first['tax'], 6.2, 'purchase tax is separate');
check_eq($first['shipping'], 5.99, 'purchase shipping is separate');
check_eq($first['coupon'], 'SUMMER20', 'purchase includes the coupon');
foreach (['ps_wirepayment', 'ps_cashondelivery', 'ps_checkpayment'] as $method) {
    $paid = clone $order;
    $paid->module = $method;
    check_eq($module->purchaseSnapshot($paid, 13, 'fixture')['payment_type'], 'Card', 'store payment label for ' . $method);
}
$paid->module = $paid->payment = 'ps_wirepayment';
check_eq($module->purchaseSnapshot($paid, 13, 'fixture')['payment_type'], 'Bank transfer', 'raw payment name resolves to display name');
$parcel = clone $order;
$parcel->id = 2;
$foreignParcel = clone $parcel;
$foreignParcel->id = 3;
$foreignParcel->id_customer = 10;
Order::$siblings = [$order, $parcel, $foreignParcel];
$split = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq($split['value'], 40, 'split purchase includes only matching parcels');
check_eq($split['shipping'], 11.98, 'split purchase sums delivery');
check_eq($split['coupon'], 'SUMMER20', 'split purchase deduplicates coupons');
Order::$siblings = [];
$order->total_discounts_tax_excl = 1.01;
$discounted = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq($discounted['value'], 18.99, 'cart discount reduces order value');
check_eq(array_column($discounted['items'], 'price'), [10], 'cart rules leave unit prices unchanged');
check_eq($discounted['items'][0]['quantity'], 2, 'discount does not split a line');

$module = configuredModule();
$order->reference = 'OTHER';
$order->id_currency = 99;
check($module->purchaseSnapshot($order, 13, 'fixture') === null, 'unknown currency cannot mislabel an order');


$module = configuredModule();
$module->context->controller = new AdminModulesController();
check($module->hookDisplayHeader([]) === '', 'the back office controller gets no tracker');
$module = configuredModule();
$module->context->employee = (object) ['id' => 4];
check($module->hookDisplayHeader([]) === '', 'an employee preview gets no tracker');

$module->context->employee = null;
check(trackerSettingsCount($module->hookDisplayHeader([])) === 1, 'valid stored domain renders in the storefront');
Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com/tracker.js');
$module = new Hardalanalytics();
check($module->hookDisplayHeader([]) === '', 'a stored path URL still fails the output guard');

$module = configuredModule();
fillHatProduct();
$line = $module->buildAddToCartPayload(3, 0, 3);
check_eq($line['value'], 30.0, 'the snapshot prices the added quantity without tax');
check_eq($line['items'][0]['quantity'], 3, 'the snapshot quantity is the quantity added');

$module = resetHardalState();
Db::getInstance()->sql = [];
$module->install();
Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com');
Configuration::updateValue('HARDALANALYTICS_IDENTIFY', 1);
check($module->uninstall() === true, 'uninstall succeeds');
check(Configuration::get('HARDALANALYTICS_IDENTIFY') === false, 'uninstall removes legacy identify');
foreach (Hardalanalytics::configurationKeys() as $key) {
    check(!array_key_exists($key, Configuration::$store), 'uninstall removes ' . $key);
}
check(Module::$uninstalls > 0, 'uninstall calls the parent uninstall');
$root = dirname(__DIR__, 2) . '/hardalanalytics/';
check($module->version === '1.0.0' && strpos(file_get_contents($root . 'config.xml'), '<version><![CDATA[1.0.0]]>') !== false, 'version 1.0.0');
check(!glob($root . 'upgrade/*.php'), 'fresh install only');
check_eq(array_slice(Shop::$contexts, -4), [[4, null], [1, 1], [4, null], [1, 1]], 'install and uninstall restore shop context');
$sql = Db::getInstance()->sql;
check_eq(substr_count(implode("\n", $sql), 'CREATE TABLE'), 1, 'only purchase deduplication needs a module table');
check(strpos(implode("\n", $sql), 'CREATE TABLE IF NOT EXISTS `ps_hardal_purchase`') !== false, 'purchase table created');
check_eq(array_slice($sql, -2), ['DROP TABLE IF EXISTS `ps_hardal_purchase`', 'DROP TABLE IF EXISTS `ps_hardal_account`'], 'both tables removed');

$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 0);
$config = configFromHtml($module->hookDisplayHeader([]));
check($config['identity'] === null && !isset($config['identityUrl']), 'disabled identity survives ready normalization');
$module = configuredModule();
$module->context->customer->id = 7;
$module->context->customer->logged = true;
Configuration::updateValue('HARDALANALYTICS_IDENTIFY', 1);
unset(Configuration::$store['HARDALANALYTICS_IDENTIFY_OPT_IN']);
$config = configFromHtml($module->hookDisplayHeader([]));
check($config['identity'] === null && !isset($config['identityUrl']), 'unset identify disables the storefront');
check($module->buildIdentity() === null, 'unset identify disables customer lookup');
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);
$module->context->cart->id_address_delivery = 4;
Address::$fixtures[4] = ['id_customer' => 9, 'city' => 'Private'];
check(!isset($module->buildIdentity()['traits']['city']), 'foreign address is excluded');
fillHatProduct();
Combination::$fixtures[7] = ['id_product' => 5, 'reference' => 'FOREIGN'];
check($module->buildAddToCartPayload(3, 7, 1) === null, 'foreign combination is excluded');
Product::$fixtures[3]['active'] = false;
check($module->buildAddToCartPayload(3, 0, 1) === null, 'disabled product is excluded');
$module = configuredModule();
fillHatProduct();
$module->context->currency = (object) ['iso_code' => 'KWD', 'precision' => 3];
Product::$prices['3:0:0'] = 1.234;
check_eq($module->buildAddToCartPayload(3, 0, 2)['value'], 2.468, 'currency precision is respected');
$module->context->controller->php_self = 'category';
$module->context->smarty = new HardalTestSmarty();
$module->context->smarty->vars['listing'] = ['label' => '</script><script>'];
$module->hookDisplayHeader([]);
check(strpos($module->hookDisplayBeforeBodyClosingTag([]), '</script><script>') === false, 'listing labels cannot break JSON scripts');
$module = configuredModule();
$cart = $module->context->cart;
$cart->products = [['id_product' => 3, 'name' => 'Hat', 'cart_quantity' => 2, 'price_with_reduction_without_tax' => 10]];
$cart->id_customer = 9;
check($module->buildCartSnapshot() === null, 'foreign customer cart is denied');
$cart->id_customer = 0;
$cart->id_currency = 2;
$cart->discount = 2;
$cart->wrapping = 5;
$snapshot = $module->buildCartSnapshot();
check_eq($snapshot['currency'], 'USD', 'cart currency takes precedence');
check_eq($snapshot['value'], 18.0, 'cart rules reduce products without subtracting wrapping');
$module = configuredModule();
$order->id_currency = 2;
$order->rules = [['code' => 'SHIP', 'free_shipping' => 1]];
$order->total_discounts_tax_excl = 5.99;
$shipping = $module->purchaseSnapshot($order, 13, 'fixture');
check_eq($shipping['shipping'], 0, 'free shipping removes delivery cost');
check_eq($shipping['value'], 20, 'free shipping does not reduce products');
check_eq(Configuration::$readShop, 1, 'storefront reads current shop');
$module->context->shop->id = 2;
$module->hookDisplayHeader([]);
check_eq(Configuration::$readShop, 2, 'configuration follows shop context');

$module = configuredModule();
$module->context->controller->php_self = 'order-confirmation';
$_SERVER['QUERY_STRING'] = 'id_cart=13&key=fixture';
Tools::$values = ['id_cart' => 13, 'key' => 'fixture', 'id_order' => 42];
$html = $module->hookDisplayHeader([]);
check(strpos($html, 'history.replaceState') !== false, 'confirmation cleans its address first');
// The cleanup script names the parameters it removes; check the rest carries none of them.
$html = preg_replace('~<script>\(function\(\)\{try\{var u=new URL.*?</script>~', '', $html);
check(strpos($html, 'fixture') === false && strpos($html, 'id_cart') === false
    && strpos($html, 'id_order') === false && configFromHtml($html)['purchase']['transaction_id'] === 'REF',
    'confirmation includes purchase without credentials');
unset($_SERVER['QUERY_STRING']);
Shop::$scope = Shop::CONTEXT_ALL;
check(strpos($module->getContent(), 'Select one shop') !== false, 'configuration requires individual shop context');
Shop::$scope = Shop::CONTEXT_SHOP;

foreach (['hook', 'table', 'configuration'] as $failure) {
    $module = resetHardalState();
    $module->failHook = $failure === 'hook' ? 'displayHeader' : null;
    $db = Db::getInstance();
    $db->failCreate = $failure === 'table';
    Configuration::$fail = $failure === 'configuration' ? Hardalanalytics::KEY_IDENTIFY : null;
    $uninstalls = Module::$uninstalls;
    $db->sql = [];
    check($module->install() === false, $failure . ' failure aborts installation');
    check_eq(Module::$uninstalls, $uninstalls + 1, 'rollback calls parent uninstall');
    check_eq($module->hooks, [], 'rollback removes registered hooks');
    check_eq(Configuration::$store, [], 'rollback removes partial configuration');
    check_eq(array_slice($db->sql, -2), ['DROP TABLE IF EXISTS `ps_hardal_purchase`', 'DROP TABLE IF EXISTS `ps_hardal_account`'],
        'rollback drops all module tables');
    $db->failCreate = false;
    Configuration::$fail = null;
}
