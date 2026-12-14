<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalRefunds
{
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
            $owner = hash('sha256', (int) $order->id_shop . ':customer:' . (int) $order->id_customer);
            $this->insertDelivery($destination, $owner, 'refund', $slip->id, 0, (int) $slip->id);
        } catch (Throwable $error) {
            // Analytics must never interrupt a credit slip.
        }
    }

    private function refundDestination($idShop, &$legacy = null)
    {
        $group = (int) Shop::getGroupFromShop($idShop, true);
        $settings = [
            'tracking_domain' => Configuration::get(self::KEY_DOMAIN, null, $group, $idShop),
            'tenant_id' => Configuration::get(self::KEY_TENANT, null, $group, $idShop),
            'source_id' => Configuration::get(self::KEY_SOURCE, null, $group, $idShop),
        ];
        $legacy = hash('sha256', trim((string) $settings['tenant_id']) . ':' . trim((string) $settings['source_id']));
        $ready = $this->validator->ready($settings);

        return $ready['ok'] ? hash('sha256', $ready['settings']['tenant_id'] . ':' . $ready['settings']['source_id']) : null;
    }

    private function refundPayload($id)
    {
        $slip = new OrderSlip($id);
        if (!$this->isLoaded($slip) || !$this->context->customer->isLogged()) {
            return null;
        }
        $order = new Order((int) $slip->id_order);
        if (!$this->isLoaded($order) || (int) $order->id_customer !== (int) $this->context->customer->id
            || (int) $order->id_shop !== (int) $this->context->shop->id) {
            return null;
        }
        $currency = new Currency((int) $order->id_currency);
        if (!$this->isLoaded($currency)) {
            return null;
        }

        $amount = $slip->total_products_tax_excl ?? 0;
        if (!empty($slip->partial) || (float) $amount <= 0) {
            $amount = Db::getInstance()->getValue('SELECT SUM(amount_tax_excl) FROM `' . _DB_PREFIX_
                . 'order_slip_detail` WHERE id_order_slip = ' . (int) $slip->id, false);
        }

        return $this->builder($currency)->refund($order->reference, $currency->iso_code, (float) $amount);
    }
}
