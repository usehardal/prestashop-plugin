<?php

echo "\n# module lifecycle and storefront guard\n";

$module = resetHardalState();
check($module->install() === true, 'install succeeds');
check_eq($module->hooks, ['displayHeader', 'displayOrderConfirmation', 'actionAuthentication', 'actionCustomerAccountAdd'], 'install registers the storefront and account hooks');
check(Configuration::get(Hardalanalytics::KEY_AUTO) == 1, 'auto-track defaults to on');
check(Configuration::get(Hardalanalytics::KEY_SPA) == 1, 'spa defaults to on');
check(Configuration::get(Hardalanalytics::KEY_IDENTIFY) == 1, 'identify defaults to on');
check($module->hookDisplayHeader([]) === '', 'nothing is output before settings are saved');

Tools::$submitted['submitHardalanalytics'] = true;
$empty = $module->getContent();
check(strpos($empty, 'Tracking domain is required.') !== false, 'missing tracking domain is explained');
check(strpos($empty, 'Tenant ID is required.') !== false, 'missing tenant id is explained');
check(strpos($empty, 'Source ID is required.') !== false, 'missing source id is explained');
check(strpos($empty, 'tracker.js') === false, 'the configuration page does not print the tracker');
check(Configuration::get(Hardalanalytics::KEY_AUTO) == 1, 'a rejected save keeps the auto-track default');

Tools::$values = [
    Hardalanalytics::KEY_DOMAIN => 'https://Analytics.Example.com/',
    Hardalanalytics::KEY_TENANT => 'tenant_1',
    Hardalanalytics::KEY_SOURCE => 'source_1',
    Hardalanalytics::KEY_AUTO => '0',
    Hardalanalytics::KEY_SPA => '1',
    Hardalanalytics::KEY_IDENTIFY => '1',
];
$saved = $module->getContent();
check(strpos($saved, 'Settings saved.') !== false, 'valid settings save');
check(Configuration::get(Hardalanalytics::KEY_DOMAIN) === 'https://analytics.example.com', 'the saved domain has no trailing slash');

$previous = Configuration::get(Hardalanalytics::KEY_DOMAIN);
Tools::$values[Hardalanalytics::KEY_DOMAIN] = 'https://analytics.example.com/collect';
$rejected = $module->getContent();
check(strpos($rejected, 'Tracking domain must be an HTTPS URL') !== false, 'a path is rejected with the reason');
check(Configuration::get(Hardalanalytics::KEY_DOMAIN) === $previous, 'an invalid save does not replace the stored domain');

Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com');
Configuration::updateValue(Hardalanalytics::KEY_AUTO, 0);
Configuration::updateValue(Hardalanalytics::KEY_SPA, 0);
$module = configuredModule();
Configuration::updateValue(Hardalanalytics::KEY_AUTO, 0);
Configuration::updateValue(Hardalanalytics::KEY_SPA, 0);
$html = $module->hookDisplayHeader([]);
check(trackerTagCount($html) === 1, 'a configured storefront gets one tracker tag');
check(strpos($html, 'data-auto-track="false"') !== false && strpos($html, 'data-spa="false"') !== false, 'saved switches are written on the tag');
check(strpos($html, 'data-consent') === false, 'the module does not set data-consent itself');
check($module->hookDisplayHeader([]) === '', 'the tracker is not printed twice in one request');

$module = configuredModule();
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
check($identity['traits']['country'] === 'France', 'identify includes country');
check(!array_key_exists('phone', []) || $identity['traits']['phone'] !== '', 'phone is not an empty string');

$customer->logged = false;
check($module->buildIdentity() === null, 'a guest produces no identity payload');
$customer->logged = true;
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 0);
check($module->buildIdentity() === null, 'identify stays off when the switch is off');
Configuration::updateValue(Hardalanalytics::KEY_IDENTIFY, 1);

$module = configuredModule();
fillHatProduct();
Tools::$values['id_product'] = 3;
$module->context->controller->php_self = 'product';
$productHtml = $module->hookDisplayHeader([]);
$productConfig = configFromHtml($productHtml);
check($productConfig['events'][0]['name'] === 'view_item', 'a product page queues view_item');
check_eq($productConfig['events'][0]['payload']['value'], 10.0, 'view_item value is the tax-excluded price');
check_eq($productConfig['events'][0]['payload']['items'][0]['item_id'], 'SKU-3', 'view_item item_id is the reference');
check_eq($productConfig['events'][0]['payload']['items'][0]['item_sku'], 'SKU-3', 'view_item includes item_sku');
check_eq($productConfig['events'][0]['payload']['items'][0]['quantity'], 1, 'view_item quantity is 1');
check(strpos($productConfig['events'][0]['payload']['items'][0]['item_url'], '/product/3') !== false, 'view_item includes the product url');
check($productConfig['identify'] === true, 'identify is enabled in the page config without traits');
check(strpos($productHtml, 'page_view') === false, 'the module does not send its own page_view');

$module = configuredModule();
$module->context->controller->php_self = 'cart';
$module->context->cart->products = [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_with_reduction_without_tax' => 10,
    'price_wt' => 12,
    'price_amount' => 12,
    'cart_quantity' => 2,
    'category' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]];
$cartConfig = configFromHtml($module->hookDisplayHeader([]));
check($cartConfig['events'][0]['name'] === 'view_cart', 'the cart page queues view_cart');
check_eq($cartConfig['events'][0]['payload']['value'], 20.0, 'view_cart excludes tax');

