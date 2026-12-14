<?php

define('_DB_PREFIX_', 'ps_');

class Db
{
    private static $instance;
    private $pending = [];
    private $destination;

    public static function getInstance()
    {
        return self::$instance ?? (self::$instance = new self());
    }

    public function execute($sql)
    {
        if (strpos($sql, 'INSERT IGNORE') === 0 && strpos($sql, '(17,1,7,') !== false) {
            preg_match('/[a-f0-9]{64}/', $sql, $match);
            $this->destination = $match[0] ?? '';
            $this->pending = [['id_order_slip' => 17]];
        }
        if (strpos($sql, 'DELETE FROM') === 0 && strpos($sql, 'id_order_slip = 17') !== false) {
            $this->pending = [];
        }

        return true;
    }

    public function executeS($sql)
    {
        return $this->destination && strpos($sql, $this->destination) !== false
            && strpos($sql, 'id_customer = 7 AND id_shop = 1') !== false ? $this->pending : [];
    }

    public function Affected_Rows()
    {
        return 1;
    }
}

class OrderSlip
{
    public $id;
    public $id_order = 1;
    public $total_products_tax_excl = 12.34;

    public function __construct($id)
    {
        $this->id = $id;
    }
}

class Shop
{
    public const CONTEXT_ALL = 4;
    public const CONTEXT_GROUP = 2;
    public const CONTEXT_SHOP = 1;
    public static $contexts = [];

    public static function isFeatureActive()
    {
        return true;
    }

    public static function getContext()
    {
        return self::CONTEXT_SHOP;
    }

    public static function getContextShopID()
    {
        return 1;
    }

    public static function setContext($scope, $id = null)
    {
        self::$contexts[] = [$scope, $id];
    }
}
