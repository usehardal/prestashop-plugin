<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/classes/HardalAjaxController.php';

class HardalanalyticsSnapshotModuleFrontController extends HardalAjaxController
{
    protected function allowsBootstrap()
    {
        return true;
    }

    protected function responseBody()
    {
        $scope = $this->input('scope');
        $extra = [];
        if ($scope === 'cart') {
            $payload = $this->module->buildCartSnapshot($keys, $precision);
            $extra['keys'] = $keys;
            $extra['precision'] = $precision;
            $extra['empty'] = !$payload && empty($this->context->cart->getProducts());
            $extra['cartId'] = (int) ($this->context->cart->id ?? 0);
        } elseif ($scope === 'purchase') {
            $payload = $this->module->servePurchase((int) $this->input('id_cart'), $this->input('proof'));
        } elseif ($scope === 'list') {
            $payload = $this->module->buildListedProducts(
                $this->input('item_list_id'), $this->input('item_list_name'), $this->input('products'), $keys
            );
            $extra['productKeys'] = $keys;
        } elseif ($scope === '') {
            $id = (int) $this->input('id_product');
            $quantity = (int) $this->input('quantity');
            $attribute = $this->module->resolveAttribute($id, (int) $this->input('id_product_attribute'), $this->input('attributes'));
            if ($attribute === null || $quantity < 1) {
                return ['ok' => false];
            }
            $payload = $this->module->buildAddToCartPayload(
                $id, $attribute, $quantity, max(0, (int) $this->input('price_quantity')),
                (int) $this->input('id_customization')
            );
            $extra['attribute'] = $attribute;
        } else {
            return ['ok' => false];
        }

        return ['ok' => is_array($payload), 'payload' => $payload] + $extra;
    }
}
