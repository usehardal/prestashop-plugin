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
 * Validates the module settings and decides whether storefront output is allowed.
 */
class HardalSettingsValidator
{
    public const DOMAIN_MAX_LENGTH = 255;

    /**
     * Validate a configuration form submission.
     *
     * Switches that are missing or not "1" are stored as off. Install defaults
     * are applied by the module, not here.
     *
     * @param array<string, mixed> $input
     *
     * @return array{valid: bool, errors: string[], settings: array<string, mixed>}
     */
    public function validate(array $input)
    {
        $errors = [];

        $domain = $this->normalizeDomain(isset($input['tracking_domain']) ? (string) $input['tracking_domain'] : '');
        if (!$domain['ok']) {
            $errors[] = $domain['error'];
        }

        $tenant = $this->normalizeId(isset($input['tenant_id']) ? (string) $input['tenant_id'] : '');
        if (!$tenant['ok']) {
            $errors[] = $tenant['error'] === 'required' ? 'tenant_required' : 'tenant_invalid';
        }

        $source = $this->normalizeId(isset($input['source_id']) ? (string) $input['source_id'] : '');
        if (!$source['ok']) {
            $errors[] = $source['error'] === 'required' ? 'source_required' : 'source_invalid';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'settings' => [
                'tracking_domain' => $domain['ok'] ? $domain['value'] : '',
                'tenant_id' => $tenant['ok'] ? $tenant['value'] : '',
                'source_id' => $source['ok'] ? $source['value'] : '',
                'auto_track' => $this->submittedSwitch(isset($input['auto_track']) ? $input['auto_track'] : null),
                'spa' => $this->submittedSwitch(isset($input['spa']) ? $input['spa'] : null),
            ],
        ];
    }

    /**
     * Re-check saved values before anything is printed on the storefront.
     *
     * Missing auto-track / SPA values default to on. An explicit 0 stays off.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, settings?: array<string, mixed>}
     */
    public function ready(array $input)
    {
        $domain = $this->normalizeDomain(isset($input['tracking_domain']) ? (string) $input['tracking_domain'] : '');
        $tenant = $this->normalizeId(isset($input['tenant_id']) ? (string) $input['tenant_id'] : '');
        $source = $this->normalizeId(isset($input['source_id']) ? (string) $input['source_id'] : '');

        if (!$domain['ok'] || !$tenant['ok'] || !$source['ok']) {
            return ['ok' => false];
        }

        return [
            'ok' => true,
            'settings' => [
                'tracking_domain' => $domain['value'],
                'tenant_id' => $tenant['value'],
                'source_id' => $source['value'],
                'identify' => $this->normalizeSwitch($input['identify'] ?? null, false),
                'auto_track' => $this->normalizeSwitch(isset($input['auto_track']) ? $input['auto_track'] : null, true),
                'spa' => $this->normalizeSwitch(isset($input['spa']) ? $input['spa'] : null, true),
            ],
        ];
    }

    /**
     * @return array{ok: true, value: string}|array{ok: false, error: string}
     */
    public function normalizeDomain($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return ['ok' => false, 'error' => 'domain_required'];
        }

        if (strlen($value) > self::DOMAIN_MAX_LENGTH || preg_match('/[\s@\\\\]/', $value)) {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'https') {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        if (!empty($parts['user']) || !empty($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        if ($path !== '' && $path !== '/') {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        $host = strtolower((string) $parts['host']);
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || $host[0] === '.' || substr($host, -1) === '.') {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        $port = '';
        if (isset($parts['port'])) {
            $portNumber = (int) $parts['port'];
            if ($portNumber < 1 || $portNumber > 65535) {
                return ['ok' => false, 'error' => 'domain_invalid'];
            }
            $port = ':' . $portNumber;
        }

        $normalized = 'https://' . $host . $port;
        if (strlen($normalized) > self::DOMAIN_MAX_LENGTH) {
            return ['ok' => false, 'error' => 'domain_invalid'];
        }

        return ['ok' => true, 'value' => $normalized];
    }

    /**
     * @return array{ok: true, value: string}|array{ok: false, error: string}
     */
    public function normalizeId($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return ['ok' => false, 'error' => 'required'];
        }

        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $value)) {
            return ['ok' => false, 'error' => 'invalid'];
        }

        return ['ok' => true, 'value' => strtolower($value)];
    }

    /**
     * @param mixed $value
     */
    public function normalizeSwitch($value, $default)
    {
        // null/'' means the value was never stored. Boolean false and 0 are an
        // explicit off, including after a previous normalizeSwitch() pass.
        if ($value === null || $value === '') {
            return (bool) $default;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === 'false' || $value === 'off') {
            return false;
        }

        return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on';
    }

    /**
     * @param mixed $value
     */
    public function submittedSwitch($value)
    {
        return $this->normalizeSwitch($value, false);
    }
}
