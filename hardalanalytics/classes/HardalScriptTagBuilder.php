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
 * Builds the single front-office tracker tag. Returns an empty string unless
 * the tracking domain, tenant ID, and source ID are all present and valid.
 */
class HardalScriptTagBuilder
{
    /** @var HardalSettingsValidator */
    private $validator;

    public function __construct(HardalSettingsValidator $validator)
    {
        $this->validator = $validator;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function renderIfReady(array $settings, $consent = null)
    {
        $ready = $this->validator->ready($settings);
        if (!$ready['ok']) {
            return '';
        }

        $normalized = $ready['settings'];

        return $this->renderTag(
            $normalized['tracking_domain'],
            $normalized['tenant_id'],
            $normalized['source_id'],
            (bool) $normalized['auto_track'],
            (bool) $normalized['spa'],
            $consent
        );
    }

    /**
     * Escape and print one tracker tag. Callers that bypass ready() still get
     * escaped attributes; the storefront path uses renderIfReady().
     */
    public function renderTag($trackingDomain, $tenantId, $sourceId, $autoTrack, $spa, $consent = null)
    {
        $src = rtrim((string) $trackingDomain, '/') . '/tracker.js';

        return '<script defer src="' . $this->escape($src) . '"'
            . ' data-tenant-id="' . $this->escape($tenantId) . '"'
            . ' data-source-id="' . $this->escape($sourceId) . '"'
            . ' data-auto-track="' . ($autoTrack ? 'true' : 'false') . '"'
            . ' data-spa="' . ($spa ? 'true' : 'false') . '"'
            . ($consent === 'granted' || $consent === 'denied' ? ' data-consent="' . $consent . '"' : '')
            . '></script>';
    }

    public function escape($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
