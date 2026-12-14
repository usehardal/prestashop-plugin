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
 * Maps PrestaShop rows onto the Hardal Item Object.
 *
 * Price is the discounted unit amount without tax. Tax-inclusive fields are
 * never used as price. Optional fields are included only when they have a value.
 */
class HardalCatalogMapper
{
    private $precision;

    public function __construct($precision = 2)
    {
        $this->precision = max(0, min(6, (int) $precision));
    }

    public function scale()
    {
        return 10 ** $this->precision;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public function item(array $row, $quantityOverride = null)
    {
        $unit = $this->unitPriceExclTax($row);
        if ($unit === null || !is_finite($unit) || $unit < 0) {
            return null;
        }

        $quantity = $quantityOverride === null ? $this->quantity($row) : (int) $quantityOverride;
        if ($quantity < 1) {
            return null;
        }

        $itemId = $this->itemId($row);
        $name = trim((string) (isset($row['name']) ? $row['name'] : (isset($row['product_name']) ? $row['product_name'] : '')));
        if ($itemId === '' || $name === '') {
            return null;
        }

        $reference = $this->reference($row);
        $price = $this->money($unit);
        $item = [
            'item_id' => $itemId,
            'item_name' => $name,
            'item_brand' => $this->text(isset($row['manufacturer_name']) ? $row['manufacturer_name'] : (isset($row['brand']) ? $row['brand'] : '')),
            'item_category' => $this->text(isset($row['category_name']) ? $row['category_name'] : (isset($row['category']) ? $row['category'] : '')),
        ];

        $category2 = $this->text(isset($row['category2']) ? $row['category2'] : (isset($row['item_category2']) ? $row['item_category2'] : ''));
        $category3 = $this->text(isset($row['category3']) ? $row['category3'] : (isset($row['item_category3']) ? $row['item_category3'] : ''));
        if ($category2 !== '') {
            $item['item_category2'] = $category2;
        }
        if ($category3 !== '') {
            $item['item_category3'] = $category3;
        }

        $variant = $this->variantText(isset($row['variant']) ? $row['variant'] : (isset($row['attributes_small']) ? $row['attributes_small'] : (isset($row['attributes']) ? $row['attributes'] : '')));
        if ($variant !== '') {
            $item['item_variant'] = $variant;
        }
        if ($reference !== '') {
            $item['item_sku'] = $reference;
        }

        $url = $this->text(isset($row['url']) ? $row['url'] : (isset($row['item_url']) ? $row['item_url'] : (isset($row['canonical_url']) ? $row['canonical_url'] : '')));
        if ($url !== '' && (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0 || strpos($url, '/') === 0)) {
            $item['item_url'] = $url;
        }

        $item['price'] = $price;
        $discount = $this->discount($row, $price);
        if ($discount !== null) {
            $item['discount'] = $discount;
        }
        $item['quantity'] = $quantity;

        if (array_key_exists('index', $row) && is_numeric($row['index'])) {
            $item['index'] = (int) $row['index'];
        }

        return $item;
    }

    /**
     * Reference when it is non-empty, otherwise the combination id, otherwise the product id.
     *
     * @param array<string, mixed> $row
     */
    public function itemId(array $row)
    {
        $reference = $this->reference($row);
        if ($reference !== '') {
            return $reference;
        }

        $attribute = $this->attributeId($row);
        if ($attribute > 0) {
            return 'combination:' . $attribute;
        }

        if (isset($row['id_product']) && (string) $row['id_product'] !== '') {
            return 'product:' . $row['id_product'];
        }

        if (isset($row['product_id']) && (string) $row['product_id'] !== '') {
            return 'product:' . $row['product_id'];
        }

        return '';
    }

    /**
     * @param array<string, mixed> $row
     */
    public function reference(array $row)
    {
        return $this->text(isset($row['reference']) ? $row['reference'] : (isset($row['product_reference']) ? $row['product_reference'] : ''));
    }

    /**
     * @param array<string, mixed> $row
     */
    public function attributeId(array $row)
    {
        if (isset($row['id_product_attribute']) && is_numeric($row['id_product_attribute'])) {
            return (int) $row['id_product_attribute'];
        }
        if (isset($row['product_attribute_id']) && is_numeric($row['product_attribute_id'])) {
            return (int) $row['product_attribute_id'];
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return float|null
     */
    public function unitPriceExclTax(array $row)
    {
        foreach (['price_tax_excl', 'price_with_reduction_without_tax', 'unit_price_tax_excl'] as $key) {
            if (array_key_exists($key, $row)) {
                $value = $this->numeric($row[$key]);
                if ($value !== null) {
                    return $value;
                }
            }
        }

        $lineQuantity = 0;
        if (isset($row['product_quantity']) && is_numeric($row['product_quantity'])) {
            $lineQuantity = (int) $row['product_quantity'];
        } elseif (isset($row['quantity']) && is_numeric($row['quantity'])) {
            $lineQuantity = (int) $row['quantity'];
        }

        if ($lineQuantity > 0 && isset($row['total_price_tax_excl'])) {
            $total = $this->numeric($row['total_price_tax_excl']);
            if ($total !== null) {
                return $total / $lineQuantity;
            }
        }

        if (isset($row['price'], $row['price_wt'])) {
            return $this->numeric($row['price']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return float|null
     */
    public function discount(array $row, $price)
    {
        if (array_key_exists('discount', $row)) {
            $explicit = $this->numeric($row['discount']);
            if ($explicit !== null) {
                $explicit = $this->money($explicit);

                return $explicit > 0 ? $explicit : null;
            }
        }

        $regular = null;
        foreach (['regular_price_tax_excl', 'price_without_reduction_without_tax', 'original_price_tax_excl'] as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }
            $regular = $this->numeric($row[$key]);
            if ($regular !== null) {
                break;
            }
        }

        if ($regular === null) {
            return null;
        }

        $discount = $this->money($regular - (float) $price);

        return $discount > 0 ? $discount : null;
    }

    /**
     * @param mixed $value
     */
    public function variantText($value)
    {
        if (is_string($value)) {
            return $this->text($value);
        }
        if (!is_array($value)) {
            return '';
        }

        $parts = [];
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $entry = $this->text($entry);
                if ($entry !== '') {
                    $parts[] = $entry;
                }
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }
            $group = $this->text(isset($entry['group']) ? $entry['group'] : '');
            $name = $this->text(isset($entry['value']) ? $entry['value'] : (isset($entry['name']) ? $entry['name'] : ''));
            if ($group !== '' && $name !== '' && $group !== $name) {
                $parts[] = $group . ': ' . $name;
            } elseif ($name !== '') {
                $parts[] = $name;
            } elseif ($group !== '') {
                $parts[] = $group;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function quantity(array $row)
    {
        foreach (['quantity', 'cart_quantity', 'product_quantity'] as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) {
                return (int) $row[$key];
            }
        }

        return 1;
    }

    /**
     * @param mixed $value
     *
     * @return float|null
     */
    public function numeric($value)
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    public function text($value)
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        $value = trim((string) $value);

        return trim(preg_replace('/\s+/', ' ', $value));
    }

    public function money($amount)
    {
        return round((float) $amount, $this->precision);
    }
}
