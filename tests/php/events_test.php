<?php

echo "\n# event payloads\n";

$mapper = new HardalCatalogMapper();
$events = new HardalEventPayloadBuilder($mapper);

$sku = $mapper->itemId(['id_product' => 3, 'reference' => 'SKU-3']);
check($sku === 'SKU-3', 'item_id uses the reference when it is present');
$fallbackId = $mapper->itemId(['id_product' => 3, 'reference' => '  ']);
check($fallbackId === '3', 'item_id falls back to the product id');
$combinationId = $mapper->itemId(['id_product' => 3, 'id_product_attribute' => 9, 'reference' => '']);
check($combinationId === 'combination:9', 'without a reference, item_id is the combination id');
$referenceWins = $mapper->itemId(['id_product' => 3, 'id_product_attribute' => 9, 'reference' => 'SKU-3-M']);
check($referenceWins === 'SKU-3-M', 'a reference wins over the combination id');
$orderRef = $mapper->itemId(['product_id' => 9, 'product_reference' => '']);
check($orderRef === '9' && $orderRef !== $combinationId, 'order rows without a reference use product_id');

$unit = $mapper->unitPriceExclTax([
    'price_with_reduction_without_tax' => 10,
    'price_wt' => 12,
    'price_amount' => 12,
    'unit_price_tax_incl' => 12,
]);
check(abs($unit - 10) < 0.001, 'tax-excluded unit price wins over tax-inclusive fields');

$rawCart = $mapper->unitPriceExclTax([
    'price' => 10,
    'price_wt' => 12,
]);
check(abs($rawCart - 10) < 0.001, 'raw cart price is used only beside price_wt');

$formatted = $mapper->unitPriceExclTax([
    'price' => '€12.00',
    'price_amount' => 12,
]);
check($formatted === null, 'a formatted price is not treated as tax-excluded');

$view = $events->viewItem('eur', [
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'price_wt' => 12,
    'quantity' => 4,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]);
check_eq($view, [
    'currency' => 'EUR',
    'value' => 10.0,
    'items' => [[
        'item_id' => 'SKU-3',
        'item_name' => 'Hat',
        'item_brand' => 'Hardal',
        'item_category' => 'Accessories',
        'item_sku' => 'SKU-3',
        'price' => 10.0,
        'quantity' => 1,
    ]],
], 'view_item uses quantity 1 and the tax-excluded price');

$viewId = $events->viewItem('EUR', [
    'id_product' => 8,
    'reference' => '',
    'name' => 'Mug',
    'price_tax_excl' => 5.5,
    'category_name' => 'Kitchen',
    'manufacturer_name' => '',
]);
check($viewId['items'][0]['item_id'] === '8', 'view_item without a reference uses the product id');
check($viewId['items'][0]['quantity'] === 1, 'view_item quantity stays 1');
check(abs($viewId['value'] - 5.5) < 0.001, 'view_item value is the unit price');

$added = $events->addToCart('EUR', [
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'price_wt' => 12,
    'quantity' => 5,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
], 3);
check_eq($added['value'], 30.0, 'add_to_cart value is unit price times the added quantity');
check_eq($added['items'][0]['quantity'], 3, 'add_to_cart quantity is the quantity added, not the line total');
check_eq($added['items'][0]['price'], 10.0, 'add_to_cart price excludes tax');
check(!array_key_exists('shipping', $added) && !array_key_exists('tax', $added), 'add_to_cart does not add shipping or tax');

$checkout = $events->beginCheckout('EUR', [
    [
        'id_product' => 3,
        'reference' => 'SKU-3',
        'name' => 'Hat',
        'price_with_reduction_without_tax' => 10,
        'price_wt' => 12,
        'cart_quantity' => 2,
        'category' => 'Accessories',
        'manufacturer_name' => 'Hardal',
        'total_shipping' => 15,
    ],
    [
        'id_product' => 5,
        'reference' => '',
        'name' => 'Mug',
        'price_with_reduction_without_tax' => 5.5,
        'price_wt' => 6.6,
        'quantity' => 1,
        'category_name' => 'Kitchen',
        'manufacturer_name' => 'Acme',
    ],
]);
check_eq($checkout['value'], 25.5, 'begin_checkout value is the items subtotal without shipping or tax');
check_eq($checkout['items'][0]['quantity'], 2, 'begin_checkout keeps the cart quantity');
check_eq($checkout['items'][1]['item_id'], '5', 'begin_checkout falls back to the product id');
check_eq($checkout['items'][0]['price'], 10.0, 'begin_checkout item price excludes tax');
check(!array_key_exists('shipping', $checkout) && !array_key_exists('tax', $checkout), 'begin_checkout omits shipping and tax');

