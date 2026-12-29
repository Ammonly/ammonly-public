<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Pure domain service resolving per-tier price display mode (`gross | net | gross_only | net_only`, `#122`)
 * and enforcing locked `*_only` modes against client cookie overrides.
 */
final readonly class TierPriceDisplayModeResolver
{
    public const string KEY = 'price_display_mode';
    public const string MODE_GROSS = 'gross';
    public const string MODE_NET = 'net';
    public const string MODE_GROSS_ONLY = 'gross_only';
    public const string MODE_NET_ONLY = 'net_only';
    public const string COOKIE_NAME = 'ammonly_price_mode';

    /** @var list<string> */
    public const array ALLOWED_MODES = [
        self::MODE_GROSS,
        self::MODE_NET,
        self::MODE_GROSS_ONLY,
        self::MODE_NET_ONLY,
    ];

    /** @var list<string> */
    public const array PRICE_CONSUMER_MODULES = [
        'cms_products',
        'cms_services',
        'products',
        'services',
        'quotes',
        'orders',
        'invoices',
        'contracts',
    ];

    public static function normalizeSetting(?string $raw): string
    {
        $clean = strtolower(trim((string) $raw));

        return in_array($clean, self::ALLOWED_MODES, true) ? $clean : self::MODE_GROSS;
    }

    public static function isLocked(string $settingMode): bool
    {
        $norm = self::normalizeSetting($settingMode);

        return $norm === self::MODE_GROSS_ONLY || $norm === self::MODE_NET_ONLY;
    }

    public static function defaultDisplayMode(string $settingMode): string
    {
        $norm = self::normalizeSetting($settingMode);

        return ($norm === self::MODE_NET || $norm === self::MODE_NET_ONLY)
            ? self::MODE_NET
            : self::MODE_GROSS;
    }

    public static function resolveEffectiveMode(
        string $settingMode,
        ?string $cookieMode = null,
        bool $denyPrefCookies = false
    ): string {
        $norm = self::normalizeSetting($settingMode);
        if (self::isLocked($norm)) {
            return self::defaultDisplayMode($norm);
        }
        if (!$denyPrefCookies) {
            $cleanCookie = strtolower(trim((string) $cookieMode));
            if ($cleanCookie === self::MODE_GROSS || $cleanCookie === self::MODE_NET) {
                return $cleanCookie;
            }
        }

        return self::defaultDisplayMode($norm);
    }

    /**
     * @param array<string, mixed> $cookies
     * @return array{
     *     setting: string,
     *     default_mode: string,
     *     effective_mode: string,
     *     is_locked: bool,
     *     is_net: bool,
     *     show_secondary: bool
     * }
     */
    public static function fromCookies(
        string $settingMode,
        array $cookies = [],
        bool $denyPrefCookies = false
    ): array {
        $norm = self::normalizeSetting($settingMode);
        $rawCookie = $cookies[self::COOKIE_NAME] ?? null;
        $cookieMode = is_string($rawCookie) ? $rawCookie : null;
        $effective = self::resolveEffectiveMode($norm, $cookieMode, $denyPrefCookies);
        $locked = self::isLocked($norm);

        return [
            'setting'        => $norm,
            'default_mode'   => self::defaultDisplayMode($norm),
            'effective_mode' => $effective,
            'is_locked'      => $locked,
            'is_net'         => $effective === self::MODE_NET,
            'show_secondary' => !$locked,
        ];
    }

    public static function defaultTierHasPriceConsumer(string $tierCode): bool
    {
        $desc = TierRegistry::descriptor($tierCode);
        if ($desc === null) {
            return false;
        }
        if (
            $desc->hasCapability('control_plane')
            || $desc->hasCapability('cms')
            || $desc->hasCapability('commerce_catalog')
        ) {
            return true;
        }

        return array_intersect(self::PRICE_CONSUMER_MODULES, $desc->modules) !== [];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public static function enrichCatalogItem(array $item, bool $consumerActive): array
    {
        if (($item['key'] ?? '') !== self::KEY) {
            return $item;
        }
        $item['consumer_active'] = $consumerActive;
        if (!$consumerActive) {
            $item['can_edit'] = false;
            $item['inactive_hint'] = 'inactive_no_pricing_module_hint';
        }

        return $item;
    }
}
