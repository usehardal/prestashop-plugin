<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalProducts
{
    public function pricesVisible()
    {
        return Configuration::showPrices()
            && (!Configuration::isCatalogMode() || Configuration::get('PS_CATALOG_MODE_WITH_PRICES'));
    }

    public function buildListedProducts($listId, $listName, $encodedPairs, &$productKeys = null)
    {
        if (!$this->shouldOutput()) {
            return null;
        }

        $rows = [];
        $productKeys = [];
        foreach ($this->parseProductPairs($encodedPairs) as $index => $pair) {
            $attribute = $this->resolveAttribute($pair[0], $pair[1], '');
            $row = $this->productRow($pair[0], $attribute, 1);
            if ($row !== null) {
                $row['index'] = $index;
                $rows[] = $row;
                $productKeys[] = $pair[0] . ':' . $pair[1];
            }
        }

        return $this->builder()->viewItemList($listId, $listName, $rows);
    }

    public function buildAddToCartPayload($idProduct, $idProductAttribute, $quantity, $priceQuantity = 0, $customization = 0)
    {
        if (!$this->shouldOutput()) {
            return null;
        }

        $row = $this->productRow((int) $idProduct, (int) $idProductAttribute, (int) ($priceQuantity ?: $quantity));
        if ($row === null) {
            return null;
        }

        if ($customization) {
            $line = $this->customizedLine($idProduct, $idProductAttribute, $customization);
            if (!$line || (isset($line['show_price']) && !$line['show_price']) || $this->cartUnitPriceExclTax($line) === null) {
                return null;
            }
            $row['price_tax_excl'] = $this->cartUnitPriceExclTax($line);
            $row['regular_price_tax_excl'] = $line['price_without_reduction_without_tax'] ?? null;
        }

        return $this->builder()->addToCart($this->currencyIso(), $row, (int) $quantity);
    }

    private function visibleProduct($idProduct, $idProductAttribute, &$reference)
    {
        $idProduct = (int) $idProduct;
        $idProductAttribute = (int) $idProductAttribute;
        if (!$this->pricesVisible() || $idProduct < 1 || !class_exists('Product')) {
            return null;
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $product = new Product($idProduct, false, $langId);
        if (!$this->isLoaded($product) || (isset($product->active) && !$product->active)
            || (isset($product->show_price) && !$product->show_price)
            || (method_exists($product, 'isAssociatedToShop') && !$product->isAssociatedToShop())
            || (method_exists($product, 'checkAccess') && !$product->checkAccess((int) ($this->context->customer->id ?? 0)))) {
            return null;
        }

        $reference = trim((string) (isset($product->reference) ? $product->reference : ''));
        if ($idProductAttribute > 0 && class_exists('Combination')) {
            $combination = new Combination($idProductAttribute);
            if (!$this->isLoaded($combination)
                || (isset($combination->id_product) && (int) $combination->id_product !== $idProduct)
                || (method_exists($combination, 'isAssociatedToShop') && !$combination->isAssociatedToShop())) {
                return null;
            }
            $combinationReference = trim((string) (isset($combination->reference) ? $combination->reference : ''));
            if ($combinationReference !== '') {
                $reference = $combinationReference;
            }
        }

        return $product;
    }

    private function productRow($idProduct, $idProductAttribute, $quantity)
    {
        $product = $this->visibleProduct($idProduct, $idProductAttribute, $reference);
        if (!$product || $quantity < 1 || !method_exists('Product', 'getPriceStatic')) {
            return null;
        }

        $cartId = $this->currentCart()->id ?? null;
        $price = Product::getPriceStatic(
            $idProduct,
            false,
            $idProductAttribute > 0 ? $idProductAttribute : null,
            6,
            null,
            false,
            true,
            $quantity,
            false,
            null,
            $cartId
        );
        if (!is_numeric($price)) {
            return null;
        }

        $regular = Product::getPriceStatic(
            $idProduct,
            false,
            $idProductAttribute > 0 ? $idProductAttribute : null,
            6,
            null,
            false,
            false,
            $quantity,
            false,
            null,
            $cartId
        );
        $category = $this->categoryName($product);
        $brand = $this->brandName($product);
        $extra = $this->extraCategoryNames($product, (int) (isset($product->id_category_default) ? $product->id_category_default : 0));

        $row = [
            'id_product' => $idProduct,
            'id_product_attribute' => $idProductAttribute,
            'reference' => $reference,
            'name' => $this->localizedName(isset($product->name) ? $product->name : ''),
            'price_tax_excl' => (float) $price,
            'quantity' => $quantity,
            'category_name' => $category,
            'category2' => $extra[0],
            'category3' => $extra[1],
            'manufacturer_name' => $brand,
            'variant' => $this->variantFor($idProduct, $idProductAttribute),
            'url' => $this->productUrl($idProduct, $idProductAttribute),
        ];
        if (is_numeric($regular)) {
            $row['regular_price_tax_excl'] = (float) $regular;
        }

        return $row;
    }

    private function visibleCategory($category)
    {
        return $this->isLoaded($category) && $category->active && $category->isAssociatedToShop()
            && $category->checkAccess((int) ($this->context->customer->id ?? 0));
    }

    private function categoryName($product)
    {
        if (!isset($product->id_category_default) || !(int) $product->id_category_default || !class_exists('Category')) {
            return '';
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $category = new Category((int) $product->id_category_default, $langId);
        if (!$this->visibleCategory($category)) {
            return '';
        }

        return $this->localizedName(isset($category->name) ? $category->name : '');
    }

    private function brandName($product)
    {
        if (!isset($product->id_manufacturer) || !(int) $product->id_manufacturer || !class_exists('Manufacturer')) {
            return '';
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $manufacturer = new Manufacturer((int) $product->id_manufacturer, $langId);
        if (!$this->isLoaded($manufacturer)) {
            return '';
        }

        return $this->localizedName(isset($manufacturer->name) ? $manufacturer->name : '');
    }

    private function enrichCatalog($idProduct, $reference, $category, $brand)
    {
        if ($idProduct < 1 || !class_exists('Product')) {
            return [
                'reference' => $reference,
                'category' => $category,
                'brand' => $brand,
            ];
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $product = new Product((int) $idProduct, false, $langId);
        if (!$this->isLoaded($product)) {
            return [
                'reference' => $reference,
                'category' => $category,
                'brand' => $brand,
            ];
        }

        if ($reference === '') {
            $reference = trim((string) (isset($product->reference) ? $product->reference : ''));
        }
        if ($category === '') {
            $category = $this->categoryName($product);
        }
        if ($brand === '') {
            $brand = $this->brandName($product);
        }

        return [
            'name' => $this->localizedName($product->name ?? ''),
            'reference' => $reference,
            'category' => $category,
            'brand' => $brand,
        ];
    }

    private function localizedName($name)
    {
        if (is_array($name)) {
            $langId = isset($this->context->language->id) ? (int) $this->context->language->id : 0;
            if ($langId && isset($name[$langId])) {
                $name = $name[$langId];
            } else {
                $name = reset($name);
            }
        }

        return trim((string) $name);
    }

    private function extraCategoryNames($product, $defaultId)
    {
        $ids = (is_object($product) && method_exists($product, 'getCategories')) ? $product->getCategories() : [];
        if (!is_array($ids)) {
            return ['', ''];
        }
        $names = [];
        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id < 1 || $id === (int) $defaultId || !class_exists('Category')) {
                continue;
            }
            $category = new Category($id, $langId);
            if (!$this->visibleCategory($category)) {
                continue;
            }
            $name = $this->localizedName(isset($category->name) ? $category->name : '');
            if ($name !== '') {
                $names[] = $name;
            }
            if (count($names) === 2) {
                break;
            }
        }

        return [
            isset($names[0]) ? $names[0] : '',
            isset($names[1]) ? $names[1] : '',
        ];
    }

    private function variantFor($idProduct, $idProductAttribute)
    {
        $idProductAttribute = (int) $idProductAttribute;
        if ($idProductAttribute < 1 || !class_exists('Product') || !method_exists('Product', 'getAttributesParams')) {
            return '';
        }
        $params = Product::getAttributesParams((int) $idProduct, $idProductAttribute);
        if (!is_array($params)) {
            return '';
        }

        return (new HardalCatalogMapper())->variantText($params);
    }

    private function productUrl($idProduct, $idProductAttribute)
    {
        $idProduct = (int) $idProduct;
        if ($idProduct < 1) {
            return '';
        }
        $link = isset($this->context->link) ? $this->context->link : null;
        if (!is_object($link) || !method_exists($link, 'getProductLink')) {
            return '';
        }
        $url = $link->getProductLink(
            $idProduct,
            null,
            null,
            null,
            isset($this->context->language->id) ? (int) $this->context->language->id : null,
            null,
            (int) $idProductAttribute > 0 ? (int) $idProductAttribute : null
        );

        if (!is_string($url)) {
            return '';
        }
        // Keep routing identifiers on shops without friendly URLs.
        $base = preg_split('/[?#]/', $url, 2)[0];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $route = [];
        foreach (['id_product', 'id_product_attribute'] as $field) {
            if (isset($query[$field]) && is_numeric($query[$field])) {
                $route[$field] = (int) $query[$field];
            }
        }
        if (($query['controller'] ?? '') === 'product') {
            $route['controller'] = 'product';
        }

        return $base . ($route ? '?' . http_build_query($route) : '');
    }

    private function parseProductPairs($encoded)
    {
        $pairs = [];
        foreach (explode(',', substr((string) $encoded, 0, 2048)) as $part) {
            $part = trim($part);
            if ($part === '' || !preg_match('/^(\d+)[:-](\d+)$/', $part, $matches)) {
                continue;
            }
            $pairs[] = [(int) $matches[1], (int) $matches[2]];
            if (count($pairs) >= self::LIST_LIMIT) {
                break;
            }
        }

        return $pairs;
    }

    public function resolveAttribute($product, $attribute, $groups)
    {
        if ($product < 1 || $attribute < 0) {
            return null;
        }
        if ($groups !== '') {
            if (!preg_match('/^[1-9][0-9]*(,[1-9][0-9]*){0,31}$/D', $groups)) {
                return null;
            }
            $id = Product::getIdProductAttributeByIdAttributes($product, array_map('intval', explode(',', $groups)));

            return $id ? (int) $id : null;
        }

        return $attribute ?: (int) Product::getDefaultAttribute($product);
    }
}
