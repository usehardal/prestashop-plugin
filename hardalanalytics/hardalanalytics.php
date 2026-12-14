<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * Injects the Hardal tracker and sends Hardal standard commerce and account
 * events. Identify runs only after consent is granted, and customer traits are
 * never written into the page HTML.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/HardalSettingsValidator.php';
require_once dirname(__FILE__) . '/classes/HardalScriptTagBuilder.php';
require_once dirname(__FILE__) . '/classes/HardalCatalogMapper.php';
require_once dirname(__FILE__) . '/classes/HardalEventPayloadBuilder.php';
require_once dirname(__FILE__) . '/classes/HardalPurchaseDeduplicator.php';

class Hardalanalytics extends Module
{
    public const KEY_DOMAIN = 'HARDALANALYTICS_TRACKING_DOMAIN';
    public const KEY_TENANT = 'HARDALANALYTICS_TENANT_ID';
    public const KEY_SOURCE = 'HARDALANALYTICS_SOURCE_ID';
    public const KEY_AUTO = 'HARDALANALYTICS_AUTO_TRACK';
    public const KEY_SPA = 'HARDALANALYTICS_SPA';
    public const KEY_IDENTIFY = 'HARDALANALYTICS_IDENTIFY';
    public const PURCHASE_COOKIE = 'hardalanalytics_purchases';
    public const PURCHASE_SESSION = 'hardalanalytics_purchases';
    public const AUTH_COOKIE = 'hardalanalytics_auth_event';

    /** @var HardalSettingsValidator */
    private $validator;

    /** @var HardalScriptTagBuilder */
    private $scriptTag;

    /** @var HardalEventPayloadBuilder */
    private $events;

    /** @var HardalPurchaseDeduplicator */
    private $purchases;

    /** @var bool */
    private $headerSent = false;

    private const LISTING_PAGES = ['category', 'search', 'manufacturer', 'supplier', 'new-products', 'best-sales', 'prices-drop'];

    private ?array $pendingListingSettings = null;

    public function __construct()
    {
        $this->name = 'hardalanalytics';
        $this->tab = 'analytics_stats';
        $this->version = '1.0.1';
        $this->author = 'Hardal';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = [
            'min' => '8.0.0',
            'max' => '9.99.99',
        ];

        parent::__construct();

        if (!isset($this->context) && class_exists('Context')) {
            $this->context = Context::getContext();
        }

        $this->displayName = $this->l('Hardal Analytics');
        $this->description = $this->l('Adds the Hardal tracker and sends standard commerce and account events.');
        $this->confirmUninstall = $this->l('This removes the Hardal tracker and deletes the saved tracking domain, tenant ID, and source ID.');

        $this->validator = new HardalSettingsValidator();
        $this->scriptTag = new HardalScriptTagBuilder($this->validator);
        $this->events = new HardalEventPayloadBuilder();
        $this->purchases = new HardalPurchaseDeduplicator();
    }

    /**
     * @return string[]
     */
    public static function configurationKeys()
    {
        return [
            self::KEY_DOMAIN,
            self::KEY_TENANT,
            self::KEY_SOURCE,
            self::KEY_AUTO,
            self::KEY_SPA,
            self::KEY_IDENTIFY,
        ];
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('displayHeader')
            && $this->registerHook('displayBeforeBodyClosingTag')
            && $this->registerHook('displayOrderConfirmation')
            && $this->registerHook('actionAuthentication')
            && $this->registerHook('actionCustomerAccountAdd')
            && Configuration::updateValue(self::KEY_DOMAIN, '')
            && Configuration::updateValue(self::KEY_TENANT, '')
            && Configuration::updateValue(self::KEY_SOURCE, '')
            && Configuration::updateValue(self::KEY_AUTO, 1)
            && Configuration::updateValue(self::KEY_SPA, 1)
            && Configuration::updateValue(self::KEY_IDENTIFY, 1);
    }

    public function uninstall()
    {
        $deleted = true;
        foreach (self::configurationKeys() as $key) {
            if (!Configuration::deleteByName($key)) {
                $deleted = false;
            }
        }

        return $deleted && parent::uninstall();
    }

    public function getContent()
    {
        $html = '';

        if (Tools::isSubmit('submitHardalanalytics')) {
            $result = $this->validator->validate([
                'tracking_domain' => (string) Tools::getValue(self::KEY_DOMAIN, ''),
                'tenant_id' => (string) Tools::getValue(self::KEY_TENANT, ''),
                'source_id' => (string) Tools::getValue(self::KEY_SOURCE, ''),
                'auto_track' => Tools::getValue(self::KEY_AUTO),
                'spa' => Tools::getValue(self::KEY_SPA),
            ]);

            if ($result['valid']) {
                $result['settings']['identify'] = $this->validator->submittedSwitch(Tools::getValue(self::KEY_IDENTIFY));
                $this->persistSettings($result['settings']);
                $html .= $this->displayConfirmation($this->l('Settings saved.'));
            } else {
                $messages = [];
                foreach ($result['errors'] as $code) {
                    $messages[] = htmlspecialchars($this->translateError($code), ENT_QUOTES, 'UTF-8');
                }
                $html .= $this->displayError(implode('<br>', $messages));
            }
        }

        return $html . $this->renderForm();
    }

