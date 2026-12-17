<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * Injects the Hardal tracker and sends Hardal standard commerce and account
 * events. Identify runs only after consent is granted at login or registration.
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
require_once __DIR__ . '/classes/HardalConfiguration.php';
require_once __DIR__ . '/classes/HardalProducts.php';
require_once __DIR__ . '/classes/HardalAccount.php';
require_once __DIR__ . '/classes/HardalBasket.php';
require_once __DIR__ . '/classes/HardalRecords.php';
require_once __DIR__ . '/classes/HardalStorefront.php';

class Hardalanalytics extends Module
{
    use HardalConfiguration, HardalProducts, HardalAccount, HardalBasket, HardalRecords, HardalStorefront;

    private const HOOKS = [
        'displayHeader', 'displayBeforeBodyClosingTag', 'registerGDPRConsent',
        'actionAuthentication', 'actionCustomerAccountAdd', 'actionOutputHTMLBefore',
    ];
    private const ACCOUNT_EVENT_TTL = 600;
    private const LIST_LIMIT = 48;

    public const KEY_DOMAIN = 'HARDALANALYTICS_TRACKING_DOMAIN';
    public const KEY_TENANT = 'HARDALANALYTICS_TENANT_ID';
    public const KEY_SOURCE = 'HARDALANALYTICS_SOURCE_ID';
    public const KEY_AUTO = 'HARDALANALYTICS_AUTO_TRACK';
    public const KEY_SPA = 'HARDALANALYTICS_SPA';
    // Older installs enabled HARDALANALYTICS_IDENTIFY by default, so it cannot prove opt-in.
    public const KEY_IDENTIFY = 'HARDALANALYTICS_IDENTIFY_OPT_IN';
    /** @var HardalSettingsValidator */
    private $validator;

    /** @var HardalScriptTagBuilder */
    private $scriptTag;

    /** @var bool */
    private $headerSent = false;

    private const LISTING_PAGES = ['category', 'search', 'manufacturer', 'supplier', 'new-products', 'best-sales', 'prices-drop'];

    /** @var bool */
    private $pendingConfig = false;

    /** A stored grant starts the tracker granted, so it needs no consent call on every page. */
    private $tagConsent;

    public function __construct()
    {
        $this->name = 'hardalanalytics';
        $this->tab = 'analytics_stats';
        $this->version = '1.0.0';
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
        $this->confirmUninstall = $this->l('This removes the Hardal tracker and deletes the saved HTTPS tracking origin, tenant ID, and source ID.');

        $this->validator = new HardalSettingsValidator();
        $this->scriptTag = new HardalScriptTagBuilder($this->validator);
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
        if (!parent::install()) {
            return false;
        }
        try {
            if ($this->installTracking()) {
                return true;
            }
        } catch (Throwable $error) {
            // PrestaShop can throw on SQL errors instead of returning false.
        }
        $this->uninstallHardal();

        return false;
    }

    private function installTracking()
    {
        foreach (array_merge(self::HOOKS, $this->responseHooks()) as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        if (!$this->installRecords()) {
            return false;
        }
        foreach (self::configurationKeys() as $key) {
            $default = in_array($key, [self::KEY_AUTO, self::KEY_SPA], true) ? 1 : '';
            if ($key === self::KEY_IDENTIFY) {
                $default = 0;
            }
            if (Configuration::get($key) === false && !Configuration::updateValue($key, $default)) {
                return false;
            }
        }

        return true;
    }

    private function uninstallHardal()
    {
        $deleted = Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'hardal_purchase`');
        if (!Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'hardal_account`')) {
            $deleted = false;
        }
        foreach (array_merge(self::configurationKeys(), ['HARDALANALYTICS_IDENTIFY']) as $key) {
            if (!Configuration::deleteByName($key)) {
                $deleted = false;
            }
        }

        return parent::uninstall() && $deleted;
    }

    // psgdpr uses hook registration to list modules with configurable consent.
    public function hookRegisterGDPRConsent($params)
    {
        return true;
    }

    public function hookDisplayHeader($params)
    {
        if ($this->headerSent || !empty($this->context->controller->ajax)
            || !$this->shouldOutput() || $this->sensitiveRequest()) {
            return '';
        }

        $ready = $this->validator->ready($this->readSettings());
        if (!$ready['ok']) {
            return '';
        }

        $this->tagConsent = $this->savedGrant() ? 'granted' : null;
        $tag = $this->scriptTag->renderIfReady($ready['settings'], $this->tagConsent);
        if ($tag === '') {
            return '';
        }

        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
        }
        $this->headerSent = true;
        // Login builds a header before redirecting. Only a rendered body can consume the session event.
        $config = '';
        if (!empty($this->context->cookie->session_id) || $this->contactSubmission()
            || in_array($this->pageName(), self::LISTING_PAGES, true)) {
            $this->pendingConfig = true;
        } else {
            $config = $this->renderConfig();
        }
        $html = $this->receiptUrlCleanup() . $tag . $config;
        foreach (['cart', 'consent', 'catalog', 'events'] as $script) {
            $url = $this->scriptTag->escape($this->eventsScriptUrl($script));
            $html .= '<script defer src="' . $url . '"></script>';
        }

        return $html;
    }

    public function hookDisplayBeforeBodyClosingTag($params)
    {
        if (!$this->pendingConfig || !$this->shouldOutput()) {
            return '';
        }

        $this->pendingConfig = false;

        return $this->renderConfig();
    }

    private function renderConfig()
    {
        try {
            $json = $this->jsonForScript($this->pageConfig());
        } catch (Throwable $error) {
            return '';
        }

        return $json === '' ? '' : '<script type="application/json" id="hardalanalytics-config">' . $json . '</script>';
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

    private function trackingScope()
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

    private function smartyListing()
    {
        $smarty = isset($this->context->smarty) ? $this->context->smarty : null;
        if (!is_object($smarty) || !method_exists($smarty, 'getTemplateVars')) {
            return [];
        }
        $listing = $smarty->getTemplateVars('listing');

        return $this->listingArray($listing, ['products', 'label']);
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

        return rtrim($base, '/') . '/views/js/hardal-' . $script . '.js?v=' . rawurlencode((string) $this->version) . '-3';
    }

    private function jsonForScript($value)
    {
        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return $json === false ? '' : $json;
    }

    private function contactSubmission()
    {
        return $this->pageName() === 'contact' && isset($_POST['submitMessage']);
    }

    private function pageConfig()
    {
        $page = $this->pageName();
        $account = $this->consumeAccountEvent();
        $config = [
            'moduleId' => (int) $this->id,
            'savedGrant' => $this->tagConsent === 'granted',
            'withdrawUrl' => $this->context->link->getModuleLink($this->name, 'withdraw', ['ajax' => 1], true),
            'grantUrl' => $this->context->link->getModuleLink($this->name, 'grant', ['ajax' => 1], true),
            'accountEvent' => $account,
            'identity' => $account ? $this->buildIdentity() : null,
            'page' => $page,
            'contactSent' => $this->contactSubmission()
                && empty($this->context->controller->errors)
                && !empty($this->context->controller->success),
            'cart' => $this->cartData(),
        ];
        if (in_array($page, self::LISTING_PAGES, true)) {
            $config['list'] = $this->listData($this->smartyListing());
        } elseif ($page === 'product') {
            $config['product'] = $this->productData((int) Tools::getValue('id_product_attribute'));
        } elseif ($page === 'order-confirmation') {
            $config['purchase'] = $this->servePurchase(
                (int) Tools::getValue('id_cart'), Tools::getValue('key', Tools::getValue('secure_key'))
            );
        }

        return $config;
    }
}