$emptyCheckout = $events->beginCheckout('EUR', []);
check($emptyCheckout === null, 'an empty cart does not send begin_checkout');

$rounded = $events->beginCheckout('EUR', [[
    'id_product' => 1,
    'reference' => 'ODD',
    'name' => 'Odd',
    'price_tax_excl' => 10.335,
    'quantity' => 2,
    'category_name' => 'Misc',
    'manufacturer_name' => 'Hardal',
]]);
check_eq($rounded['items'][0]['price'], 10.34, 'unit price is rounded to cents');
check_eq($rounded['value'], 20.68, 'line value uses the rounded unit price');

$purchase = $events->purchase('XKBKNABJK', 'USD', [
    [
        'product_id' => 11,
        'product_reference' => 'JKT-WIND-M',
        'product_name' => 'StormShield Windbreaker',
        'unit_price_tax_excl' => 79.99,
        'unit_price_tax_incl' => 97.19,
        'total_price_tax_incl' => 97.19,
        'product_quantity' => 1,
        'category_name' => 'Apparel',
        'manufacturer_name' => 'North',
    ],
    [
        'product_id' => 12,
        'product_reference' => 'SNK-URBAN-10',
        'product_name' => 'UrbanGlide Sneakers',
        'unit_price_tax_excl' => 134.99,
        'unit_price_tax_incl' => 140.98,
        'total_price_tax_incl' => 140.98,
        'total_shipping_tax_excl' => 5.99,
        'product_quantity' => 1,
        'category_name' => 'Footwear',
        'manufacturer_name' => 'Urban',
    ],
]);
check_eq($purchase['transaction_id'], 'XKBKNABJK', 'purchase transaction_id is the order reference');
check_eq($purchase['value'], 214.98, 'purchase value is the items total without shipping or tax');
check_eq($purchase['currency'], 'USD', 'purchase currency is the ISO code');
check_eq(count($purchase['items']), 2, 'purchase includes every item');
check_eq($purchase['tax'], 0.0, 'purchase tax defaults to 0 when the order total is absent');
check_eq($purchase['shipping'], 0.0, 'purchase shipping defaults to 0 when it is absent');
check(!array_key_exists('coupon', $purchase), 'purchase omits an empty coupon');
$withTotals = $events->purchase('XKBKNABJK', 'USD', [
    [
        'product_id' => 11,
        'product_reference' => 'JKT-WIND-M',
        'product_name' => 'StormShield Windbreaker',
        'unit_price_tax_excl' => 79.99,
        'product_quantity' => 1,
        'category_name' => 'Apparel',
        'manufacturer_name' => 'North',
    ],
    [
        'product_id' => 12,
        'product_reference' => 'SNK-URBAN-10',
        'product_name' => 'UrbanGlide Sneakers',
        'unit_price_tax_excl' => 134.99,
        'product_quantity' => 1,
        'category_name' => 'Footwear',
        'manufacturer_name' => 'Urban',
    ],
], ['tax' => 17.2, 'shipping' => 5.99, 'coupon' => 'SUMMER20']);
check_eq($withTotals['value'], 214.98, 'purchase value stays the items total when tax and shipping are present');
check_eq($withTotals['tax'], 17.2, 'purchase tax is reported separately');
check_eq($withTotals['shipping'], 5.99, 'purchase shipping is reported separately');
check_eq($withTotals['coupon'], 'SUMMER20', 'purchase coupon is included when present');
check($events->purchase('', 'EUR', [[
    'id_product' => 1,
    'reference' => 'SKU',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 1,
]]) === null, 'purchase without a transaction id is dropped');
check($events->viewItem('', [
    'id_product' => 1,
    'reference' => 'SKU',
    'name' => 'Hat',
    'price_tax_excl' => 10,
]) === null, 'events without a currency are dropped');

