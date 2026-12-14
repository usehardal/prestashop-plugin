<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalRecords
{
    private function installRecords()
    {
        $db = Db::getInstance();
        $common = 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_shop INT UNSIGNED NOT NULL, id_customer INT UNSIGNED NOT NULL,
            destination CHAR(64) NOT NULL, created INT UNSIGNED NOT NULL, ';
        return $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_purchase` (
            transaction_hash CHAR(64) PRIMARY KEY) ENGINE=InnoDB')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_refund` (' . $common . '
            id_order INT UNSIGNED NOT NULL, id_order_slip INT UNSIGNED NOT NULL,
            sent TINYINT NOT NULL DEFAULT 0, UNIQUE KEY (id_order_slip, destination),
            KEY (id_shop, id_customer, destination, sent, id)) ENGINE=InnoDB')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_account` (' . $common . '
            event_name VARCHAR(24) NOT NULL, product INT UNSIGNED NOT NULL, attribute_id INT UNSIGNED NOT NULL,
            KEY (created), KEY (id_shop, id_customer, destination, id)) ENGINE=InnoDB');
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

    private function remember($event, $product = 0, $attribute = 0)
    {
        try {
            if (!$this->signedIn() || !$this->shouldOutput()) {
                return;
            }
            $db = Db::getInstance();
            $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'hardal_account` WHERE created < ' . (time() - self::ACCOUNT_SECONDS));
            $db->insert('hardal_account', [
                'id_shop' => (int) $this->context->shop->id,
                'id_customer' => (int) $this->context->customer->id,
                'destination' => hash('sha256', $this->trackingScope()),
                'created' => time(), 'event_name' => $event,
                'product' => (int) $product, 'attribute_id' => (int) $attribute,
            ]);
        } catch (Throwable $error) {
            // Analytics cannot interrupt a customer action.
        }
    }

    public function claimEvents($consent)
    {
        if ($consent !== 'granted' || !$this->signedIn() || !$this->shouldOutput()) {
            return ['ok' => false];
        }
        $events = [];
        $db = Db::getInstance();
        $where = ' WHERE id_shop = ' . (int) $this->context->shop->id
            . ' AND id_customer = ' . (int) $this->context->customer->id
            . " AND destination = '" . hash('sha256', $this->trackingScope()) . "'";
        foreach (['account', 'refund'] as $kind) {
            $refund = $kind === 'refund';
            $table = '`' . _DB_PREFIX_ . 'hardal_' . $kind . '`';
            $filter = $where . ($refund ? ' AND sent = 0' : ' AND created >= ' . (time() - self::ACCOUNT_SECONDS));
            $rows = $db->executeS('SELECT * FROM ' . $table . $filter . ' ORDER BY id LIMIT ' . self::CLAIM_LIMIT, true, false);
            foreach ($rows as $row) {
                // Only the first reader wins. Invalid slips also leave the pending set.
                $write = $refund ? 'UPDATE ' . $table . ' SET sent = 1' : 'DELETE FROM ' . $table;
                if (!$db->execute($write . $filter . ' AND id = ' . (int) $row['id']) || !$db->Affected_Rows()) {
                    continue;
                }
                try {
                    $name = $refund ? 'refund' : $row['event_name'];
                    if ($refund) {
                        $payload = $this->refundPayload((int) $row['id_order_slip'], (int) $row['id_order']);
                    } elseif ($name === 'add_to_wishlist') {
                        $id = (int) $row['product'];
                        $attr = $this->resolveAttribute($id, (int) $row['attribute_id'], '');
                        $payload = $this->buildAddToCartPayload($id, $attr, 1);
                    } else {
                        $payload = ['method' => 'PrestaShop'];
                    }
                    if ($payload) {
                        $events[] = ['name' => $name, 'payload' => $payload];
                    }
                } catch (Throwable $error) {
                    // A deleted order or product must not block later events.
                }
            }
        }

        return ['ok' => true, 'events' => $events];
    }
}
