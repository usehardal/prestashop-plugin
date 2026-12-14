<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalDelivery
{
    private function installDelivery()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_delivery` (
            event_id CHAR(64) PRIMARY KEY,
            destination CHAR(64) NOT NULL,
            owner_id CHAR(64) NOT NULL,
            kind VARCHAR(24) NOT NULL,
            object_id INT UNSIGNED NOT NULL,
            attribute_id INT UNSIGNED NOT NULL DEFAULT 0,
            expires INT UNSIGNED NOT NULL,
            lease_end INT UNSIGNED NOT NULL DEFAULT 0,
            receipt CHAR(32) DEFAULT NULL,
            done TINYINT UNSIGNED NOT NULL DEFAULT 0,
            INDEX pending (destination, owner_id, done, lease_end),
            INDEX expiry (expires)
        ) ENGINE=InnoDB');
    }

    public function migrateRefunds()
    {
        $db = Db::getInstance();
        $old = '`' . _DB_PREFIX_ . 'hardal_refund`';
        $tables = $db->executeS("SHOW TABLES LIKE '" . _DB_PREFIX_ . "hardal_refund'");
        if (!$tables) {
            return $tables !== false;
        }

        $offset = 0;
        $batch = 500;
        do {
            $rows = $db->executeS("SELECT id_shop, id_customer, id_order_slip, destination FROM $old
                ORDER BY id_order_slip, destination LIMIT $offset, $batch", true, false);
            if ($rows === false) {
                return false;
            }
            foreach ($rows as $row) {
                $shop = (int) $row['id_shop'];
                $canonical = $this->refundDestination($shop, $legacy);
                $destination = $canonical && $row['destination'] === $legacy ? $canonical : $row['destination'];
                $owner = hash('sha256', $shop . ':customer:' . (int) $row['id_customer']);
                $slip = (int) $row['id_order_slip'];
                if (!$this->insertDelivery($destination, $owner, 'refund', $slip, 0, $slip, false)) {
                    return false;
                }
            }
            $offset += $batch;
        } while (count($rows) === $batch);

        return $db->execute('DROP TABLE ' . $old);
    }

    private function destination()
    {
        $scope = $this->trackingScope();

        return $scope ? hash('sha256', substr($scope, strpos($scope, ':') + 1)) : '';
    }

    protected function sendAnalyticsCookie($header)
    {
        if (!headers_sent()) {
            header($header, false);
        }
    }

    private function browserHandle($create, $confirmedCart = 0)
    {
        $name = '__Host-hardal_' . (int) $this->context->shop->id;
        $value = $_COOKIE[$name] ?? '';
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}(?:\.[a-f0-9]{64})?$/D', $value)) {
            if (!$create) {
                return ['', ''];
            }
            $value = bin2hex(random_bytes(16));
        }
        $handle = substr($value, 0, 32);
        if ($confirmedCart) {
            $value = $handle . '.' . hash_hmac('sha256', (string) $confirmedCart, $handle);
        }
        if ($confirmedCart || $value !== ($_COOKIE[$name] ?? '')) {
            $_COOKIE[$name] = $value;
            // PHP 7.2 lacks the SameSite options array for setcookie().
            $this->sendAnalyticsCookie("Set-Cookie: $name=$value; Max-Age=86400; Path=/; Secure; HttpOnly; SameSite=Lax");
        }

        return [$handle, substr($value, 33) ?: ''];
    }

    public function replayOwner($scope)
    {
        list($handle, $confirmed) = $this->browserHandle(true);
        $customer = $this->context->customer;
        if ($customer->isLogged()) {
            $owner = 'customer:' . (int) $customer->id . ':' . ($this->context->cookie->session_id ?? '');
        } else {
            // Confirmation clears guest account and cart fields after the verified hook.
            $cart = (int) ($this->currentCart()->id ?? 0);
            $owner = 'guest:' . ($cart ? hash_hmac('sha256', (string) $cart, $handle) : $confirmed);
        }

        return hash_hmac('sha256', $scope . ':' . $owner, $handle);
    }

    private function owner($create = false, $confirmedCart = 0)
    {
        $customer = $this->context->customer;
        $shop = (int) $this->context->shop->id;
        if ($customer && $customer->isLogged() && !empty($customer->id)) {
            return hash('sha256', $shop . ':customer:' . (int) $customer->id);
        }
        list($handle) = $this->browserHandle($create, $confirmedCart);

        return $handle === '' ? '' : hash('sha256', $shop . ':browser:' . $handle);
    }

    private function remember($kind, $object = 0, $attribute = 0, $identity = null, $confirmedCart = 0)
    {
        try {
            $destination = $this->destination();
            if ($destination) {
                $this->insertDelivery($destination, $this->owner(true, $confirmedCart), $kind, $object, $attribute, $identity);
            }
        } catch (Throwable $error) {
            // A failed analytics write must not interrupt checkout or authentication.
        }
    }

    private function insertDelivery($destination, $owner, $kind, $object, $attribute, $identity, $cleanup = true)
    {
        $ttl = $kind === 'refund' ? 7776000 : ($kind === 'purchase' ? 86400 : 1800);
        $id = hash('sha256', $destination . ':' . $kind . ':' . ($identity ?? bin2hex(random_bytes(16))));
        $db = Db::getInstance();
        if ($cleanup) {
            $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'hardal_delivery` WHERE expires <= ' . time()
                . " AND NOT (kind = 'purchase' AND done = 1) LIMIT 100");
        }

        return $db->insert('hardal_delivery', [
            'event_id' => $id, 'destination' => $destination, 'owner_id' => $owner, 'kind' => $kind,
            'object_id' => (int) $object, 'attribute_id' => (int) $attribute, 'expires' => time() + $ttl,
        ], false, true, Db::INSERT_IGNORE);
    }

    private function deliveryWhere()
    {
        $owner = $this->owner();
        $destination = $this->destination();

        return $owner && $destination ? "owner_id = '$owner' AND destination = '$destination'" : '';
    }

    public function acknowledgeDelivery($id, $receipt)
    {
        $where = $this->deliveryWhere();
        if (!$where || !preg_match('/^[0-9a-f]{64}$/D', $id) || !preg_match('/^[0-9a-f]{32}$/D', $receipt)) {
            return false;
        }
        $db = Db::getInstance();
        $where .= " AND event_id = '$id' AND receipt = '$receipt'";
        $table = '`' . _DB_PREFIX_ . 'hardal_delivery`';
        $expiry = self::PURCHASE_EXPIRY;
        if (!$db->execute("UPDATE $table SET done = 1, expires = IF(kind = 'purchase', $expiry, expires) WHERE $where")) {
            return false;
        }
        $row = $db->getRow("SELECT kind, object_id FROM $table WHERE $where AND done = 1", false);
        if ($row && $row['kind'] === 'purchase') {
            $order = new Order((int) $row['object_id']);
            if ($this->isLoaded($order)) {
                $this->purchaseSnapshot($order, $order->id_cart, $order->secure_key, trim($order->reference));
            }
        }

        return (bool) $row;
    }

    public function claimDeliveries($resume = '')
    {
        $result = ['ok' => true, 'events' => []];
        $where = $this->deliveryWhere();
        if (!$where) {
            return $result;
        }
        $db = Db::getInstance();
        $table = '`' . _DB_PREFIX_ . 'hardal_delivery`';
        $now = time();
        $where .= " AND done = 0 AND expires > $now";
        if ($resume !== '') {
            if (!preg_match('/^[a-f0-9]{32}$/D', $resume)) {
                return ['ok' => false];
            }
            // Rotate a transferred claim atomically, even within its lease.
            $where .= " AND receipt = '$resume'";
        }
        $rows = $db->executeS("SELECT * FROM $table WHERE $where ORDER BY lease_end, expires LIMIT 11", true, false);
        foreach ($rows ?: [] as $index => $row) {
            if ($index === 10) {
                $result['retryAfter'] = 1;
                break;
            }
            if ($resume === '' && $row['lease_end'] > $now) {
                $result['retryAfter'] = $row['lease_end'] - $now + 1;
                break;
            }
            $id = $row['event_id'];
            $receipt = bin2hex(random_bytes(16));
            $end = $now + 60;
            $condition = "$where AND event_id = '$id'";
            if ($resume === '') {
                $condition .= " AND lease_end <= $now";
            }
            if (!$db->execute("UPDATE $table SET receipt = '$receipt', lease_end = $end WHERE $condition")
                || !$db->Affected_Rows()) {
                continue;
            }
            try {
                $payload = $this->deliveryPayload($row);
            } catch (Throwable $error) {
                continue;
            }
            if (!$payload) {
                // Quarantine invalid rows so later batches make progress.
                $db->execute("UPDATE $table SET lease_end = " . ($now + 3600) . " WHERE event_id = '$id' AND receipt = '$receipt'");
                continue;
            }
            $result['events'][] = [
                'id' => $id, 'receipt' => $receipt, 'name' => $row['kind'], 'payload' => $payload,
                'ttl' => min($end, (int) $row['expires']) - $now - 2,
            ];
        }

        return $result;
    }

    private function deliveryPayload($row)
    {
        $id = (int) $row['object_id'];
        switch ($row['kind']) {
            case 'login':
            case 'sign_up':
                return ['method' => 'PrestaShop'];
            case 'add_to_wishlist':
                return $this->buildAddToCartPayload($id, (int) $row['attribute_id'], 1);
            case 'refund':
                return $this->refundPayload($id);
            case 'purchase':
                $order = new Order($id);
                if ($this->isLoaded($order)) {
                    return $this->purchaseSnapshot($order, $order->id_cart, $order->secure_key);
                }
        }

        return null;
    }
}