$module = configuredModule();
$module->context->controller->php_self = 'order';
$module->context->cart->products = $module->context->cart->products;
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
check($checkout['events'][0]['name'] === 'begin_checkout', 'checkout queues begin_checkout');
check_eq($checkout['events'][0]['payload']['coupon'], 'WELCOME10', 'begin_checkout includes the cart rule code');
check_eq($checkout['events'][0]['payload']['value'], 10.0, 'begin_checkout value excludes shipping and tax');

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'search';
$module->context->smarty = new HardalTestSmarty();
$module->context->smarty->vars['listing'] = [
    'label' => 'Search',
    'products' => [
        ['id_product' => 3, 'id_product_attribute' => 0],
    ],
];
Tools::$values['s'] = 'hat';
$search = configFromHtml($module->hookDisplayHeader([]));
$names = [];
foreach ($search['events'] as $event) {
    $names[] = $event['name'];
}
check(in_array('view_item_list', $names, true), 'search results queue view_item_list');
check(in_array('search', $names, true), 'search results queue search');
$searchEvent = null;
$listEvent = null;
foreach ($search['events'] as $event) {
    if ($event['name'] === 'search') {
        $searchEvent = $event['payload'];
    }
    if ($event['name'] === 'view_item_list') {
        $listEvent = $event['payload'];
    }
}
check_eq($searchEvent['search_term'], 'hat', 'search_term comes from the query');
check_eq($listEvent['item_list_id'], 'search', 'search list id');
check_eq($listEvent['items'][0]['index'], 0, 'listing items are indexed');
check_eq($search['list']['map']['3:0'], 0, 'the click map points at the list item');

// ArrayObject implements ArrayAccess, IteratorAggregate and Countable.
final class HardalTestProductListingLazyArray extends ArrayObject
{
}

$module = configuredModule();
fillHatProduct();
$module->context->controller->php_self = 'search';
$module->context->smarty = new HardalTestSmarty();
unset(Tools::$values['s']);
Product::$fixtures[4] = array_merge(Product::$fixtures[3], ['reference' => 'SKU-4']);
$module->context->smarty->vars['listing'] = new ArrayObject([
    'search_query' => 'caps',
    'products' => new ArrayIterator([
        new HardalTestProductListingLazyArray(['id_product' => 4, 'id_product_attribute' => 7]),
        new HardalTestProductListingLazyArray(['id_product' => 3]),
    ]),
]);
$lazyConfig = configFromHtml($module->hookDisplayHeader([]));
$lazyEvents = array_column($lazyConfig['events'], 'payload', 'name');
$lazyItems = $lazyEvents['view_item_list']['items'];
check_eq(array_column($lazyItems, 'item_id'), ['SKU-4', 'SKU-3'], 'lazy products populate view_item_list');
check_eq(array_column($lazyItems, 'index'), [0, 1], 'lazy products keep their displayed positions');
check_eq($lazyConfig['list']['map'], ['4:7' => 0, '3:0' => 1], 'lazy products populate the select_item map');
check_eq($lazyEvents['search']['search_term'], 'caps', 'lazy listing supplies the search query');
$module->buildListedProducts('search', 'Search Results', '0-0,4-7,3-0', $productKeys);
check_eq($productKeys, ['4:7', '3:0'], 'snapshot keys omit skipped products and preserve combinations');


$module = configuredModule();
fillHatProduct();
$order = new Order();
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
$first = $module->hookDisplayOrderConfirmation(['order' => $order]);
check(strpos($first, 'XKBKNABJK') !== false, 'purchase is armed with the order reference');
check(strpos($first, '"tax":6.2') !== false || strpos($first, '"tax":6.20') !== false, 'purchase tax is separate from value');
check(strpos($first, '"shipping":5.99') !== false, 'purchase shipping is separate from value');
check(strpos($first, 'SUMMER20') !== false, 'purchase includes the coupon');
check(substr_count($first, 'trackPurchase(') === 1, 'the confirmation hook prints one purchase call');
check($module->hookDisplayOrderConfirmation(['order' => $order]) === '', 'a second confirmation render does not arm purchase again');
check(strpos((string) $module->context->cookie->hardalanalytics_purchases, 'XKBKNABJK') !== false, 'the order reference is stored for reloads');

$module = configuredModule();
$module->hookActionCustomerAccountAdd([]);
$module->hookActionAuthentication([]);
check($module->consumeAuthEvent() === 'sign_up', 'registration is sign_up even when login also fires');
check($module->consumeAuthEvent() === null, 'the auth flag is consumed once');
$module->hookActionAuthentication([]);
check($module->consumeAuthEvent() === 'login', 'a later login is login');

$module = configuredModule();
$module->context->controller = new AdminModulesController();
check($module->hookDisplayHeader([]) === '', 'the back office controller gets no tracker');
$module = configuredModule();
$module->context->employee = (object) ['id' => 4];
check($module->hookDisplayHeader([]) === '', 'an employee preview gets no tracker');

Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com/tracker.js');
$module = new Hardalanalytics();
check($module->hookDisplayHeader([]) === '', 'a stored path URL still fails the output guard');

$module = configuredModule();
fillHatProduct();
$line = $module->buildAddToCartPayload(3, 0, 3);
check_eq($line['value'], 30.0, 'the snapshot prices the added quantity without tax');
check_eq($line['items'][0]['quantity'], 3, 'the snapshot quantity is the quantity added');

$module = resetHardalState();
$module->install();
Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com');
check($module->uninstall() === true, 'uninstall succeeds');
foreach (Hardalanalytics::configurationKeys() as $key) {
    check(!array_key_exists($key, Configuration::$store), 'uninstall removes ' . $key);
}
check(Module::$uninstalls > 0, 'uninstall calls the parent uninstall');