    public function hookDisplayHeader($params)
    {
        if ($this->headerSent || !$this->shouldOutput()) {
            return '';
        }

        $ready = $this->validator->ready($this->readSettings());
        if (!$ready['ok']) {
            return '';
        }

        $tag = $this->scriptTag->renderIfReady($ready['settings']);
        if ($tag === '') {
            return '';
        }

        $this->headerSent = true;
        // Product search runs after displayHeader. Emit the single config once its rows exist.
        $config = '';
        if (in_array($this->pageName(), self::LISTING_PAGES, true)) {
            $this->pendingListingSettings = $ready['settings'];
        } else {
            $config = $this->renderConfig($ready['settings']);
        }
        $scriptUrl = $this->scriptTag->escape($this->eventsScriptUrl());

        return $tag . $config . '<script src="' . $scriptUrl . '"></script>';
    }

    public function hookDisplayBeforeBodyClosingTag($params)
    {
        if ($this->pendingListingSettings === null || !$this->shouldOutput()) {
            return '';
        }

        $settings = $this->pendingListingSettings;
        $this->pendingListingSettings = null;

        return $this->renderConfig($settings);
    }

    private function renderConfig(array $settings)
    {
        $json = $this->jsonForScript($this->pageConfig($settings));

        return $json === '' ? '' : '<script type="application/json" id="hardalanalytics-config">' . $json . '</script>';
    }

    public function hookDisplayOrderConfirmation($params)
    {
        $order = $this->orderFromHook($params);

        return $this->renderOrderConfirmation($order);
    }

    public function hookActionAuthentication($params)
    {
        $this->rememberAuthEvent('login');
    }

    public function hookActionCustomerAccountAdd($params)
    {
        $this->rememberAuthEvent('sign_up');
    }

