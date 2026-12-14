<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Hardal Standard Event payloads.
 *
 * Commerce `value` uses the recorded merchandise subtotal and excludes shipping
 * and tax. Purchase reports those amounts in their own fields.
 */
class HardalEventPayloadBuilder
{
    /** @var HardalCatalogMapper */
    private $catalog;

    public function __construct(?HardalCatalogMapper $catalog = null)
    {
        $this->catalog = $catalog ?: new HardalCatalogMapper();
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public function viewItem($currency, array $row)
    {
        return $this->lineEvent($currency, $row, 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function viewItemList($listId, $listName, array $rows)
    {
        $items = $this->items($rows, true, 1);
        if ($items === []) {
            return null;
        }

        return [
            'item_list_id' => trim((string) $listId),
            'item_list_name' => trim((string) $listName),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public function addToCart($currency, array $row, $quantity)
    {
        return $this->lineEvent($currency, $row, (int) $quantity);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function beginCheckout($currency, array $rows, $coupon = null, $discount = 0, $productsTotal = null)
    {
        return $this->basket($currency, $rows, ['coupon' => $coupon, 'discount' => $discount, 'products' => $productsTotal]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $totals
     *
     * @return array<string, mixed>|null
     */
    public function purchase($transactionId, $currency, array $rows, array $totals = [])
    {
        $transactionId = trim((string) $transactionId);
        $payload = $this->basket($currency, $rows, $totals);
        if ($transactionId === '' || $payload === null) {
            return null;
        }

        $payload['transaction_id'] = $transactionId;
        $payload['tax'] = $this->money($totals['tax'] ?? 0);
        $payload['shipping'] = $this->money($totals['shipping'] ?? 0);
        foreach (['shipping_tier', 'payment_type'] as $field) {
            if (!empty($totals[$field])) {
                $payload[$field] = $totals[$field];
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function lineEvent($currency, array $row, $quantity)
    {
        unset($row['index']);
        $currency = $this->currency($currency);
        $item = $this->catalog->item($row, $quantity);
        if ($currency === '' || $item === null) {
            return null;
        }
        unset($item['index']);

        return $this->commerce($currency, [$item]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>|null
     */
    private function basket($currency, array $rows, array $extra)
    {
        $currency = $this->currency($currency);
        $items = $this->items($rows, false, null);
        if ($currency === '' || $items === []) {
            return null;
        }

        $payload = $this->commerce($currency, $items);
        $products = $extra['products'] ?? $payload['value'];
        $payload['value'] = $this->money(max(0, $products - ($extra['discount'] ?? 0)));
        $coupon = trim((string) ($extra['coupon'] ?? ''));
        if ($coupon !== '') {
            $payload['coupon'] = $coupon;
        }

        return $payload;
    }

    private function items(array $rows, $withIndex, $quantityOverride)
    {
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!$withIndex) {
                unset($row['index']);
            } elseif (!array_key_exists('index', $row)) {
                $row['index'] = count($items);
            }
            $item = $this->catalog->item($row, $quantityOverride);
            if ($item === null) {
                continue;
            }
            if (!$withIndex) {
                unset($item['index']);
                if (isset($row['cart_key'])) {
                    $item['cart_key'] = $row['cart_key'];
                }
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    private function commerce($currency, array $items)
    {
        $value = 0.0;
        foreach ($items as $item) {
            $value += $this->money($item['price'] * $item['quantity']);
        }

        return [
            'currency' => $currency,
            'value' => $this->money($value),
            'items' => $items,
        ];
    }

    private function currency($currency)
    {
        $currency = strtoupper(trim((string) $currency));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return '';
        }

        return $currency;
    }

    private function money($amount)
    {
        return $this->catalog->money($amount);
    }
}
