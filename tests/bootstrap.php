<?php

define('_PS_VERSION_', '9.0.0');
define('_COOKIE_KEY_', random_bytes(32));
require __DIR__ . '/php/database_stub.php';

$GLOBALS['hardal_passed'] = 0;
$GLOBALS['hardal_failed'] = 0;

function check($condition, $name)
{
    if ($condition) {
        $GLOBALS['hardal_passed']++;
        echo "PASS {$name}\n";
        return;
    }
    $GLOBALS['hardal_failed']++;
    echo "FAIL {$name}\n";
}

function values_match($actual, $expected)
{
    if (is_array($expected)) {
        if (!is_array($actual)) {
            return false;
        }
        $expectedList = array_values($expected) === $expected;
        $actualList = array_values($actual) === $actual;
        if ($expectedList || $actualList) {
            if (!$expectedList || !$actualList || count($actual) !== count($expected)) {
                return false;
            }
            foreach ($expected as $index => $value) {
                if (!values_match($actual[$index], $value)) {
                    return false;
                }
            }
            return true;
        }
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $actual) || !values_match($actual[$key], $value)) {
                return false;
            }
        }
        foreach ($actual as $key => $unused) {
            if (!array_key_exists($key, $expected)) {
                return false;
            }
        }
        return true;
    }
    if (is_float($expected) || is_float($actual) || (is_numeric($expected) && is_numeric($actual) && (is_float($expected) || is_float($actual)))) {
        return is_numeric($actual) && is_numeric($expected) && abs((float) $actual - (float) $expected) < 0.001;
    }
    if ((is_int($expected) && is_float($actual)) || (is_float($expected) && is_int($actual))) {
        return abs((float) $actual - (float) $expected) < 0.001;
    }
    return $actual === $expected;
}

function check_eq($actual, $expected, $name)
{
    if (!values_match($actual, $expected)) {
        check(false, $name . ' expected ' . json_encode($expected) . ' got ' . json_encode($actual));
        return;
    }
    check(true, $name);
}

class Module
{
    public static $uninstalls = 0;

    public $name;
    public $tab;
    public $version;
    public $author;
    public $need_instance;
    public $bootstrap;
    public $ps_versions_compliancy;
    public $displayName;
    public $description;
    public $confirmUninstall;
    public $context;
    public $table;
    public $identifier;
    public $hooks = [];
    public $failHook;

    public function __construct()
    {
    }

    public function install()
    {
        return true;
    }

    public function uninstall()
    {
        self::$uninstalls++;
        $this->hooks = [];
        return true;
    }

    public function registerHook($hook)
    {
        if ($hook === $this->failHook) {
            return false;
        }
        $this->hooks[] = $hook;
        return true;
    }

    public function l($string)
    {
        return $string;
    }

    public function displayError($error)
    {
        return '<div class="module_error">' . $error . '</div>';
    }

    public function displayConfirmation($message)
    {
        return '<div class="module_confirmation">' . $message . '</div>';
    }

    public function getPathUri()
    {
        return '/modules/' . $this->name . '/';
    }
}

class Configuration
{
    public static $store = [];
    public static $readShop;
    public static $readGroup;
    public static $prices = true;
    public static $fail;

    public static function loadConfiguration()
    {
    }

    public static function isCatalogMode()
    {
        return self::get('PS_CATALOG_MODE');
    }

    public static function showPrices()
    {
        return self::$prices;
    }

    public static function updateValue($key, $value, $html = false, $idShopGroup = null, $idShop = null)
    {
        if ($key === self::$fail) {
            return false;
        }
        self::$store[$key] = $value;
        return true;
    }

    public static function deleteByName($key)
    {
        unset(self::$store[$key]);
        return true;
    }

    public static function get($key, $idLang = null, $idShopGroup = null, $idShop = null, $default = false)
    {
        self::$readGroup = $idShopGroup;
        self::$readShop = $idShop;
        return array_key_exists($key, self::$store) ? self::$store[$key] : $default;
    }
}

class Tools
{
    public static $values = [];
    public static $submitted = [];

    public static function getValue($key, $default = false)
    {
        return array_key_exists($key, self::$values) ? self::$values[$key] : $default;
    }

