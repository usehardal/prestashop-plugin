<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalStorefront
{
    private function sensitiveRequest()
    {
        if (in_array($this->pageName(), ['password', 'password-reset'], true)) {
            return true;
        }
        $confirmation = $this->pageName() === 'order-confirmation';
        $referrer = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_QUERY);

        return $this->sensitiveQuery($referrer) || $this->sensitiveQuery($_SERVER['QUERY_STRING'] ?? '', $confirmation);
    }

    private function sensitiveQuery($query, $confirmation = false, $receiptLink = false)
    {
        foreach (explode('&', (string) $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            if ($confirmation && in_array($name, ['key', 'secure_key', 'id_cart'], true)) {
                if (!$receiptLink) {
                    continue;
                }
                // Classic can repeat the receipt parameters in navigation links.
                $current = $name === 'id_cart' ? ($_GET['id_cart'] ?? null)
                    : ($_GET['key'] ?? $_GET['secure_key'] ?? null);
                if (is_string($current) && $current !== '' && urldecode($parts[1] ?? '') === $current) {
                    continue;
                }
            }
            if (preg_match('/(?:key|token)$|^(?:id_cart|id_customer|email|password|passwd|reset_token.*|token_.+)$/i', $name)) {
                return true;
            }
        }

        return false;
    }

    // The cart ID and order key open the confirmation page without a login. Drop them from the
    // address before the deferred tracker reads it, so neither the automatic page_view nor the
    // next page's referrer carries them. A reload then lands on PrestaShop's order history.
    private function receiptUrlCleanup()
    {
        if ($this->pageName() !== 'order-confirmation') {
            return '';
        }

        return '<script>(function(){try{var u=new URL(location.href);'
            . '["id_cart","key","secure_key"].forEach(function(k){u.searchParams.delete(k);});'
            . 'history.replaceState(history.state,"",u.href);}catch(e){}})();</script>';
    }

    // Only the final server render includes the theme's outbound links.
    public function hookActionOutputHTMLBefore($params)
    {
        if (!$this->headerSent || empty($params['html'])) {
            return;
        }
        $settings = $this->readSettings();
        $tag = $this->scriptTag->renderIfReady($settings, $this->tagConsent);
        if (!$tag || !$this->validator->normalizeSwitch($settings['auto_track'], true)
            || strpos($params['html'], $tag) === false) {
            return;
        }
        preg_match_all('~<(?:a|area)\b[^>]*?\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i',
            $params['html'], $links, PREG_SET_ORDER);
        $confirmation = $this->pageName() === 'order-confirmation';
        foreach ($links as $link) {
            $url = html_entity_decode(end($link), ENT_QUOTES, 'UTF-8');
            $parts = parse_url($url);
            $fragment = explode('?', $parts['fragment'] ?? '');
            if (isset($parts['user']) || $this->sensitiveQuery($parts['query'] ?? '', $confirmation, true)
                || $this->sensitiveQuery(end($fragment))) {
                $settings['auto_track'] = false;
                $params['html'] = str_replace($tag, $this->scriptTag->renderIfReady($settings, $this->tagConsent), $params['html']);
                return;
            }
        }
    }

    private function cartData()
    {
        $payload = $this->buildCartSnapshot($keys, $precision);
        $cart = $this->currentCart();

        return [
            'ok' => (bool) $payload,
            'empty' => !$payload && $cart && !$cart->getProducts(),
            'payload' => $payload,
            'keys' => $keys,
            'precision' => $precision,
            'cartId' => (int) ($cart->id ?? 0),
        ];
    }

    private function productData($attribute)
    {
        $id = (int) Tools::getValue('id_product');
        $groups = Tools::getValue('group');
        $selection = !$attribute && is_array($groups) ? implode(',', array_map('intval', $groups)) : '';
        $attribute = $this->resolveAttribute($id, $attribute, $selection);
        if ($attribute === null) {
            return null;
        }
        $payload = $this->buildAddToCartPayload($id, $attribute, 1);

        return $payload ? compact('id', 'attribute', 'payload') : null;
    }

    private function listData(array $listing)
    {
        $page = $this->pageName();
        $meta = $this->listMeta($page, $listing);
        $pairs = [];
        foreach ($this->listingArray($listing['products'] ?? []) as $product) {
            $row = $this->listingArray($product, ['id_product', 'id_product_attribute']);
            if (!empty($row['id_product'])) {
                $pairs[] = (int) $row['id_product'] . '-' . (int) ($row['id_product_attribute'] ?? 0);
            }
            if (count($pairs) >= self::LIST_LIMIT) {
                break;
            }
        }
        $payload = $this->buildListedProducts($meta['id'], $meta['name'], implode(',', $pairs), $keys);

        return $payload ? compact('payload', 'keys') + ['currency' => $this->currencyIso()] : null;
    }

    // Extend only PrestaShop's existing JSON responses. Preserve the original
    // serialized fields (including empty objects and numeric strings).
    private function extendResponse($params, $kind)
    {
        try {
            $json = trim($params['value'] ?? '');
            if (substr($json, 0, 1) !== '{' || !$this->shouldOutput()) {
                return;
            }
            $body = json_decode($json, true);
            if (!$body || isset($body['hardal'])) {
                return;
            }
            if (($kind === 'cart' && !empty($body['success'])) || ($kind === 'delivery' && isset($body['preview']))) {
                $data = $this->cartData();
            } elseif ($kind === 'product' && isset($body['id_product_attribute'])) {
                $data = $this->productData((int) $body['id_product_attribute']);
            } elseif ($kind === 'list' && isset($body['products'])) {
                $data = $this->listData($body);
            } else {
                return;
            }
            $encoded = $this->jsonForScript($data);
            if ($encoded !== '') {
                $params['value'] = substr($json, 0, -1) . ',"hardal":' . $encoded . '}';
            }
        } catch (Throwable $error) {
            // Leave the native response intact if analytics data is unavailable.
        }
    }

    private function responseHooks()
    {
        return [
            'actionAjaxDieCartControllerdisplayAjaxUpdateBefore',
            'actionAjaxDieOrderControllerdisplayAjaxselectDeliveryOptionBefore',
            'actionAjaxDieProductControllerdisplayAjaxRefreshBefore',
            'actionAjaxDieCategoryControllerdoProductSearchBefore',
            'actionAjaxDieSearchControllerdoProductSearchBefore',
            'actionAjaxDieManufacturerControllerdoProductSearchBefore',
            'actionAjaxDieSupplierControllerdoProductSearchBefore',
            'actionAjaxDieNewProductsControllerdoProductSearchBefore',
            'actionAjaxDieBestSalesControllerdoProductSearchBefore',
            'actionAjaxDiePricesDropControllerdoProductSearchBefore',
        ];
    }

    public function hookActionAjaxDieCartControllerDisplayAjaxUpdateBefore($params)
    {
        $this->extendResponse($params, 'cart');
    }

    public function hookActionAjaxDieOrderControllerDisplayAjaxSelectDeliveryOptionBefore($params)
    {
        $this->extendResponse($params, 'delivery');
    }

    public function hookActionAjaxDieProductControllerDisplayAjaxRefreshBefore($params)
    {
        $this->extendResponse($params, 'product');
    }

    public function hookActionAjaxDieCategoryControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDieSearchControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDieManufacturerControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDieSupplierControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDieNewProductsControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDieBestSalesControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }

    public function hookActionAjaxDiePricesDropControllerDoProductSearchBefore($params)
    {
        $this->extendResponse($params, 'list');
    }
}
