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

require_once __DIR__ . '/classes/HardalConfiguration.php';
require_once __DIR__ . '/classes/HardalProducts.php';
require_once __DIR__ . '/classes/HardalAccount.php';
require_once __DIR__ . '/classes/HardalBasket.php';
require_once __DIR__ . '/classes/HardalRefunds.php';
require_once __DIR__ . '/classes/HardalDelivery.php';

class Hardalanalytics extends Module
{
    use HardalConfiguration, HardalProducts, HardalAccount, HardalBasket, HardalRefunds, HardalDelivery;

    private const HOOKS = [
        'displayHeader', 'displayBeforeBodyClosingTag', 'displayOrderConfirmation',
        'actionAuthentication', 'actionCustomerAccountAdd', 'actionWishlistAddProduct', 'actionObjectOrderSlipAddAfter',
    ];
    private const LIST_LIMIT = 48;

    public const KEY_DOMAIN = 'HARDALANALYTICS_TRACKING_DOMAIN';
    public const KEY_TENANT = 'HARDALANALYTICS_TENANT_ID';
    public const KEY_SOURCE = 'HARDALANALYTICS_SOURCE_ID';
    public const KEY_AUTO = 'HARDALANALYTICS_AUTO_TRACK';
    public const KEY_SPA = 'HARDALANALYTICS_SPA';
    public const KEY_IDENTIFY = 'HARDALANALYTICS_IDENTIFY';
    private const PURCHASE_EXPIRY = 4294967295; // Maximum unsigned INT, outside the expiry scan.
    public const PURCHASE_COOKIE = 'hardalanalytics_purchases';
    public const PURCHASE_SESSION = 'hardalanalytics_purchases';

    /** @var HardalSettingsValidator */
    private $validator;

    /** @var HardalScriptTagBuilder */
    private $scriptTag;

    /** @var HardalPurchaseDeduplicator */
    private $purchases;

    /** @var bool */
    private $headerSent = false;

    private const LISTING_PAGES = ['category', 'search', 'manufacturer', 'supplier', 'new-products', 'best-sales', 'prices-drop'];

    /** @var array|null */
    private $pendingListingSettings = null;

    public function __construct()
    {
        $this->name = 'hardalanalytics';
        $this->tab = 'analytics_stats';
        $this->version = '1.0.3';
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
        $this->purchases = new HardalPurchaseDeduplicator();
    }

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
        return $this->inAllShops('installHardal');
    }

    public function uninstall()
    {
        return $this->inAllShops('uninstallHardal');
    }

    private function inAllShops($operation)
    {
        if (!Shop::isFeatureActive() || Shop::getContext() === Shop::CONTEXT_ALL) {
            return $this->{$operation}();
        }
        $context = Shop::getContext();
        $id = $context === Shop::CONTEXT_SHOP ? Shop::getContextShopID() : Shop::getContextShopGroupID();
        Shop::setContext(Shop::CONTEXT_ALL);
        try {
            return $this->{$operation}();
        } finally {
            Shop::setContext($context, $id);
        }
    }

    private function installHardal()
    {
        if (!parent::install() || !$this->installTracking()) {
            return false;
        }
        foreach (self::configurationKeys() as $key) {
            $default = in_array($key, [self::KEY_AUTO, self::KEY_SPA, self::KEY_IDENTIFY], true) ? 1 : '';
            if (Configuration::get($key) === false && !Configuration::updateValue($key, $default)) {
                return false;
            }
        }

        return true;
    }

    public function installTracking()
    {
        foreach (self::HOOKS as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        return $this->installDelivery();
    }

    private function uninstallHardal()
    {
        $deleted = Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'hardal_delivery`, `' . _DB_PREFIX_ . 'hardal_refund`');
        foreach (self::configurationKeys() as $key) {
            if (!Configuration::deleteByName($key)) {
                $deleted = false;
            }
        }

        return $deleted && parent::uninstall();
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
        $html = $tag . $config;
        foreach (['cart', 'consent', 'delivery', 'catalog', 'events'] as $script) {
            $url = $this->scriptTag->escape($this->eventsScriptUrl($script));
            $html .= '<script defer src="' . $url . '"></script>';
        }

        return $html;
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
        $order = $params['order'] ?? null;
        $key = Tools::getValue('key');
        if ($this->shouldOutput() && $this->isLoaded($order) && is_string($key) && $key !== ''
            && hash_equals((string) $order->secure_key, $key)
            && (int) Tools::getValue('id_cart') === (int) $order->id_cart
            && (int) $order->id_shop === (int) $this->context->shop->id
            && (!$this->context->customer->isLogged() || (int) $order->id_customer === (int) $this->context->customer->id)) {
            $this->remember('purchase', $order->id, 0, $order->id_shop . ':' . trim($order->reference), (int) $order->id_cart);
        }

        return '';
    }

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

    public function trackingScope()
    {
        if (!$this->shouldOutput()) {
            return '';
        }
        $settings = $this->validator->ready($this->readSettings())['settings'];

        return implode(':', [$this->context->shop->id, $settings['tenant_id'], $settings['source_id']]);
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
            $rows = [];
            foreach ($value as $row) {
                $rows[] = $row;
                if (count($rows) >= self::LIST_LIMIT) {
                    break;
                }
            }

            return $rows;
        }
        $result = [];
        if ($value instanceof ArrayAccess) {
            for ($i = 0; $i < self::LIST_LIMIT && isset($value[$i]); ++$i) {
                $result[] = $value[$i];
            }
        }

        return $result;
    }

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

    private function eventsScriptUrl($script)
    {
        $base = '';
        if (method_exists($this, 'getPathUri')) {
            $base = (string) $this->getPathUri();
        }
        if ($base === '') {
            $root = defined('__PS_BASE_URI__') ? (string) constant('__PS_BASE_URI__') : '/';
            $base = rtrim($root, '/') . '/modules/' . $this->name . '/';
        }

        return rtrim($base, '/') . '/views/js/hardal-' . $script . '.js?v=' . rawurlencode((string) $this->version);
    }

    private function jsonForScript($value)
    {
        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return $json === false ? '' : $json;
    }

    private function pageConfig(array $settings)
    {
        $page = $this->pageName();
        $list = null;
        if (in_array($page, self::LISTING_PAGES, true)) {
            $listing = $this->smartyListing();
            $meta = $this->listMeta($page, $listing);
            $pairs = [];
            foreach ($this->listingArray($listing['products'] ?? []) as $product) {
                $row = $this->listingArray($product, ['id_product', 'id_product_attribute']);
                if (!empty($row['id_product'])) {
                    $pairs[] = (int) $row['id_product'] . '-' . (int) ($row['id_product_attribute'] ?? 0);
                }
                if (count($pairs) >= self::LIST_LIMIT) {
                    break;
                }
            }
            $list = ['item_list_id' => $meta['id'], 'item_list_name' => $meta['name'], 'products' => $pairs];
        }
        $identify = $this->identifyEnabled($settings);

        return [
            'ready' => true,
            'nativeWishlist' => method_exists('Module', 'isEnabled') && Module::isEnabled('blockwishlist'),
            'scope' => $this->trackingScope(),
            'page' => $page,
            'productId' => $page === 'product' ? (int) Tools::getValue('id_product') : 0,
            'attribute' => $page === 'product' ? (int) Tools::getValue('id_product_attribute') : 0,
            'snapshotUrl' => $this->snapshotUrl(),
            'identityUrl' => $identify ? $this->moduleUrl('identity') : '',
            'authUrl' => $this->moduleUrl('authevent'),
            'identify' => $identify,
            'list' => $list,
            'events' => [],
        ];
    }
}
