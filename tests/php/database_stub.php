<?php

define('_DB_PREFIX_', 'ps_');

class Db
{
    private static $instance;
    public $grant = false;

    public function getValue($sql, $cache)
    {
        $this->sql[] = $sql;
        return $this->grant;
    }

    public const INSERT_IGNORE = 2;
    public $rows = [];
    public $sql = [];
    public $failCreate = false;
    private $before;
    private $affected;
    private $nextId = 0;

    public static function getInstance()
    {
        return self::$instance ?? (self::$instance = new self());
    }

    public function insert($table, $data, $null = false, $cache = true, $type = null)
    {
        $this->affected = 0;
        foreach ($this->rows as $row) {
            if ($type === self::INSERT_IGNORE && $row['table'] === $table &&
                $data['transaction_hash'] === $row['transaction_hash']) {
                return true;
            }
        }
        $id = ++$this->nextId;
        $this->rows[$id] = $data + ['id' => $id, 'table' => $table];
        $this->affected = 1;
        return true;
    }

    public function execute($sql)
    {
        $this->sql[] = $sql;
        if ($this->failCreate && strpos($sql, 'CREATE TABLE IF NOT EXISTS `ps_hardal_purchase`') === 0) {
            throw new RuntimeException('Injected table creation failure');
        }
        $this->affected = 0;
        if ($sql === 'START TRANSACTION') {
            $this->before = Configuration::$store;
        } elseif ($sql === 'ROLLBACK') {
            Configuration::$store = $this->before;
        } elseif (strpos($sql, 'DROP TABLE') === 0) {
            $this->rows = [];
        }
        return true;
    }

    public function Affected_Rows()
    {
        return $this->affected;
    }
}

class Shop
{
    public const CONTEXT_ALL = 4;
    public const CONTEXT_GROUP = 2;
    public const CONTEXT_SHOP = 1;
    public static $multishop = true;
    public static $contexts = [];
    public static $scope = self::CONTEXT_SHOP;

    public static function getGroupFromShop($id, $asId)
    {
        return 9;
    }

    public static function isFeatureActive()
    {
        return self::$multishop;
    }

    public static function getContext()
    {
        return self::$scope;
    }

    public static function getContextShopID()
    {
        return 1;
    }

    public static function setContext($scope, $id = null)
    {
        self::$scope = $scope;
        self::$contexts[] = [$scope, $id];
    }
}

class GDPRLog
{
    public static $logs = [];
    public static $result = true;

    public static function addLog($id_customer, $request_type, $id_module, $id_guest = 0, $value = null)
    {
        if (self::$result) {
            self::$logs[] = [$id_customer, $request_type, $id_module, $id_guest];
        }

        return self::$result;
    }
}

class ModuleFrontController
{
    public $module;
}
