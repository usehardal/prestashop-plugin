<?php

define('_DB_PREFIX_', 'ps_');

class Db
{
    private static $instance;
    public const REPLACE = 3;
    public $grant = false;

    public function getValue($sql, $cache)
    {
        $this->sql[] = $sql;
        return $this->grant;
    }

    private function matches($row, $where)
    {
        if ($row['table'] !== 'hardal_account') {
            return false;
        }
        if (strpos($where, 'expires < ') === 0) {
            return $row['expires'] < time();
        }
        foreach (['id_shop', 'id_customer', 'id_session'] as $field) {
            if (strpos($where, $field . ' = ' . $row[$field] . ' ') === false) {
                return false;
            }
        }
        return $row['expires'] >= time();
    }

    public function getRow($sql, $cache)
    {
        foreach ($this->rows as $row) {
            if ($this->matches($row, $sql)) {
                return $row;
            }
        }
        return false;
    }

    public function delete($table, $where)
    {
        $this->affected = 0;
        foreach ($this->rows as $id => $row) {
            if ($this->matches($row, $where)) {
                unset($this->rows[$id]);
                ++$this->affected;
            }
        }
        return true;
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
            if ($table === 'hardal_account') {
                if ($row['table'] === $table && $data['id_session'] === $row['id_session']
                    && $data['id_customer'] === $row['id_customer'] && $data['id_shop'] === $row['id_shop']) {
                    if ($type === self::REPLACE) {
                        $this->rows[$row['id']] = $data + $row;
                    }
                    return true;
                }
                continue;
            }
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
