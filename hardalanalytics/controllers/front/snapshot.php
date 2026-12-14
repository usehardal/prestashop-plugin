<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/classes/HardalAjaxController.php';

class HardalanalyticsSnapshotModuleFrontController extends HardalAjaxController
{
    protected function responseBody()
    {
        $scope = $this->input('scope');
        $extra = [];
        if ($scope === 'cart') {
            $payload = $this->module->buildCartSnapshot();
        } elseif ($scope === 'purchase') {
            $cart = (int) ($_POST['cart_id'] ?? 0);
            if ($cart < 1 || empty($_POST['order_key'])) {
                return ['ok' => false];
            }
            $order = new Order((int) Order::getIdByCartId($cart));
            $receipt = ($_POST['received'] ?? '') === '1' ? ($_POST['transaction_id'] ?? '') : null;
            $payload = $this->module->purchaseSnapshot($order, $cart, $_POST['order_key'], $receipt);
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
            $payload = $this->module->buildAddToCartPayload($id, $attribute, $quantity, max(0, (int) $this->input('price_quantity')));
            $extra['attribute'] = $attribute;
        } else {
            return ['ok' => false];
        }

        return ['ok' => is_array($payload), 'payload' => $payload] + $extra;
    }
}
