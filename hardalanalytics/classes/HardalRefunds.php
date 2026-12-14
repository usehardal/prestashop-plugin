<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalRefunds
{
    private function installRefunds()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hardal_refund` (
            id_order_slip INT UNSIGNED PRIMARY KEY,
            id_shop INT UNSIGNED NOT NULL,
            id_customer INT UNSIGNED NOT NULL,
            destination CHAR(64) NOT NULL,
            INDEX customer_shop (id_customer, id_shop, destination)
        ) ENGINE=InnoDB');
    }

    private function removeRefunds()
    {
        return Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'hardal_refund`');
    }

    public function hookActionObjectOrderSlipAddAfter($params)
    {
        // Never send the employee's browser identity with a refund.
        try {
            $slip = $params['object'] ?? null;
            if (!$this->isLoaded($slip) || empty($slip->id_order)) {
                return;
            }
            $order = new Order((int) $slip->id_order);
            if (!$this->isLoaded($order) || empty($order->id_customer) || empty($order->id_shop)) {
                return;
            }
            $customer = new Customer((int) $order->id_customer);
            if (!empty($customer->is_guest)) {
                return;
            }
            $destination = $this->refundDestination((int) $order->id_shop);
            if (!$destination) {
                return;
            }
            Db::getInstance()->execute('INSERT IGNORE INTO `' . _DB_PREFIX_ . 'hardal_refund`
                (id_order_slip, id_shop, id_customer, destination) VALUES ('
                . (int) $slip->id . ',' . (int) $order->id_shop . ',' . (int) $order->id_customer . ",'" . $destination . "')");
        } catch (Throwable $error) {
            // Analytics must never interrupt a credit slip.
        }
    }

    private function refundDestination($idShop)
    {
        $tenant = Configuration::get(self::KEY_TENANT, null, null, $idShop);
        $source = Configuration::get(self::KEY_SOURCE, null, null, $idShop);
        if (!$this->validator->normalizeId($tenant)['ok'] || !$this->validator->normalizeId($source)['ok']) {
            return null;
        }

        return hash('sha256', $tenant . ':' . $source);
    }

    public function consumeRefunds()
    {
        $customer = $this->context->customer ?? null;
        if (!$this->shouldOutput() || !$customer || !$customer->isLogged() || empty($customer->id)) {
            return [];
        }
        $db = Db::getInstance();
        $where = 'id_customer = ' . (int) $customer->id . ' AND id_shop = ' . (int) $this->context->shop->id;
        $where .= " AND destination = '" . $this->refundDestination((int) $this->context->shop->id) . "'";
        $table = '`' . _DB_PREFIX_ . 'hardal_refund`';
        $rows = $db->executeS('SELECT id_order_slip FROM ' . $table . ' WHERE ' . $where . ' ORDER BY id_order_slip LIMIT 10');
        $events = [];
        foreach ($rows ?: [] as $row) {
            $id = (int) $row['id_order_slip'];
            $slip = new OrderSlip($id);
            if (!$this->isLoaded($slip)) {
                continue;
            }
            $order = new Order((int) $slip->id_order);
            if (!$this->isLoaded($order) || (int) $order->id_customer !== (int) $customer->id
                || (int) $order->id_shop !== (int) $this->context->shop->id) {
                continue;
            }
            $currency = new Currency((int) $order->id_currency);
            if (!$this->isLoaded($currency)) {
                continue;
            }
            $payload = $this->builder($currency)->refund($order->reference, $currency->iso_code, $slip->total_products_tax_excl);
            if ($db->execute('DELETE FROM ' . $table . ' WHERE ' . $where . ' AND id_order_slip = ' . $id)
                && $db->Affected_Rows() && $payload) {
                $events[] = $payload;
            }
        }

        return $events;
    }
}
