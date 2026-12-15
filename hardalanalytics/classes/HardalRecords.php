<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalRecords
{
    private function installRecords()
    {
        $db = Db::getInstance();
        return $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_purchase` (
            transaction_hash CHAR(64) PRIMARY KEY) ENGINE=InnoDB');
    }

    public function servePurchase($cartId, $proof)
    {
        $scope = $this->trackingScope();
        if (!$scope || $cartId < 1 || !$proof) {
            return null;
        }
        $order = new Order((int) Order::getIdByCartId($cartId));
        if (!$this->isLoaded($order) || empty($order->secure_key)
            || !hash_equals(hash('sha256', $scope . ':' . $cartId . ':' . $order->secure_key), $proof)) {
            return null;
        }
        $payload = $this->purchaseSnapshot($order, $cartId, $order->secure_key);
        $db = Db::getInstance();
        if (!$payload || !$db->insert('hardal_purchase', [
            'transaction_hash' => hash('sha256', $scope . ':' . $payload['transaction_id']),
        ], false, true, Db::INSERT_IGNORE) || !$db->Affected_Rows()) {
            return null;
        }

        return $payload;
    }

    public function signedIn()
    {
        $customer = $this->context->customer;

        return !empty($customer->id) && empty($customer->is_guest) && $customer->isLogged();
    }
}