    /**
     * One-time login or sign_up flag. Registration wins when both hooks run.
     *
     * @return string|null
     */
    public function consumeAuthEvent()
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!is_object($cookie) || !isset($cookie->{self::AUTH_COOKIE})) {
            return null;
        }
        $event = (string) $cookie->{self::AUTH_COOKIE};
        $cookie->{self::AUTH_COOKIE} = '';
        if (method_exists($cookie, 'write')) {
            $cookie->write();
        }
        if ($event !== 'login' && $event !== 'sign_up') {
            return null;
        }

        return $event;
    }

    /**
     * Logged-in identity for the uncached endpoint. Guests get null, and this
     * is never embedded in the storefront HTML.
     *
     * @return array{userId: string, traits: array<string, string>}|null
     */
    public function buildIdentity()
    {
        if (!$this->shouldOutput() || !$this->identifyEnabled()) {
            return null;
        }

        $customer = isset($this->context->customer) ? $this->context->customer : null;
        if (!is_object($customer) || !method_exists($customer, 'isLogged') || !$customer->isLogged()) {
            return null;
        }

        $userId = trim((string) (isset($customer->id) ? $customer->id : ''));
        if ($userId === '' || $userId === '0') {
            return null;
        }

        $traits = [];
        $this->putTrait($traits, 'email', isset($customer->email) ? $customer->email : '');
        $this->putTrait($traits, 'firstName', isset($customer->firstname) ? $customer->firstname : '');
        $this->putTrait($traits, 'lastName', isset($customer->lastname) ? $customer->lastname : '');

        $address = $this->customerAddress($customer);
        if (is_object($address)) {
            $phone = '';
            if (!empty($address->phone)) {
                $phone = $address->phone;
            } elseif (!empty($address->phone_mobile)) {
                $phone = $address->phone_mobile;
            }
            $this->putTrait($traits, 'phone', $phone);
            $this->putTrait($traits, 'city', isset($address->city) ? $address->city : '');
            $this->putTrait($traits, 'zip', isset($address->postcode) ? $address->postcode : '');
            $this->putTrait($traits, 'state', $this->stateName($address));
            $this->putTrait($traits, 'country', $this->countryName($address));
        }

        return [
            'userId' => $userId,
            'traits' => $traits,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buildCartSnapshot()
    {
        if (!$this->shouldOutput()) {
            return null;
        }

        return $this->events->beginCheckout(
            $this->currencyIso(),
            $this->rowsFromCart(),
            $this->couponFromCart(isset($this->context->cart) ? $this->context->cart : null)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buildListedProducts($listId, $listName, $encodedPairs, &$productKeys = null)
    {
        if (!$this->shouldOutput()) {
            return null;
        }

        $rows = [];
        $productKeys = [];
        foreach ($this->parseProductPairs($encodedPairs) as $pair) {
            $row = $this->productRow($pair[0], $pair[1], 1);
            if ($row !== null) {
                $rows[] = $row;
                $productKeys[] = $pair[0] . ':' . $pair[1];
            }
        }

        return $this->events->viewItemList($listId, $listName, $rows);
    }

    /**
     * Tax-excluded add_to_cart payload for the storefront snapshot controller.
     *
     * @return array<string, mixed>|null
     */
    public function buildAddToCartPayload($idProduct, $idProductAttribute, $quantity)
    {
        if (!$this->shouldOutput()) {
            return null;
        }

        $row = $this->productRow((int) $idProduct, (int) $idProductAttribute, (int) $quantity);
        if ($row === null) {
            return null;
        }

        return $this->events->addToCart($this->currencyIso(), $row, (int) $quantity);
    }

    /**
     * @param object|null $order
     */
    public function renderOrderConfirmation($order)
    {
        if (!$this->shouldOutput() || !is_object($order)) {
            return '';
        }

        $reference = trim((string) (isset($order->reference) ? $order->reference : ''));
        if ($reference === '' || $this->purchaseAlreadyRecorded($reference)) {
            return '';
        }

        $rows = $this->rowsFromOrder($order);
        $currency = !empty($order->id_currency) ? new Currency((int) $order->id_currency) : null;
        $iso = $this->isLoaded($currency) ? strtoupper(trim((string) $currency->iso_code)) : '';
        $payload = $this->events->purchase($reference, $iso ?: $this->currencyIso(), $rows, $this->orderTotals($order));
        if ($payload === null) {
            return '';
        }

        $json = $this->jsonForScript($payload);
        if ($json === '') {
            return '';
        }

        $this->recordPurchase($reference);

        return '<script>if(window.HardalPrestashop&&typeof window.HardalPrestashop.trackPurchase==="function"){window.HardalPrestashop.trackPurchase(' . $json . ');}</script>';
    }

    /**
     * @param array<string, mixed> $settings normalized settings
     *
     * @return array<string, mixed>
     */
    private function pageConfig(array $settings)
    {
        $events = [];
        $page = $this->pageName();
        $currency = $this->currencyIso();
        $list = null;

        if ($page === 'product') {
            $idProduct = (int) Tools::getValue('id_product');
            $idAttribute = (int) Tools::getValue('id_product_attribute');
            if ($idAttribute === 0 && $idProduct > 0) {
                $idAttribute = (int) Product::getDefaultAttribute($idProduct);
            }
            $row = $this->productRow($idProduct, $idAttribute, 1);
            $payload = $row === null ? null : $this->events->viewItem($currency, $row);
            if ($payload !== null) {
                $events[] = ['name' => 'view_item', 'payload' => $payload];
            }
        } elseif ($page === 'cart') {
            $payload = $this->events->viewCart($currency, $this->rowsFromCart());
            if ($payload !== null) {
                $events[] = ['name' => 'view_cart', 'payload' => $payload];
            }
        } elseif ($page === 'order') {
            $payload = $this->events->beginCheckout(
                $currency,
                $this->rowsFromCart(),
                $this->couponFromCart(isset($this->context->cart) ? $this->context->cart : null)
            );
            if ($payload !== null) {
                $events[] = ['name' => 'begin_checkout', 'payload' => $payload];
            }
        } elseif (in_array($page, self::LISTING_PAGES, true)) {
            $list = $this->appendListingEvents($page, $events);
        }

        $identify = $this->identifyEnabled($settings);

        return [
            'ready' => true,
            'currency' => $currency,
            'snapshotUrl' => $this->snapshotUrl(),
            'identityUrl' => $identify ? $this->moduleUrl('identity') : '',
            'authUrl' => $this->moduleUrl('authevent'),
            'identify' => $identify,
            'list' => $list,
            'events' => $events,
            'autoTrack' => (bool) $settings['auto_track'],
            'spa' => (bool) $settings['spa'],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $events
     *
     * @return array<string, mixed>|null
     */
    private function appendListingEvents($page, array &$events)
    {
        $listing = $this->smartyListing();
        $meta = $this->listMeta($page, $listing);
        $products = $this->listingArray($listing['products'] ?? []);
        $rows = [];
        $map = [];
        foreach ($products as $product) {
            $product = $this->listingArray($product, ['id_product', 'id_product_attribute']);
            $idProduct = (int) (isset($product['id_product']) ? $product['id_product'] : 0);
            $idAttribute = (int) (isset($product['id_product_attribute']) ? $product['id_product_attribute'] : 0);
            $row = $this->productRow($idProduct, $idAttribute, 1);
            if ($row === null) {
                continue;
            }
            $row['index'] = count($rows);
            $rows[] = $row;
            $map[$idProduct . ':' . $idAttribute] = $row['index'];
            if (count($rows) >= 48) {
                break;
            }
        }

        $payload = $this->events->viewItemList($meta['id'], $meta['name'], $rows);
        if ($payload !== null) {
            $events[] = ['name' => 'view_item_list', 'payload' => $payload];
        }

        if ($page === 'search') {
            $term = trim((string) Tools::getValue('s'));
            if ($term === '' && isset($listing['search_query'])) {
                $term = trim((string) $listing['search_query']);
            }
            $search = $this->events->search($term);
            if ($search !== null) {
                $events[] = ['name' => 'search', 'payload' => $search];
            }
        }

        if ($payload === null) {
            return null;
        }

        return [
            'item_list_id' => $meta['id'],
            'item_list_name' => $meta['name'],
            'map' => $map,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rowsFromCart()
    {
        $cart = isset($this->context->cart) ? $this->context->cart : null;
        if (!is_object($cart) || !method_exists($cart, 'getProducts')) {
            return [];
        }

        $products = $cart->getProducts();
        if (!is_array($products)) {
            return [];
        }

        $rows = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $idProduct = isset($product['id_product']) ? (int) $product['id_product'] : 0;
            $idAttribute = isset($product['id_product_attribute']) ? (int) $product['id_product_attribute'] : 0;
            $row = [
                'id_product' => $idProduct,
                'id_product_attribute' => $idAttribute,
                'reference' => isset($product['reference']) ? $product['reference'] : '',
                'name' => isset($product['name']) ? $product['name'] : '',
                'price_tax_excl' => $this->cartUnitPriceExclTax($product),
                'quantity' => isset($product['cart_quantity']) ? $product['cart_quantity'] : (isset($product['quantity']) ? $product['quantity'] : 1),
                'category_name' => isset($product['category_name']) ? $product['category_name'] : (isset($product['category']) ? $product['category'] : ''),
                'manufacturer_name' => isset($product['manufacturer_name']) ? $product['manufacturer_name'] : '',
                'url' => $this->productUrl($idProduct, $idAttribute),
            ];
            if (isset($product['price_without_reduction_without_tax']) && is_numeric($product['price_without_reduction_without_tax'])) {
                $row['regular_price_tax_excl'] = (float) $product['price_without_reduction_without_tax'];
            }
            if (isset($product['attributes_small']) && !is_array($product['attributes_small'])) {
                $row['variant'] = $product['attributes_small'];
            } elseif (isset($product['attributes'])) {
                $row['variant'] = $product['attributes'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Prefer the tax-excluded reduction price. Fall back to numeric `price`
     * only when `price_wt` shows this is a raw Cart::getProducts() row.
     *
     * @param array<string, mixed> $product
     *
     * @return float|null
     */
    private function cartUnitPriceExclTax(array $product)
    {
        if (isset($product['price_with_reduction_without_tax']) && is_numeric($product['price_with_reduction_without_tax'])) {
            return (float) $product['price_with_reduction_without_tax'];
        }
        if (isset($product['price_wt'], $product['price']) && is_numeric($product['price'])) {
            return (float) $product['price'];
        }

        return null;
    }

    /**
     * @param object $order
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsFromOrder($order)
    {
        if (!method_exists($order, 'getProducts')) {
            return [];
        }

        $products = $order->getProducts();
        if (!is_array($products)) {
            return [];
        }

        $rows = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $idProduct = (int) (isset($product['product_id']) ? $product['product_id'] : (isset($product['id_product']) ? $product['id_product'] : 0));
            $idAttribute = (int) (isset($product['product_attribute_id']) ? $product['product_attribute_id'] : (isset($product['id_product_attribute']) ? $product['id_product_attribute'] : 0));
            $reference = trim((string) (isset($product['product_reference']) ? $product['product_reference'] : (isset($product['reference']) ? $product['reference'] : '')));
            $category = trim((string) (isset($product['category_name']) ? $product['category_name'] : ''));
            $brand = trim((string) (isset($product['manufacturer_name']) ? $product['manufacturer_name'] : ''));
            $enriched = $this->enrichCatalog($idProduct, $reference, $category, $brand);

            $unit = null;
            if (isset($product['unit_price_tax_excl']) && is_numeric($product['unit_price_tax_excl'])) {
                $unit = (float) $product['unit_price_tax_excl'];
            } elseif (isset($product['total_price_tax_excl'], $product['product_quantity']) && (int) $product['product_quantity'] > 0 && is_numeric($product['total_price_tax_excl'])) {
                $unit = (float) $product['total_price_tax_excl'] / (int) $product['product_quantity'];
            }

            $row = [
                'id_product' => $idProduct,
                'id_product_attribute' => $idAttribute,
                'reference' => $enriched['reference'],
                'name' => isset($product['product_name']) ? $product['product_name'] : (isset($product['name']) ? $product['name'] : ''),
                'price_tax_excl' => $unit,
                'quantity' => isset($product['product_quantity']) ? $product['product_quantity'] : (isset($product['quantity']) ? $product['quantity'] : 1),
                'category_name' => $enriched['category'],
                'manufacturer_name' => $enriched['brand'],
                'url' => $this->productUrl($idProduct, $idAttribute),
                'variant' => $this->variantFor($idProduct, $idAttribute),
            ];
            if (isset($product['reduction_amount_tax_excl']) && is_numeric($product['reduction_amount_tax_excl'])) {
                $row['discount'] = (float) $product['reduction_amount_tax_excl'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function productRow($idProduct, $idProductAttribute, $quantity)
    {
        $idProduct = (int) $idProduct;
        $idProductAttribute = (int) $idProductAttribute;
        $quantity = (int) $quantity;
        if ($idProduct < 1 || $quantity < 1 || !class_exists('Product')) {
            return null;
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $product = new Product($idProduct, true, $langId);
        if (!$this->isLoaded($product)) {
            return null;
        }

        $reference = trim((string) (isset($product->reference) ? $product->reference : ''));
        if ($idProductAttribute > 0 && class_exists('Combination')) {
            $combination = new Combination($idProductAttribute);
            if ($this->isLoaded($combination)) {
                $combinationReference = trim((string) (isset($combination->reference) ? $combination->reference : ''));
                if ($combinationReference !== '') {
                    $reference = $combinationReference;
                }
            }
        }

        if (!method_exists('Product', 'getPriceStatic')) {
            return null;
        }

        $price = Product::getPriceStatic(
            $idProduct,
            false,
            $idProductAttribute > 0 ? $idProductAttribute : null,
            6,
            null,
            false,
            true,
            $quantity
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
            1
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

    /**
     * @param object $product
     */
    private function categoryName($product)
    {
        if (!isset($product->id_category_default) || !(int) $product->id_category_default || !class_exists('Category')) {
            return '';
        }

        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $category = new Category((int) $product->id_category_default, $langId);
        if (!$this->isLoaded($category)) {
            return '';
        }

        return $this->localizedName(isset($category->name) ? $category->name : '');
    }

    /**
     * @param object $product
     */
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

    /**
     * @return array{reference: string, category: string, brand: string}
     */
    private function enrichCatalog($idProduct, $reference, $category, $brand)
    {
        if (($reference !== '' && $category !== '' && $brand !== '') || $idProduct < 1 || !class_exists('Product')) {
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
            'reference' => $reference,
            'category' => $category,
            'brand' => $brand,
        ];
    }

    /**
     * @param mixed $name
     */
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

    /**
     * @param mixed $object
     */
    private function isLoaded($object)
    {
        if (!is_object($object)) {
            return false;
        }
        if (class_exists('Validate') && method_exists('Validate', 'isLoadedObject')) {
            return (bool) Validate::isLoadedObject($object);
        }

        return !empty($object->id);
    }

    private function shouldOutput()
    {
        if ($this->isBackOffice()) {
            return false;
        }

        return $this->validator->ready($this->readSettings())['ok'];
    }

    private function isBackOffice()
    {
        if (defined('_PS_ADMIN_DIR_')) {
            return true;
        }

        if (isset($this->context->employee) && is_object($this->context->employee) && !empty($this->context->employee->id)) {
            return true;
        }

        $controller = isset($this->context->controller) ? $this->context->controller : null;
        if (!is_object($controller)) {
            return false;
        }
        if (class_exists('AdminController', false) && is_a($controller, 'AdminController')) {
            return true;
        }

        return strncmp(get_class($controller), 'Admin', 5) === 0;
    }

    private function pageName()
    {
        $controller = isset($this->context->controller) ? $this->context->controller : null;
        if (is_object($controller) && isset($controller->php_self) && is_string($controller->php_self)) {
            return $controller->php_self;
        }

        return '';
    }

    private function currencyIso()
    {
        $currency = isset($this->context->currency) ? $this->context->currency : null;
        if (!is_object($currency) || empty($currency->iso_code)) {
            return '';
        }

        return strtoupper(trim((string) $currency->iso_code));
    }

    private function snapshotUrl()
    {
        return $this->moduleUrl('snapshot');
    }

    private function moduleUrl($controller)
    {
        $link = isset($this->context->link) ? $this->context->link : null;
        if (!is_object($link) || !method_exists($link, 'getModuleLink')) {
            return '';
        }

        return (string) $link->getModuleLink($this->name, $controller, ['ajax' => 1], true);
    }

    private function rememberAuthEvent($event)
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!is_object($cookie)) {
            return;
        }
        $current = isset($cookie->{self::AUTH_COOKIE}) ? (string) $cookie->{self::AUTH_COOKIE} : '';
        if ($event === 'login' && $current === 'sign_up') {
            return;
        }
        $cookie->{self::AUTH_COOKIE} = $event;
        if (method_exists($cookie, 'write')) {
            $cookie->write();
        }
    }

    /**
     * @param array<string, mixed>|null $settings
     */
    private function identifyEnabled(array $settings = null)
    {
        if ($settings === null) {
            $settings = $this->readSettings();
        }

        return $this->validator->normalizeSwitch(isset($settings['identify']) ? $settings['identify'] : null, true);
    }

    /**
     * @param array<string, string> $traits
     * @param mixed $value
     */
    private function putTrait(array &$traits, $key, $value)
    {
        $value = trim((string) $value);
        if ($value !== '') {
            $traits[$key] = $value;
        }
    }

    /**
     * @param object $customer
     *
     * @return object|null
     */
    private function customerAddress($customer)
    {
        $idAddress = 0;
        $cart = isset($this->context->cart) ? $this->context->cart : null;
        if (is_object($cart) && !empty($cart->id_address_delivery)) {
            $idAddress = (int) $cart->id_address_delivery;
        } elseif (!empty($customer->id) && class_exists('Address') && method_exists('Address', 'getFirstCustomerAddressId')) {
            $idAddress = (int) Address::getFirstCustomerAddressId((int) $customer->id);
        }
        if ($idAddress < 1 || !class_exists('Address')) {
            return null;
        }
        $address = new Address($idAddress);

        return $this->isLoaded($address) ? $address : null;
    }

    /**
     * @param object $address
     */
    private function stateName($address)
    {
        if (empty($address->id_state) || !class_exists('State')) {
            return '';
        }
        $state = new State((int) $address->id_state);

        return $this->localizedName(isset($state->name) ? $state->name : '');
    }

    /**
     * @param object $address
     */
    private function countryName($address)
    {
        if (empty($address->id_country) || !class_exists('Country')) {
            return '';
        }
        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $country = new Country((int) $address->id_country, $langId);

        return $this->localizedName(isset($country->name) ? $country->name : '');
    }

    /**
     * @param object $order
     *
     * @return array{tax: float, shipping: float, coupon: string}
     */
    private function orderTotals($order)
    {
        $shipping = 0.0;
        if (isset($order->total_shipping_tax_excl) && is_numeric($order->total_shipping_tax_excl)) {
            $shipping = (float) $order->total_shipping_tax_excl;
        }
        $tax = 0.0;
        if (isset($order->total_paid_tax_incl, $order->total_paid_tax_excl)
            && is_numeric($order->total_paid_tax_incl)
            && is_numeric($order->total_paid_tax_excl)) {
            $tax = (float) $order->total_paid_tax_incl - (float) $order->total_paid_tax_excl;
        }
        if ($tax < 0) {
            $tax = 0.0;
        }

        return [
            'tax' => round($tax, 2),
            'shipping' => round(max(0, $shipping), 2),
            'coupon' => $this->couponFromOrder($order),
        ];
    }

    /**
     * @param object|null $cart
     */
    private function couponFromCart($cart)
    {
        if (!is_object($cart) || !method_exists($cart, 'getCartRules')) {
            return '';
        }
        $rules = $cart->getCartRules();

        return $this->codesFromRules(is_array($rules) ? $rules : []);
    }

    /**
     * @param object $order
     */
    private function couponFromOrder($order)
    {
        if (!is_object($order) || !method_exists($order, 'getCartRules')) {
            return '';
        }
        $rules = $order->getCartRules();

        return $this->codesFromRules(is_array($rules) ? $rules : []);
    }

    /**
     * @param array<int, mixed> $rules
     */
    private function codesFromRules(array $rules)
    {
        $codes = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $code = trim((string) (isset($rule['code']) ? $rule['code'] : ''));
            if ($code === '' && !empty($rule['id_cart_rule']) && class_exists('CartRule')) {
                $cartRule = new CartRule((int) $rule['id_cart_rule']);
                if (isset($cartRule->code)) {
                    $code = trim((string) $cartRule->code);
                }
            }
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return implode(',', $codes);
    }

    /**
     * @return array<string, mixed>
     */
    private function smartyListing()
    {
        $smarty = isset($this->context->smarty) ? $this->context->smarty : null;
        if (!is_object($smarty) || !method_exists($smarty, 'getTemplateVars')) {
            return [];
        }
        $listing = $smarty->getTemplateVars('listing');

        return $this->listingArray($listing, ['products', 'label', 'search_query']);
    }

    private function listingArray($value, array $fields = []): array
    {
        if (is_array($value)) {
            return $value;
        }
        // Read only the needed offsets to avoid evaluating every lazy product field.
        if ($value instanceof ArrayAccess && $fields) {
            $result = [];
            foreach ($fields as $field) {
                if (isset($value[$field])) {
                    $result[$field] = $value[$field];
                }
            }

            return $result;
        }
        if ($value instanceof Traversable) {
            return iterator_to_array($value);
        }
        $result = [];
        if ($value instanceof ArrayAccess) {
            for ($i = 0; $i < 48 && isset($value[$i]); ++$i) {
                $result[] = $value[$i];
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $listing
     *
     * @return array{id: string, name: string}
     */
    private function listMeta($page, array $listing)
    {
        $label = isset($listing['label']) ? trim((string) $listing['label']) : '';
        if ($page === 'category') {
            return ['id' => 'category-' . (int) Tools::getValue('id_category'), 'name' => $label !== '' ? $label : 'Category'];
        }
        if ($page === 'search') {
            return ['id' => 'search', 'name' => 'Search Results'];
        }
        if ($page === 'manufacturer') {
            return ['id' => 'manufacturer-' . (int) Tools::getValue('id_manufacturer'), 'name' => $label !== '' ? $label : 'Manufacturer'];
        }
        if ($page === 'supplier') {
            return ['id' => 'supplier-' . (int) Tools::getValue('id_supplier'), 'name' => $label !== '' ? $label : 'Supplier'];
        }
        $names = [
            'new-products' => 'New products',
            'best-sales' => 'Bestsellers',
            'prices-drop' => 'Prices drop',
        ];

        return [
            'id' => $page,
            'name' => $label !== '' ? $label : (isset($names[$page]) ? $names[$page] : $page),
        ];
    }

    /**
     * @param object $product
     *
     * @return array{0: string, 1: string}
     */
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

        return is_string($url) ? $url : '';
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    private function parseProductPairs($encoded)
    {
        $pairs = [];
        foreach (explode(',', (string) $encoded) as $part) {
            $part = trim($part);
            if ($part === '' || !preg_match('/^(\d+)[:-](\d+)$/', $part, $matches)) {
                continue;
            }
            $pairs[] = [(int) $matches[1], (int) $matches[2]];
            if (count($pairs) >= 48) {
                break;
            }
        }

        return $pairs;
    }

    private function eventsScriptUrl()
    {
        $base = '';
        if (method_exists($this, 'getPathUri')) {
            $base = (string) $this->getPathUri();
        }
        if ($base === '') {
            $root = defined('__PS_BASE_URI__') ? (string) constant('__PS_BASE_URI__') : '/';
            $base = rtrim($root, '/') . '/modules/' . $this->name . '/';
        }

        return rtrim($base, '/') . '/views/js/hardal-events.js?v=' . rawurlencode((string) $this->version);
    }

    /**
     * @return array<string, mixed>
     */
    private function readSettings()
    {
        return [
            'tracking_domain' => (string) Configuration::get(self::KEY_DOMAIN),
            'tenant_id' => (string) Configuration::get(self::KEY_TENANT),
            'source_id' => (string) Configuration::get(self::KEY_SOURCE),
            'auto_track' => $this->storedSwitch(self::KEY_AUTO),
            'spa' => $this->storedSwitch(self::KEY_SPA),
            'identify' => $this->storedSwitch(self::KEY_IDENTIFY),
        ];
    }

    /**
     * Configuration::get() returns false when a key is missing. That is not
     * the same as a saved 0, which must stay off.
     *
     * @param string $key
     *
     * @return mixed
     */
    private function storedSwitch($key)
    {
        $value = Configuration::get($key);

        return $value === false ? null : $value;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function persistSettings(array $settings)
    {
        Configuration::updateValue(self::KEY_DOMAIN, $settings['tracking_domain']);
        Configuration::updateValue(self::KEY_TENANT, $settings['tenant_id']);
        Configuration::updateValue(self::KEY_SOURCE, $settings['source_id']);
        Configuration::updateValue(self::KEY_AUTO, !empty($settings['auto_track']) ? 1 : 0);
        Configuration::updateValue(self::KEY_SPA, !empty($settings['spa']) ? 1 : 0);
        Configuration::updateValue(self::KEY_IDENTIFY, !empty($settings['identify']) ? 1 : 0);
    }

    private function purchaseAlreadyRecorded($transactionId)
    {
        return $this->purchases->alreadyRecorded(
            $transactionId,
            $this->purchaseCookieList(),
            $this->purchaseSessionList()
        );
    }

    private function recordPurchase($transactionId)
    {
        $updated = $this->purchases->add($transactionId, $this->purchaseCookieList());
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (is_object($cookie)) {
            $cookie->{self::PURCHASE_COOKIE} = $updated;
            if (method_exists($cookie, 'write')) {
                $cookie->write();
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::PURCHASE_SESSION] = $this->purchases->add(
                $transactionId,
                $this->purchaseSessionList()
            );
        }
    }

    private function purchaseCookieList()
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!is_object($cookie) || !isset($cookie->{self::PURCHASE_COOKIE})) {
            return '';
        }

        return (string) $cookie->{self::PURCHASE_COOKIE};
    }

    private function purchaseSessionList()
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[self::PURCHASE_SESSION])) {
            return '';
        }

        return (string) $_SESSION[self::PURCHASE_SESSION];
    }

    /**
     * @param mixed $params
     *
     * @return object|null
     */
    private function orderFromHook($params)
    {
        if (is_array($params) && isset($params['order']) && is_object($params['order'])) {
            return $params['order'];
        }
        if (is_object($params)) {
            if (isset($params->reference)) {
                return $params;
            }
            if (isset($params->order) && is_object($params->order)) {
                return $params->order;
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private function jsonForScript($value)
    {
        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return $json === false ? '' : $json;
    }

    private function translateError($code)
    {
        switch ($code) {
            case 'domain_required':
                return $this->l('Tracking domain is required.');
            case 'domain_invalid':
                return $this->l('Tracking domain must be an HTTPS URL with no path, query, or fragment. Example: https://analytics.example.com');
            case 'tenant_required':
                return $this->l('Tenant ID is required.');
            case 'tenant_invalid':
                return $this->l('Tenant ID is invalid. Use letters, numbers, dots, underscores, and hyphens only.');
            case 'source_required':
                return $this->l('Source ID is required.');
            case 'source_invalid':
                return $this->l('Source ID is invalid. Use letters, numbers, dots, underscores, and hyphens only.');
            default:
                return $this->l('Settings could not be saved.');
        }
    }

    private function renderForm()
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = isset($this->table) ? $this->table : $this->name;
        $helper->module = $this;
        $helper->default_form_language = isset($this->context->language->id) ? (int) $this->context->language->id : 1;
        $allow = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->allow_employee_form_lang = $allow ? (int) $allow : 0;
        $helper->identifier = isset($this->identifier) ? $this->identifier : 'id_module';
        $helper->submit_action = 'submitHardalanalytics';
        $helper->currentIndex = $this->adminConfigureUrl();
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $languages = [];
        if (isset($this->context->controller) && is_object($this->context->controller) && method_exists($this->context->controller, 'getLanguages')) {
            $languages = $this->context->controller->getLanguages();
        }
        $helper->tpl_vars = [
            'fields_value' => $this->formValues(),
            'languages' => $languages,
            'id_language' => $helper->default_form_language,
        ];

        return $helper->generateForm([$this->formFields()]);
    }

    private function adminConfigureUrl()
    {
        $link = isset($this->context->link) ? $this->context->link : null;
        $base = (is_object($link) && method_exists($link, 'getAdminLink'))
            ? (string) $link->getAdminLink('AdminModules', false)
            : 'index.php?controller=AdminModules';

        return $base
            . '&configure=' . $this->name
            . '&tab_module=' . $this->tab
            . '&module_name=' . $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    private function formValues()
    {
        $settings = $this->readSettings();
        $ready = $this->validator->ready($settings);

        return [
            self::KEY_DOMAIN => (string) $settings['tracking_domain'],
            self::KEY_TENANT => (string) $settings['tenant_id'],
            self::KEY_SOURCE => (string) $settings['source_id'],
            self::KEY_AUTO => $ready['ok']
                ? ($ready['settings']['auto_track'] ? 1 : 0)
                : ($this->validator->normalizeSwitch($settings['auto_track'], true) ? 1 : 0),
            self::KEY_SPA => $ready['ok']
                ? ($ready['settings']['spa'] ? 1 : 0)
                : ($this->validator->normalizeSwitch($settings['spa'], true) ? 1 : 0),
            self::KEY_IDENTIFY => $this->identifyEnabled($settings) ? 1 : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formFields()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Hardal settings'),
                    'icon' => 'icon-bar-chart',
                ],
                'description' => $this->l('Nothing is added to the storefront until the tracking domain, tenant ID, and source ID are all valid. Copy them from Hardal → Setup.'),
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->l('Tracking domain'),
                        'name' => self::KEY_DOMAIN,
                        'required' => true,
                        'desc' => $this->l('HTTPS base URL only, with no path. Example: https://analytics.example.com'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Tenant ID'),
                        'name' => self::KEY_TENANT,
                        'required' => true,
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Source ID'),
                        'name' => self::KEY_SOURCE,
                        'required' => true,
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Auto-track'),
                        'name' => self::KEY_AUTO,
                        'is_bool' => true,
                        'desc' => $this->l('When on, the tracker collects page views, scroll, and outbound clicks. Default: on.'),
                        'values' => [
                            ['id' => 'auto_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'auto_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('SPA tracking'),
                        'name' => self::KEY_SPA,
                        'is_bool' => true,
                        'desc' => $this->l('When on, the tracker follows History API and hash route changes. Default: on.'),
                        'values' => [
                            ['id' => 'spa_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'spa_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Identify logged-in customers'),
                        'name' => self::KEY_IDENTIFY,
                        'is_bool' => true,
                        'desc' => $this->l('When on, hrd.identify() runs only after the visitor grants consent. Default: on. Traits are loaded from an uncached request and are not written into the page.'),
                        'values' => [
                            ['id' => 'identify_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'identify_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                    'name' => 'submitHardalanalytics',
                ],
            ],
        ];
    }
}
