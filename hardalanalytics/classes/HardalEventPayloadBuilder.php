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
 * Commerce `value` is the sum of item line totals and never includes shipping
 * or tax. Purchase reports those amounts in their own fields.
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
        unset($row['index']);
        $currency = $this->currency($currency);
        $item = $this->catalog->item($row, 1);
        if ($currency === '' || $item === null) {
            return null;
        }
        $item['quantity'] = 1;
        unset($item['index']);

        return $this->commerce($currency, [$item]);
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
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function selectItem($listId, $listName, array $rows)
    {
        return $this->viewItemList($listId, $listName, $rows);
    }

    /**
     * @return array<string, string>|null
     */
    public function search($term)
    {
        $term = trim((string) $term);
        if ($term === '') {
            return null;
        }

        return ['search_term' => $term];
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
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public function removeFromCart($currency, array $row, $quantity)
    {
        return $this->lineEvent($currency, $row, (int) $quantity);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function viewCart($currency, array $rows)
    {
        return $this->basket($currency, $rows, []);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function beginCheckout($currency, array $rows, $coupon = null, $discount = 0, $productsTotal = null, array $rules = [])
    {
        return $this->basket($currency, $rows, ['coupon' => $coupon, 'discount' => $discount, 'products' => $productsTotal, 'rules' => $rules]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function addShippingInfo($currency, array $rows, $shippingTier, $coupon = null)
    {
        $shippingTier = trim((string) $shippingTier);
        if ($shippingTier === '') {
            return null;
        }

        return $this->basket($currency, $rows, [
            'coupon' => $coupon,
            'shipping_tier' => $shippingTier,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    public function addPaymentInfo($currency, array $rows, $paymentType, $coupon = null)
    {
        $paymentType = trim((string) $paymentType);
        if ($paymentType === '') {
            return null;
        }

        return $this->basket($currency, $rows, [
            'coupon' => $coupon,
            'payment_type' => $paymentType,
        ]);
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
        $built = $this->basket($currency, $rows, $totals);
        if ($transactionId === '' || $built === null) {
            return null;
        }

        $coupon = $this->coupon(isset($totals['coupon']) ? $totals['coupon'] : null);
        $payload = [
            'transaction_id' => $transactionId,
            'value' => $built['value'],
            'currency' => $built['currency'],
            'tax' => $this->money(isset($totals['tax']) ? $totals['tax'] : 0),
            'shipping' => $this->money(isset($totals['shipping']) ? $totals['shipping'] : 0),
        ];
        if ($coupon !== '') {
            $payload['coupon'] = $coupon;
        }
        $payload['items'] = $built['items'];

        return $payload;
    }

    /**
     * @return array<string, string>|null
     */
    public function login()
    {
        return ['method' => 'PrestaShop'];
    }

    /**
     * @return array<string, string>|null
     */
    public function signUp()
    {
        return ['method' => 'PrestaShop'];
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
        // With ROUND_TOTAL, PrestaShop stores fractional line amounts.
        // Round cumulative amounts only if they reconcile to the recorded basket.
        $totals = array_column($rows, 'total_price_tax_excl');
        if (isset($extra['products']) && count(array_filter($totals, 'is_numeric')) === count($rows)
            && $this->money(array_sum($totals)) === $this->money($extra['products'])) {
            $sum = 0;
            foreach ($rows as $index => $row) {
                $prior = $this->money($sum);
                $sum += $row['total_price_tax_excl'];
                $rows[$index]['total_price_tax_excl'] = $this->money($sum) - $prior;
            }
        }
        $discount = $this->money($extra['discount'] ?? 0);
        $items = $discount > 0 && !empty($extra['rules'])
            ? $this->discountedLines($rows, $extra['rules'], $discount)
            : $this->items($rows, false, null);
        if ($currency === '' || $items === []) {
            return null;
        }

        if ($discount > 0) {
            $items = $this->allocateDiscount($items, $discount);
        }
        $payload = $this->commerce($currency, $items);
        $coupon = $this->coupon(isset($extra['coupon']) ? $extra['coupon'] : null);
        $ordered = [
            'currency' => $payload['currency'],
            'value' => $payload['value'],
        ];
        if ($coupon !== '') {
            $ordered['coupon'] = $coupon;
        }
        if (!empty($extra['shipping_tier'])) {
            $ordered['shipping_tier'] = (string) $extra['shipping_tier'];
        }
        if (!empty($extra['payment_type'])) {
            $ordered['payment_type'] = (string) $extra['payment_type'];
        }
        $ordered['items'] = $payload['items'];

        return $ordered;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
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
                if (is_numeric($row['total_price_tax_excl'] ?? null) && $row['total_price_tax_excl'] >= 0) {
                    $scale = $this->catalog->scale();
                    $total = (int) round($row['total_price_tax_excl'] * $scale);
                    $qty = $item['quantity'];
                    $remainder = $total % $qty;
                    foreach ([$qty - $remainder, $remainder] as $offset => $count) {
                        if (!$count) {
                            continue;
                        }
                        $part = $item;
                        $part['price'] = (intdiv($total, $qty) + $offset) / $scale;
                        $part['quantity'] = $count;
                        $discount = $this->catalog->discount($row, $part['price']);
                        unset($part['discount']);
                        if ($discount !== null) {
                            $part['discount'] = $discount;
                        }
                        $items[] = $part;
                    }
                    continue;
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

    /**
     * @param mixed $coupon
     */
    private function coupon($coupon)
    {
        return trim((string) $coupon);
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

    public function refund($reference, $currency, $amount)
    {
        $iso = $this->currency($currency);
        $value = $this->money($amount);
        if (!$iso || !trim((string) $reference) || $value <= 0) {
            return null;
        }

        return ['transaction_id' => trim((string) $reference), 'currency' => $iso, 'value' => $value];
    }

    private function discountedLines(array $rows, array $rules, &$remaining)
    {
        $lines = [];
        foreach ($rows as $index => $row) {
            $lines[$index] = $this->items([$row], false, null);
        }
        foreach ($rules as $rule) {
            $gift = (int) ($rule['gift_product'] ?? 0);
            $target = (int) ($rule['reduction_product'] ?? 0);
            $amount = min($remaining, $this->money($rule['value_tax_exc'] ?? $rule['value_tax_excl'] ?? 0));
            // Combined rules do not expose a separate merchandise amount.
            if ($amount <= 0 || !empty($rule['free_shipping']) || (!$gift && $target <= 0)
                || ($gift && ($target || (float) ($rule['reduction_amount'] ?? 0) > 0 || (float) ($rule['reduction_percent'] ?? 0) > 0))) {
                continue;
            }
            $eligible = [];
            $gross = 0;
            foreach ($rows as $index => $row) {
                if ((int) ($row['id_product'] ?? 0) !== ($gift ?: $target)
                    || ($gift && $this->catalog->attributeId($row) !== (int) ($rule['gift_product_attribute'] ?? 0))) {
                    continue;
                }
                foreach ($lines[$index] as $key => $item) {
                    if ($gift && $item['price'] <= 0) {
                        continue;
                    }
                    if ($gift) {
                        $item['quantity'] = 1;
                        if (--$lines[$index][$key]['quantity'] === 0) {
                            unset($lines[$index][$key]);
                        }
                    }
                    $gross += $item['price'] * $item['quantity'];
                    $item['line'] = $index;
                    $eligible[] = $item;
                    if ($gift) {
                        break 2;
                    }
                }
                $lines[$index] = [];
            }
            $amount = min($amount, $this->money($gross));
            foreach (array_reverse($this->allocateDiscount($eligible, $amount)) as $item) {
                $index = $item['line'];
                unset($item['line']);
                array_unshift($lines[$index], $item);
            }
            $remaining = $this->money($remaining - $amount);
        }

        return array_merge([], ...array_values($lines));
    }

    // Allocate basket reductions in minor units. Split a line at most once
    // when one unit must absorb an extra cent to preserve the exact total.
    private function allocateDiscount(array $items, $amount)
    {
        $scale = $this->catalog->scale();
        $gross = 0;
        foreach ($items as $item) {
            $gross += (int) round($item['price'] * $scale) * $item['quantity'];
        }
        $remaining = min($gross, (int) round($amount * $scale));
        $result = [];
        foreach ($items as $item) {
            $qty = $item['quantity'];
            $line = (int) round($item['price'] * $scale) * $qty;
            $share = $gross ? (int) round($remaining * $line / $gross) : 0;
            $gross -= $line;
            $remaining -= $share;
            $extra = $share % $qty;
            foreach ([$qty - $extra, $extra] as $offset => $count) {
                if (!$count) {
                    continue;
                }
                $part = $item;
                $part['quantity'] = $count;
                $cut = (intdiv($share, $qty) + $offset) / $scale;
                $part['price'] = $this->money($item['price'] - $cut);
                if ($cut > 0) {
                    $part['discount'] = $this->money(($item['discount'] ?? 0) + $cut);
                }
                $result[] = $part;
            }
        }

        return $result;
    }
}