    public static function isSubmit($key)
    {
        return !empty(self::$submitted[$key]);
    }

    public static function getToken($page = true)
    {
        return 'fixture';
    }

    public static function getAdminTokenLite($tab)
    {
        return 'test-token';
    }
}

class Context
{
    public static $instance;
    public $controller;
    public $currency;
    public $language;
    public $link;
    public $cookie;
    public $cart;
    public $customer;
    public $smarty;
    public $employee;
    public $shop;

    public static function getContext()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}

class Link
{
    public function getModuleLink($module, $controller = null, array $params = [], $ssl = null, $idLang = null, $idShop = null, $relativeProtocol = false)
    {
        return 'https://shop.example/module/' . $module . '/' . $controller . '?ajax=1';
    }

    public function getAdminLink($controller, $withToken = true, $sfRouteParams = [], $params = [])
    {
        return 'index.php?controller=' . $controller;
    }

    public function getProductLink($id, $rewrite = null, $category = null, $ean13 = null, $idLang = null, $idShop = null, $idProductAttribute = null)
    {
        $attribute = (int) $idProductAttribute;

        return 'https://shop.example/product/' . (int) $id . ($attribute > 0 ? '/' . $attribute : '') . '?key=private#email';
    }
}

class HelperForm
{
    public static $last;
    public $module;
    public $submit_action;
    public $token;
    public $currentIndex;
    public $tpl_vars = [];
    public $show_toolbar;
    public $table;
    public $default_form_language;
    public $allow_employee_form_lang;
    public $identifier;

    public function generateForm($forms)
    {
        self::$last = [
            'forms' => $forms,
            'values' => isset($this->tpl_vars['fields_value']) ? $this->tpl_vars['fields_value'] : [],
        ];
        return '<form id="hardalanalytics_form"></form>';
    }
}

class Validate
{
    public static function isLoadedObject($object)
    {
        return is_object($object) && !empty($object->id);
    }
}

class Product
{
    public $active = true;
    public $categories = [];
    public static $fixtures = [];
    public static $prices = [];
    public $id;
    public $reference = '';
    public $name = '';
    public $id_category_default = 0;
    public $id_manufacturer = 0;

    public function __construct($id, $full = false, $lang = null)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id]) && is_array(self::$fixtures[$this->id])) {
            foreach (self::$fixtures[$this->id] as $key => $value) {
                $this->$key = $value;
            }
            $this->id = (int) $id;
        }
    }

    public static $attributes = [];
    public static $defaults = [];

    public static function getIdProductAttributeByIdAttributes($id, $attributes)
    {
        foreach (self::$attributes as $key => $rows) {
            list($product, $combination) = explode(':', $key);
            if ((int) $product === $id && array_column($rows, 'id_attribute') === $attributes) {
                return (int) $combination;
            }
        }

        return 0;
    }

    public static function getDefaultAttribute($idProduct)
    {
        return self::$defaults[$idProduct] ?? 0;
    }

    public function getCategories()
    {
        return isset($this->categories) && is_array($this->categories) ? $this->categories : [];
    }

    public static function getAttributesParams($idProduct, $idAttribute)
    {
        $key = (int) $idProduct . ':' . (int) $idAttribute;

        return isset(self::$attributes[$key]) ? self::$attributes[$key] : [];
    }

    public static $priceCarts = [];
    public static $priceQuantities = [];

    public static function getPriceStatic($id, $usetax = true, $idAttribute = null, $decimals = 6, $divisor = null, $onlyReduc = false, $useReduc = true, $quantity = 1,
        $forceAssociatedTax = false, $idCustomer = null, $idCart = null)
    {
        self::$priceCarts[] = $idCart;
        self::$priceQuantities[] = $quantity;
        $key = (int) $id . ':' . ($usetax ? '1' : '0') . ':' . (int) $idAttribute . ':' . ($useReduc ? '1' : '0');
        $legacy = (int) $id . ':' . ($usetax ? '1' : '0') . ':' . (int) $idAttribute;
        if (array_key_exists($key, self::$prices)) {
            return self::$prices[$key];
        }
        if (array_key_exists($legacy, self::$prices)) {
            return self::$prices[$legacy];
        }

        return $usetax ? 12.0 : 10.0;
    }
}

