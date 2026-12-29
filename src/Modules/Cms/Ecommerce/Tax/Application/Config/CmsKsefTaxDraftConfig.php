<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Loads the temporary declarative Storefront Tax & KSeF FA(3) draft configuration
 * (`config/settings/shop_ksef_tax_draft.php` with fallback to `shop_ksef_tax_draft.example.php`).
 *
 * Ensures zero regional defaults, tax rates, or schema constants are hardcoded in `Shop` PHP classes
 * while full `Panel/CRM -> Shop` tax synchronization is pending.
 */
final readonly class CmsKsefTaxDraftConfig
{
    /** @var array<string, mixed> */
    private array $config;
    private string $projectRoot;

    /**
     * @param array<string, mixed>|null $overrides
     */
    public function __construct(?string $projectRoot = null, ?array $overrides = null)
    {
        $this->projectRoot = $projectRoot !== null && $projectRoot !== ''
            ? rtrim($projectRoot, '/\\')
            : dirname(__DIR__, 7);
        $base = self::loadFromDisk($this->projectRoot);
        $this->config = $overrides !== null ? array_replace_recursive($base, $overrides) : $base;
    }

    /**
     * @return array<string, string>
     */
    public function schema(): array
    {
        $raw = is_array($this->config['schema'] ?? null) ? $this->config['schema'] : [];
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = (string) $v;
        }

        return $out;
    }

    public function xsdFilePath(): string
    {
        $rel = $this->schema()['xsd_relative_path'] ?? 'resources/schemas/ksef/FA_3_v1-0E.xsd';

        return $this->projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    }

    public function cliffDate(): string
    {
        $elig = is_array($this->config['eligibility'] ?? null) ? $this->config['eligibility'] : [];

        return (string) ($elig['b2c_nip_receipt_cliff_date'] ?? '2027-01-01');
    }

    public function maxSimplifiedReceiptGross(): float
    {
        $elig = is_array($this->config['eligibility'] ?? null) ? $this->config['eligibility'] : [];

        return (float) ($elig['b2c_nip_receipt_max_gross'] ?? 450.0);
    }

    public function defaultValue(string $key): string
    {
        $defaults = is_array($this->config['defaults'] ?? null) ? $this->config['defaults'] : [];

        return trim((string) ($defaults[$key] ?? ''));
    }

    /**
     * @return array{fa3_code: string, net_node: string, vat_node: ?string}
     */
    public function resolveRateBucket(string $rawToken): array
    {
        $buckets = is_array($this->config['rate_buckets'] ?? null) ? $this->config['rate_buckets'] : [];
        $normalized = (string) preg_replace('/\s+/', ' ', strtoupper(trim($rawToken)));
        if (preg_match('/^(\d+)\.0+$/', $normalized, $m) === 1) {
            $normalized = $m[1];
        }
        $entry = $buckets[$normalized] ?? null;
        if (!is_array($entry) || empty($entry['fa3_code']) || empty($entry['net_node'])) {
            throw new InvalidArgumentException(sprintf(
                'Unmapped storefront tax token "%s" in shop_ksef_tax_draft configuration.',
                $rawToken
            ));
        }

        return [
            'fa3_code' => (string) $entry['fa3_code'],
            'net_node' => (string) $entry['net_node'],
            'vat_node' => isset($entry['vat_node']) && $entry['vat_node'] !== '' ? (string) $entry['vat_node'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadFromDisk(string $root): array
    {
        $candidates = [
            $root . '/config/settings/cms_ksef_tax_draft.php',
            $root . '/config/settings/cms_ksef_tax_draft.example.php',
            $root . '/config/settings/shop_ksef_tax_draft.php',
            $root . '/config/settings/shop_ksef_tax_draft.example.php',
        ];
        $target = null;
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $target = $candidate;
                break;
            }
        }
        if ($target === null) {
            return [];
        }
        $loaded = require $target;

        return is_array($loaded) ? $loaded : [];
    }
}
