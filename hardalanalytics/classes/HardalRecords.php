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
            transaction_hash CHAR(64) PRIMARY KEY) ENGINE=InnoDB')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_account` (
                id_shop INT UNSIGNED NOT NULL, id_customer INT UNSIGNED NOT NULL,
                id_session INT UNSIGNED NOT NULL, registration TINYINT NOT NULL, expires INT UNSIGNED NOT NULL,
                PRIMARY KEY (id_shop, id_customer, id_session), INDEX (expires)) ENGINE=InnoDB');
    }

    public function servePurchase($cartId, $key)
    {
        $scope = $this->trackingScope();
        if (!$scope || $cartId < 1 || !$key) {
            return null;
        }
        $order = new Order((int) Order::getIdByCartId($cartId));
        $payload = $this->purchaseSnapshot($order, $cartId, $key);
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