class Category
{
    public $active;
    public function checkAccess($id)
    {
        return $this->id !== 9;
    }
    public function isAssociatedToShop()
    {
        return $this->id !== 11;
    }
    public static $fixtures = [];
    public $id;
    public $name = '';

    public function __construct($id, $lang = null)
    {
        $this->active = $id !== 10;
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id])) {
            $this->name = self::$fixtures[$this->id];
        }
    }
}

class Manufacturer
{
    public static $fixtures = [];
    public $id;
    public $name = '';

    public function __construct($id, $lang = null)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id])) {
            $this->name = self::$fixtures[$this->id];
        }
    }
}

class Combination
{
    public $id_product;
    public static $fixtures = [];
    public $id;
    public $reference = '';

    public function __construct($id)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id]) && is_array(self::$fixtures[$this->id])) {
            foreach (self::$fixtures[$this->id] as $key => $value) {
                $this->$key = $value;
            }
            $this->id = (int) $id;
        }
    }
}

class CartRule
{
    public const FILTER_ACTION_ALL = 1;
    public static $fixtures = [];
    public $id;
    public $code;
    public $reduction_product;
    public $gift_product;
    public $gift_product_attribute;

    public function __construct($id)
    {
        if (isset(self::$fixtures[$id])) {
            $this->id = $id;
            foreach (self::$fixtures[$id] as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }
}

class Cart
{
    public const ONLY_PRODUCTS = 1;
    public const BOTH_WITHOUT_SHIPPING = 4;
    public const ONLY_WRAPPING = 6;
    public $id_currency;
    public $id_customer;
    public $discount = 0;
    public $wrapping = 0;

    public function getOrderTotal($tax, $scope)
    {
        if ($scope === self::ONLY_WRAPPING) {
            return $this->wrapping;
        }

        return $scope === self::ONLY_PRODUCTS ? 20 : 20 - $this->discount;
    }

    public $id = 1;
    public $products = [];
    public $rules = [];
    public $id_address_delivery = 0;

    public function getProducts($refresh = false, $id_product = false, $id_country = null, $fullInfos = true)
    {
        return $this->products;
    }

    public $ruleCalls = [];

    public function getCartRules($filter = 1, $autoAdd = true)
    {
        $this->ruleCalls[] = [$filter, $autoAdd];
        return $this->rules;
    }
}

class Customer
{
    public $id = 0;
    public $email = '';
    public $firstname = '';
    public $lastname = '';
    public $logged = false;

    public function isLogged()
    {
        return (bool) $this->logged;
    }
}

class Address
{
    public $id_customer;
    public static $fixtures = [];
    public $id = 0;
    public $phone = '';
    public $phone_mobile = '';
    public $city = '';
    public $postcode = '';
    public $id_state = 0;
    public $id_country = 0;

    public function __construct($id = null)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id]) && is_array(self::$fixtures[$this->id])) {
            foreach (self::$fixtures[$this->id] as $key => $value) {
                $this->$key = $value;
            }
            $this->id = (int) $id;
        }
    }
}

class State
{
    public static $fixtures = [];
    public $id = 0;
    public $name = '';

    public function __construct($id)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id])) {
            $this->name = self::$fixtures[$this->id];
        }
    }
}

class Country
{
    public $iso_code = "FR";
    public static $fixtures = [];
    public $id = 0;
    public $name = '';

    public function __construct($id, $lang = null)
    {
        $this->id = (int) $id;
        if (isset(self::$fixtures[$this->id])) {
            $this->name = self::$fixtures[$this->id];
        }
    }
}

class HardalTestSmarty
{
    public $vars = [];

    public function getTemplateVars($key)
    {
        return array_key_exists($key, $this->vars) ? $this->vars[$key] : null;
    }
}

class Currency
{
    public $id;
    public $iso_code;

    public function __construct($id)
    {
        if ($id === 2) {
            $this->id = $id;
            $this->iso_code = 'USD';
        }
    }
}

class Order
{
    public static $siblings = [];

