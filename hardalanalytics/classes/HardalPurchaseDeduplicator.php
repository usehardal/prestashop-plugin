<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Remembers purchase transaction IDs so a confirmation page is only armed once
 * on the server. The browser keeps its own localStorage and sessionStorage copy.
 */
class HardalPurchaseDeduplicator
{
    public const LIMIT = 40;

    /**
     * @return string[]
     */
    public function parse($stored)
    {
        if (!is_string($stored) || trim($stored) === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $stored) as $part) {
            $id = trim($part);
            if ($id !== '' && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function contains($transactionId, $stored)
    {
        $transactionId = trim((string) $transactionId);
        if ($transactionId === '') {
            return false;
        }

        return in_array($transactionId, $this->parse($stored), true);
    }

    /**
     * True when either the PrestaShop cookie list or the PHP session list
     * already contains this order reference.
     */
    public function alreadyRecorded($transactionId, $cookieList, $sessionList)
    {
        return $this->contains($transactionId, $cookieList) || $this->contains($transactionId, $sessionList);
    }

    public function add($transactionId, $stored)
    {
        $transactionId = trim((string) $transactionId);
        $ids = $this->parse(is_string($stored) ? $stored : '');
        if ($transactionId !== '' && !in_array($transactionId, $ids, true)) {
            $ids[] = $transactionId;
        }
        if (count($ids) > self::LIMIT) {
            $ids = array_slice($ids, -self::LIMIT);
        }

        return implode(',', $ids);
    }
}