$full = $mapper->item([
    'id_product' => 3,
    'id_product_attribute' => 9,
    'reference' => 'SKU-3-M',
    'name' => 'Hat',
    'price_tax_excl' => 8,
    'regular_price_tax_excl' => 10,
    'category_name' => 'Accessories',
    'category2' => 'Hats',
    'category3' => 'Summer',
    'manufacturer_name' => 'Hardal',
    'variant' => [['group' => 'Size', 'name' => 'M']],
    'url' => 'https://shop.example/hat',
    'index' => 0,
    'quantity' => 1,
], 1);
check_eq($full['item_id'], 'SKU-3-M', 'full item keeps the reference as item_id');
check_eq($full['item_sku'], 'SKU-3-M', 'full item includes item_sku');
check_eq($full['item_category2'], 'Hats', 'item_category2 is included when present');
check_eq($full['item_category3'], 'Summer', 'item_category3 is included when present');
check_eq($full['item_variant'], 'Size: M', 'item_variant uses group and value');
check_eq($full['item_url'], 'https://shop.example/hat', 'item_url is included');
check_eq($full['discount'], 2.0, 'discount is the tax-excluded unit discount');
check_eq($full['price'], 8.0, 'price is the discounted tax-excluded unit');
check_eq($full['index'], 0, 'list index 0 is kept');
check(!isset($mapper->item([
    'id_product' => 1,
    'reference' => 'SKU',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'regular_price_tax_excl' => 10,
], 1)['discount']), 'a zero discount is omitted');

$list = $events->viewItemList('category-4', 'Clothes', [
    [
        'id_product' => 3,
        'reference' => 'SKU-3',
        'name' => 'Hat',
        'price_tax_excl' => 10,
        'category_name' => 'Accessories',
        'manufacturer_name' => 'Hardal',
    ],
]);
check_eq($list['item_list_id'], 'category-4', 'view_item_list id');
check_eq($list['item_list_name'], 'Clothes', 'view_item_list name');
check_eq($list['items'][0]['index'], 0, 'view_item_list items include index');
check_eq($list['items'][0]['quantity'], 1, 'view_item_list quantity is 1');
check(!isset($list['currency']), 'view_item_list does not invent a currency');

$selected = $events->selectItem('search', 'Search Results', [[
    'id_product' => 5,
    'reference' => '',
    'name' => 'Mug',
    'price_tax_excl' => 5.5,
    'category_name' => 'Kitchen',
    'manufacturer_name' => 'Acme',
    'index' => 2,
]]);
check_eq($selected['items'][0]['item_id'], '5', 'select_item uses the product id without a reference');
check_eq($selected['items'][0]['index'], 2, 'select_item keeps the list index');

check_eq($events->search('bluetooth speaker'), ['search_term' => 'bluetooth speaker'], 'search sends the query');
check($events->search('   ') === null, 'blank search is dropped');

$checkoutCoupon = $events->beginCheckout('EUR', [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 2,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]], 'WELCOME10');
check_eq($checkoutCoupon['coupon'], 'WELCOME10', 'begin_checkout includes a coupon when the cart has one');
check_eq($checkoutCoupon['value'], 20.0, 'begin_checkout coupon does not change the items value');
check(!isset($checkoutCoupon['shipping']) && !isset($checkoutCoupon['tax']), 'begin_checkout does not add shipping or tax');

$shipping = $events->addShippingInfo('EUR', [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 1,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]], 'Next-day', 'WELCOME10');
check_eq($shipping['shipping_tier'], 'Next-day', 'add_shipping_info sends the carrier');
check_eq($shipping['value'], 10.0, 'add_shipping_info value excludes shipping');
check($events->addShippingInfo('EUR', [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 1,
]], '  ') === null, 'add_shipping_info requires a shipping tier');

$payment = $events->addPaymentInfo('EUR', [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 1,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]], 'Credit Card');
check_eq($payment['payment_type'], 'Credit Card', 'add_payment_info sends the payment type');
check(!isset($payment['coupon']), 'add_payment_info omits an empty coupon');

$cartView = $events->viewCart('EUR', [[
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'price_wt' => 12,
    'quantity' => 2,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
]]);
check_eq($cartView['value'], 20.0, 'view_cart value excludes tax');
check(!isset($cartView['coupon']), 'view_cart does not require a coupon');

$removed = $events->removeFromCart('EUR', [
    'id_product' => 3,
    'reference' => 'SKU-3',
    'name' => 'Hat',
    'price_tax_excl' => 10,
    'quantity' => 1,
    'category_name' => 'Accessories',
    'manufacturer_name' => 'Hardal',
], 1);
check_eq($removed['value'], 10.0, 'remove_from_cart uses the tax-excluded unit price');
check_eq($events->login(), ['method' => 'PrestaShop'], 'login method is PrestaShop');
check_eq($events->signUp(), ['method' => 'PrestaShop'], 'sign_up method is PrestaShop');