    public static function getIdByCartId($id)
    {
        return $id === 13 ? 1 : 0;
    }

    public static function getByReference($reference)
    {
        return self::$siblings;
    }

    public function __construct($id = 0)
    {
        if ($id) {
            $this->id_currency = 2;
            $this->reference = 'REF';
            $this->products = [['product_id' => 3, 'product_name' => 'Hat', 'unit_price_tax_excl' => 10, 'product_quantity' => 1]];
        }
    }

    public $id_shop = 1;
    public $id_customer = 7;
    public $id_cart = 13;
    public $secure_key = 'fixture';
    public $total_products;
    public $total_discounts_tax_excl = 0;
    public $id_currency = 0;
    public $id = 1;
    public $reference = '';
    public $products = [];
    public $total_shipping_tax_excl = 0;
    public $total_paid_tax_incl = 0;
    public $total_paid_tax_excl = 0;
    public $rules = [];

    public function getProducts()
    {
        return $this->products;
    }

    public function getCartRules()
    {
        return $this->rules;
    }
}

class HardalTestCookie
{
    public $session_id = '';
    public $id_guest;
    public $writes = 0;

    public function write()
    {
        $this->writes++;
        return true;
    }
}

class StorefrontController
{
    public $php_self = 'index';
    protected $id_product_attribute = 0;

    public function getLanguages()
    {
        return [];
    }
}

class AdminController
{
}

class AdminModulesController extends AdminController
{
    public $php_self = 'AdminModules';
}

require_once dirname(__DIR__) . '/hardalanalytics/hardalanalytics.php';

function resetHardalState()
{
    $_COOKIE = [];
    Db::getInstance()->rows = [];
    Configuration::$store = [];
    Tools::$values = [];
    Tools::$submitted = [];
    Product::$fixtures = [];
    Product::$prices = [];
    Product::$attributes = [];
    Product::$defaults = [];
    Address::$fixtures = [];
    State::$fixtures = [];
    Country::$fixtures = [];
    Category::$fixtures = [];
    Manufacturer::$fixtures = [];
    Combination::$fixtures = [];
    HelperForm::$last = null;

    $context = Context::getContext();
    $context->cookie = new HardalTestCookie();
    $context->currency = (object) ['iso_code' => 'EUR', 'id' => 1];
    $context->language = (object) ['id' => 1];
    $context->link = new Link();
    $context->controller = new StorefrontController();
    $context->cart = new Cart();
    $context->employee = null;
    $context->customer = new Customer();
    $context->smarty = null;
    $context->shop = (object) ['id' => 1];

    return new Hardalanalytics();
}

function configuredModule()
{
    $module = resetHardalState();
    $module->install();
    Configuration::updateValue(Hardalanalytics::KEY_DOMAIN, 'https://analytics.example.com');
    Configuration::updateValue(Hardalanalytics::KEY_TENANT, '11111111-1111-4111-8111-111111111111');
    Configuration::updateValue(Hardalanalytics::KEY_SOURCE, '22222222-2222-4222-8222-222222222222');
    Configuration::updateValue(Hardalanalytics::KEY_AUTO, 1);
    Configuration::updateValue(Hardalanalytics::KEY_SPA, 1);

    return $module;
}

function fillHatProduct()
{
    Product::$fixtures[3] = [
        'reference' => 'SKU-3',
        'name' => 'Hat',
        'id_category_default' => 8,
        'id_manufacturer' => 4,
    ];
    Category::$fixtures[8] = 'Accessories';
    Manufacturer::$fixtures[4] = 'Hardal';
    Product::$prices['3:0:0'] = 10.0;
    Product::$prices['3:1:0'] = 12.0;
}

function configFromHtml($html)
{
    if (!preg_match('/<script type="application\/json" id="hardalanalytics-config">(.*?)<\/script>/s', $html, $matches)) {
        return null;
    }
    $decoded = json_decode($matches[1], true);
    return is_array($decoded) ? $decoded : null;
}

function trackerSettingsCount($html)
{
    preg_match_all('/<script\b[^>]* data-src="[^"]*\/tracker\.js"/', $html, $matches);
    return count($matches[0]);
}
