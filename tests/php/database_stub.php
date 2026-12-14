<?php

define('_DB_PREFIX_', 'ps_');

class Db
{
    private static $instance;
    public const INSERT_IGNORE = 2;
    public $rows = [];
    public $legacyTable = false;
    public $legacy = [];
    public $migrationFails = false;
    private $before;
    private $affected;

    public static function getInstance()
    {
        return self::$instance ?? (self::$instance = new self());
    }

    public function insert($table, $data, $null, $cache, $type)
    {
        if ($this->migrationFails) {
            return false;
        }
        $id = $data['event_id'];
        if (!isset($this->rows[$id])) {
            $this->rows[$id] = $data + ['done' => 0, 'lease_end' => 0, 'receipt' => ''];
        }

        return true;
    }

    private function matches($where, $row)
    {
        foreach (['owner_id', 'destination', 'event_id', 'receipt'] as $field) {
            if (preg_match("/$field = '([a-f0-9]+)'/", $where, $match) && $row[$field] !== $match[1]) {
                return false;
            }
        }

        return !(strpos($where, 'done = 1') !== false && !$row['done'])
            && !(strpos($where, 'done = 0') !== false && $row['done'])
            && !(strpos($where, 'lease_end <=') !== false && $row['lease_end'] > time())
            && $row['expires'] > time();
    }

    public function execute($sql)
    {
        $this->affected = 0;
        if (strpos($sql, 'DELETE FROM `ps_hardal_delivery`') === 0) {
            foreach ($this->rows as $id => $row) {
                if ($row['expires'] <= time() && !($row['done'] && $row['kind'] === 'purchase'
                    && strpos($sql, "kind = 'purchase' AND done = 1") !== false)) {
                    unset($this->rows[$id]);
                }
            }
        }
        if ($sql === 'DROP TABLE `ps_hardal_refund`') {
            $this->legacyTable = false;
            $this->legacy = [];
        }
        if ($sql === 'START TRANSACTION') {
            $this->before = Configuration::$store;
        } elseif ($sql === 'ROLLBACK') {
            Configuration::$store = $this->before;
        } elseif (strpos($sql, 'UPDATE') === 0) {
            list($set, $where) = explode(' WHERE ', $sql);
            foreach ($this->rows as &$row) {
                if (!$this->matches($where, $row)) {
                    continue;
                }
                if (preg_match("/receipt = '([a-f0-9]+)'/", $set, $match)) {
                    $row['receipt'] = $match[1];
                }
                if (preg_match('/lease_end = ([0-9]+)/', $set, $match)) {
                    $row['lease_end'] = (int) $match[1];
                }
                if (strpos($set, 'done = 1') !== false) {
                    $row['done'] = 1;
                    if ($row['kind'] === 'purchase' && strpos($set, "IF(kind = 'purchase', 4294967295, expires)") !== false) {
                        $row['expires'] = 4294967295;
                    }
                }
                ++$this->affected;
            }
        }

        return true;
    }

    public function executeS($sql)
    {
        if (strpos($sql, 'SHOW TABLES') === 0) {
            return $this->legacyTable ? [['ps_hardal_refund']] : [];
        }
        if (strpos($sql, 'FROM `ps_hardal_refund`') !== false) {
            return $this->legacy;
        }
        $rows = [];
        foreach ($this->rows as $row) {
            if ($this->matches($sql, $row)) {
                $rows[] = $row;
            }
        }
        usort($rows, function ($a, $b) {
            return ($a['lease_end'] <=> $b['lease_end']) ?: ($b['object_id'] <=> $a['object_id']);
        });

        return array_slice($rows, 0, 11);
    }

    public function getValue($sql)
    {
        if (strpos($sql, 'SUM(amount_tax_excl) FROM `ps_order_slip_detail` WHERE id_order_slip = 19') !== false) {
            return array_sum([2.75, 3.25]);
        }

        return false;
    }

    public function getRow($sql)
    {
        $rows = $this->executeS($sql);

        return $rows ? $rows[0] : false;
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
