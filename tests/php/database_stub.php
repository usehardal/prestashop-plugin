<?php

define('_DB_PREFIX_', 'ps_');

class Db
{
    private static $instance;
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
                (($data['transaction_hash'] ?? null) === ($row['transaction_hash'] ?? false)
                || (isset($data['id_order_slip']) && $data['id_order_slip'] === $row['id_order_slip']
                    && $data['destination'] === $row['destination']))) {
                return true;
            }
        }
        $id = ++$this->nextId;
        $this->rows[$id] = $data + ['id' => $id, 'table' => $table, 'sent' => 0];
        $this->affected = 1;
        return true;
    }

    private function matches($sql, $row)
    {
        if (strpos($sql, '`ps_' . $row['table'] . '`') === false) {
            return false;
        }
        $where = explode(' WHERE ', $sql)[1];
        preg_match_all("/(\\w+) (=|>=|<) '?([a-z0-9]+)'?/", $where, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            list(, $field, $op, $value) = $match;
            if (($op === '=' && (string) $row[$field] !== $value)
                || ($op === '>=' && $row[$field] < $value)
                || ($op === '<' && $row[$field] >= $value)) {
                return false;
            }
        }
        return true;
    }

    public function execute($sql)
    {
        $this->sql[] = $sql;
        if ($this->failCreate && strpos($sql, 'CREATE TABLE IF NOT EXISTS `ps_hardal_refund`') === 0) {
            throw new RuntimeException('Injected table creation failure');
        }
        $this->affected = 0;
        if ($sql === 'START TRANSACTION') {
            $this->before = Configuration::$store;
        } elseif ($sql === 'ROLLBACK') {
            Configuration::$store = $this->before;
        } elseif (strpos($sql, 'DROP TABLE') === 0) {
            $this->rows = [];
        } elseif (preg_match('/^(DELETE|UPDATE)/', $sql)) {
            foreach ($this->rows as $id => $row) {
                if ($this->matches($sql, $row)) {
                    ++$this->affected;
                    if (strpos($sql, 'SET sent = 1') !== false) {
                        $this->rows[$id]['sent'] = 1;
                    } else {
                        unset($this->rows[$id]);
                    }
                }
            }
        }
        return true;
    }

    public function executeS($sql)
    {
        preg_match('/LIMIT ([0-9]+)/', $sql, $limit);
        $rows = array_filter($this->rows, function ($row) use ($sql) {
            return $this->matches($sql, $row);
        });
        return array_slice($rows, 0, (int) $limit[1]);
    }

    public function getValue($sql)
    {
        return strpos($sql, 'SUM(amount_tax_excl)') !== false && substr($sql, -2) === '19' ? 6.75 : 0;
    }

    public function Affected_Rows()
    {
        return $this->affected;
    }
}

class OrderSlip
{
    public $id;
    public $id_order = 1;
    public $total_products_tax_excl = 12.34;
    public $partial = false;
    public $shipping_cost_amount = 5;

    public function __construct($id)
    {
        $this->id = $id >= 100 ? 0 : $id;
        if ($id === 19 || $id === 20) {
            $this->partial = true;
            $this->total_products_tax_excl = 0;
        }
    }
}

class Shop
{
    public const CONTEXT_ALL = 4;
    public const CONTEXT_GROUP = 2;
    public const CONTEXT_SHOP = 1;
    public static $contexts = [];
    public static $scope = self::CONTEXT_SHOP;

    public static function getGroupFromShop($id, $asId)
    {
        return 9;
    }

    public static function isFeatureActive()
    {
        return true;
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
