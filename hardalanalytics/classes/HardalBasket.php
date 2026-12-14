<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalBasket
{
    private function currentCart()
    {
        $cart = $this->context->cart;
        if (!$this->shouldOutput() || !$cart
            || (!empty($cart->id_customer) && (int) $cart->id_customer !== (int) ($this->context->customer->id ?? 0))
            || (!empty($cart->id_shop) && (int) $cart->id_shop !== (int) $this->context->shop->id)) {
            return null;
        }

        return $cart;
    }

    public function cartQuantities()
    {
        $cart = $this->currentCart();
        $products = [];
        foreach ($cart ? $cart->getProducts() : [] as $line) {
            $product = [
                'id_product' => (int) $line['id_product'],
                'id_product_attribute' => (int) ($line['id_product_attribute'] ?? 0),
                'id_customization' => (int) ($line['id_customization'] ?? 0),
                'quantity' => (int) $line['cart_quantity'],
            ];
            $unit = $this->cartUnitPriceExclTax($line);
            if ($unit !== null && (!isset($line['show_price']) || $line['show_price'])) {
                $visible = $this->visibleProduct($product['id_product'], $product['id_product_attribute'], $reference);
                if ($visible) {
                    $product += [
                        'price_tax_excl' => $unit, 'name' => $this->localizedName($visible->name),
                        'reference' => $reference, 'category_name' => $this->categoryName($visible),
                        'manufacturer_name' => $line['manufacturer_name'] ?? '',
                        'attributes_small' => $line['attributes_small'] ?? '',
                    ];
                }
            }
            $products[] = $product;
        }

        return $products;
    }

    private function customizedLine($id, $attribute, $customization)
    {
        $cart = $this->currentCart();
        foreach ($cart ? $cart->getProducts() : [] as $line) {
            if ((int) $line['id_product'] === (int) $id
                && (int) ($line['id_product_attribute'] ?? 0) === (int) $attribute
                && (int) ($line['id_customization'] ?? 0) === (int) $customization) {
                return $line;
            }
        }

        return null;
    }

    public function buildCartSnapshot()
    {
        $cart = $this->currentCart();
        if (!$cart || !$this->pricesVisible()) {
            return null;
        }
        $currency = $this->context->currency;
        if (!empty($cart->id_currency) && (int) $cart->id_currency !== (int) $currency->id) {
            $currency = new Currency((int) $cart->id_currency);
        }
        if (empty($currency->iso_code)) {
            return null;
        }
        $products = $cart->getOrderTotal(false, Cart::ONLY_PRODUCTS);
        $discount = $products + $cart->getOrderTotal(false, Cart::ONLY_WRAPPING)
            - $cart->getOrderTotal(false, Cart::BOTH_WITHOUT_SHIPPING);

        $rules = (array) $cart->getCartRules();

        return $this->builder($currency)->beginCheckout(
            $currency->iso_code, $this->rowsFromCart(), $this->codesFromRules($rules), $discount, $products, $rules
        );
    }

    public function purchaseSnapshot($order, $cartId, $key, $received = null)
    {
        if (!$this->shouldOutput() || !$this->isLoaded($order) || !$cartId
            || (int) $order->id_shop !== (int) $this->context->shop->id
            || (int) $order->id_cart !== (int) $cartId || !is_string($key) || $key === ''
            || !hash_equals((string) $order->secure_key, $key)) {
            return null;
        }
        $customer = $this->context->customer ?? null;
        if ($customer && $customer->isLogged() && (int) $customer->id !== (int) $order->id_customer) {
            return null;
        }
        $reference = trim((string) $order->reference);
        $record = substr(hash('sha256', $this->trackingScope()), 0, 16) . ':' . $reference;
        if (!$reference || $this->purchaseAlreadyRecorded($record)) {
            return null;
        }
        if ($received !== null) {
            if ($received === $reference) {
                $this->recordPurchase($record);
            }
            return null;
        }
        $currency = new Currency((int) $order->id_currency);
        if (!$this->isLoaded($currency)) {
            return null;
        }

        // Multiple delivery addresses can create several orders for one cart.
        // Keep each parcel's discounts attached to its own lines.
        $orders = [(int) $order->id => $order];
        foreach (Order::getByReference($reference) as $part) {
            if ((int) $part->id_cart === (int) $cartId && (int) $part->id_shop === (int) $order->id_shop
                && (int) $part->id_customer === (int) $order->id_customer
                && (int) $part->id_currency === (int) $order->id_currency
                && hash_equals((string) $part->secure_key, $key)) {
                $orders[(int) $part->id] = $part;
            }
        }
        $money = new HardalCatalogMapper($currency->precision ?? 2);
        $builder = new HardalEventPayloadBuilder($money);
        $result = ['transaction_id' => $reference, 'currency' => strtoupper($currency->iso_code),
            'value' => 0, 'tax' => 0, 'shipping' => 0, 'items' => []];
        $codes = [];
        foreach ($orders as $part) {
            $parcel = $builder->purchase($reference, $currency->iso_code, $this->rowsFromOrder($part), $this->orderTotals($part));
            if (!$parcel) {
                return null;
            }
            foreach (['value', 'tax', 'shipping'] as $field) {
                $result[$field] = $money->money($result[$field] + $parcel[$field]);
            }
            foreach ($parcel['items'] as $item) {
                $result['items'][] = $item;
            }
            if (isset($parcel['coupon'])) {
                $codes = array_merge($codes, explode(',', $parcel['coupon']));
            }
        }
        if ($codes) {
            $result['coupon'] = implode(',', array_unique($codes));
        }

        return $result;
    }

    private function builder($currency = null)
    {
        $currency = $currency ?: $this->context->currency;

        return new HardalEventPayloadBuilder(new HardalCatalogMapper($currency->precision ?? 2));
    }

    private function rowsFromCart()
    {
        $cart = isset($this->context->cart) ? $this->context->cart : null;
        if (!is_object($cart) || !method_exists($cart, 'getProducts')) {
            return [];
        }

        $products = $cart->getProducts();
        if (!is_array($products)) {
            return [];
        }

        $rows = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            if (isset($product['show_price']) && !$product['show_price']) {
                return [];
            }
            $idProduct = isset($product['id_product']) ? (int) $product['id_product'] : 0;
            $idAttribute = isset($product['id_product_attribute']) ? (int) $product['id_product_attribute'] : 0;
            $row = [
                'id_product' => $idProduct,
                'id_product_attribute' => $idAttribute,
                'reference' => isset($product['reference']) ? $product['reference'] : '',
                'name' => isset($product['name']) ? $product['name'] : '',
                'total_price_tax_excl' => $product['total'] ?? null,
                'price_tax_excl' => $this->cartUnitPriceExclTax($product),
                'quantity' => isset($product['cart_quantity']) ? $product['cart_quantity'] : (isset($product['quantity']) ? $product['quantity'] : 1),
                'category_name' => $product['category_name'] ?? '',
                'manufacturer_name' => isset($product['manufacturer_name']) ? $product['manufacturer_name'] : '',
                'url' => $this->productUrl($idProduct, $idAttribute),
            ];
            if (isset($product['price_without_reduction_without_tax']) && is_numeric($product['price_without_reduction_without_tax'])) {
                $row['regular_price_tax_excl'] = (float) $product['price_without_reduction_without_tax'];
            }
            if (isset($product['attributes_small']) && !is_array($product['attributes_small'])) {
                $row['variant'] = $product['attributes_small'];
            } elseif (isset($product['attributes'])) {
                $row['variant'] = $product['attributes'];
            }
            if ($row['manufacturer_name'] === '' || $row['category_name'] === '') {
                $details = $this->enrichCatalog($idProduct, $row['reference'], $row['category_name'], $row['manufacturer_name']);
                $row['category_name'] = $details['category'];
                $row['manufacturer_name'] = $details['brand'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function cartUnitPriceExclTax(array $product)
    {
        if (isset($product['price_with_reduction_without_tax']) && is_numeric($product['price_with_reduction_without_tax'])) {
            return (float) $product['price_with_reduction_without_tax'];
        }
        if (isset($product['price_wt'], $product['price']) && is_numeric($product['price'])) {
            return (float) $product['price'];
        }

        return null;
    }

    private function rowsFromOrder($order)
    {
        if (!method_exists($order, 'getProducts')) {
            return [];
        }

        $products = $order->getProducts();
        if (!is_array($products)) {
            return [];
        }

        $rows = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $idProduct = (int) (isset($product['product_id']) ? $product['product_id'] : (isset($product['id_product']) ? $product['id_product'] : 0));
            $idAttribute = (int) (isset($product['product_attribute_id']) ? $product['product_attribute_id'] : (isset($product['id_product_attribute']) ? $product['id_product_attribute'] : 0));
            $reference = trim((string) (isset($product['product_reference']) ? $product['product_reference'] : (isset($product['reference']) ? $product['reference'] : '')));
            $category = trim((string) (isset($product['category_name']) ? $product['category_name'] : ''));
            $brand = trim((string) (isset($product['manufacturer_name']) ? $product['manufacturer_name'] : ''));
            $enriched = $this->enrichCatalog($idProduct, $reference, $category, $brand);

            $unit = null;
            if (isset($product['unit_price_tax_excl']) && is_numeric($product['unit_price_tax_excl'])) {
                $unit = (float) $product['unit_price_tax_excl'];
            } elseif (isset($product['total_price_tax_excl'], $product['product_quantity']) && (int) $product['product_quantity'] > 0 && is_numeric($product['total_price_tax_excl'])) {
                $unit = (float) $product['total_price_tax_excl'] / (int) $product['product_quantity'];
            }

            $row = [
                'id_product' => $idProduct,
                'id_product_attribute' => $idAttribute,
                'reference' => $enriched['reference'],
                'name' => isset($product['product_name']) ? $product['product_name'] : (isset($product['name']) ? $product['name'] : ''),
                'price_tax_excl' => $unit,
                'total_price_tax_excl' => $product['total_price_tax_excl'] ?? null,
                'quantity' => isset($product['product_quantity']) ? $product['product_quantity'] : (isset($product['quantity']) ? $product['quantity'] : 1),
                'category_name' => $enriched['category'],
                'manufacturer_name' => $enriched['brand'],
                'url' => $this->productUrl($idProduct, $idAttribute),
                'variant' => $this->variantFor($idProduct, $idAttribute),
            ];
            if (isset($product['original_product_price']) && $product['original_product_price'] > $unit) {
                $row['regular_price_tax_excl'] = (float) $product['original_product_price'];
            } elseif (!empty($product['reduction_percent']) && $product['reduction_percent'] < 100) {
                $row['regular_price_tax_excl'] = $unit / (1 - $product['reduction_percent'] / 100);
            } elseif (!empty($product['reduction_amount_tax_excl'])) {
                $row['discount'] = (float) $product['reduction_amount_tax_excl'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function orderTotals($order)
    {
        $shipping = 0.0;
        if (isset($order->total_shipping_tax_excl) && is_numeric($order->total_shipping_tax_excl)) {
            $shipping = (float) $order->total_shipping_tax_excl;
        }
        $tax = 0.0;
        if (isset($order->total_paid_tax_incl, $order->total_paid_tax_excl)
            && is_numeric($order->total_paid_tax_incl)
            && is_numeric($order->total_paid_tax_excl)) {
            $tax = (float) $order->total_paid_tax_incl - (float) $order->total_paid_tax_excl;
        }
        if ($tax < 0) {
            $tax = 0.0;
        }

        $discount = (float) ($order->total_discounts_tax_excl ?? 0);
        $rules = (array) $order->getCartRules();
        foreach ($rules as $rule) {
            if (!empty($rule['free_shipping'])) {
                $discount -= $shipping;
                $shipping = 0;
                break;
            }
        }

        return [
            'rules' => $rules,
            'products' => $order->total_products ?? null,
            'discount' => max(0, $discount),
            'tax' => $tax,
            'shipping' => max(0, $shipping),
            'coupon' => $this->codesFromRules($rules),
        ];
    }

    private function codesFromRules(array $rules)
    {
        $codes = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $code = trim((string) (isset($rule['code']) ? $rule['code'] : ''));
            if ($code === '' && !empty($rule['id_cart_rule']) && class_exists('CartRule')) {
                $cartRule = new CartRule((int) $rule['id_cart_rule']);
                if (isset($cartRule->code)) {
                    $code = trim((string) $cartRule->code);
                }
            }
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return implode(',', $codes);
    }

    private function purchaseAlreadyRecorded($transactionId)
    {
        return $this->purchases->alreadyRecorded(
            $transactionId,
            $this->purchaseCookieList(),
            $this->purchaseSessionList()
        );
    }

    private function recordPurchase($transactionId)
    {
        $updated = $this->purchases->add($transactionId, $this->purchaseCookieList());
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (is_object($cookie)) {
            $cookie->{self::PURCHASE_COOKIE} = $updated;
            if (method_exists($cookie, 'write')) {
                $cookie->write();
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::PURCHASE_SESSION] = $this->purchases->add(
                $transactionId,
                $this->purchaseSessionList()
            );
        }
    }

    private function purchaseCookieList()
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!is_object($cookie) || !isset($cookie->{self::PURCHASE_COOKIE})) {
            return '';
        }

        return (string) $cookie->{self::PURCHASE_COOKIE};
    }

    private function purchaseSessionList()
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[self::PURCHASE_SESSION])) {
            return '';
        }

        return (string) $_SESSION[self::PURCHASE_SESSION];
    }
}
