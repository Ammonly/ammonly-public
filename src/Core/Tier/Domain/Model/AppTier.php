<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Represents the three core architectural tiers of the Ammonly ecosystem.
 *
 * Each tier operates autonomously with its own global table prefix, route scope,
 * dedicated authentication boundaries, and modular domain space:
 * - Panel ('p_'): Global administrative control plane (Tier 1).
 * - Helpdesk ('h_'): Customer service and ticket handling portal (Tier 2).
 * - Crm ('c_'): SaaS CRM business operations (Tier 3).
 *
 * @package App\Core\Tier\Domain\Model
 */
enum AppTier: string
{
    case Panel = 'panel';
    case Helpdesk = 'helpdesk';
    case Crm = 'crm';
    case Shop = 'shop';

    public const string PREFIX_PANEL = 'p_';
    public const string PREFIX_HELPDESK = 'h_';
    public const string PREFIX_CRM = 'c_';
    public const string PREFIX_SHOP = 's_';

    /**
     * Resolves the canonical database table prefix for this tier.
     *
     * @return string Two-character prefix with trailing underscore ('p_', 'h_', 'c_', or 's_').
     */
    public function prefix(): string
    {
        return match ($this) {
            self::Panel => self::PREFIX_PANEL,
            self::Helpdesk => self::PREFIX_HELPDESK,
            self::Crm => self::PREFIX_CRM,
            self::Shop => self::PREFIX_SHOP,
        };
    }

    /**
     * Returns the dedicated HTTP session cookie name for this tier.
     *
     * @return string Isolated session cookie name.
     */
    public function sessionCookieName(): string
    {
        return match ($this) {
            self::Panel => 'ammonly_panel_sess',
            self::Helpdesk => 'ammonly_helpdesk_sess',
            self::Crm => 'ammonly_crm_sess',
            self::Shop => 'ammonly_shop_sess',
        };
    }

    /**
     * Returns the base URI path segment for this tier.
     *
     * @param string|null $host Optional HTTP host header to evaluate.
     * @return string Path segment with leading slash ('/panel', '/helpdesk', '/crm') or empty string.
     */
    public function baseUri(?string $host = null): string
    {
        if ($host !== null) {
            $targetHost = TrustedTierHostPolicy::isHostTrusted($host) ? trim($host) : '';
        } else {
            $targetHost = TrustedTierHostPolicy::resolveTrustedServerHost($_SERVER);
        }

        return ($targetHost !== '' && self::tryFromHost($targetHost) === $this)
            ? ''
            : '/' . $this->folderName();
    }

    /**
     * Returns the versioned REST API base URI segment for this tier.
     *
     * @return string Versioned API path segment ('/api/v1/panel', '/api/v1/helpdesk', '/api/v1/crm').
     */
    public function apiBaseUri(): string
    {
        return '/api/v1/' . $this->folderName();
    }

    /**
     * Resolves the primary users table name for this tier.
     *
     * @return string Fully prefixed users table name.
     */
    public function usersTable(): string
    {
        return $this->prefix() . 'mod_users_records';
    }

    /**
     * Returns canonical users tables across all architectural tiers.
     *
     * @return list<string> Canonical users table names.
     */
    public static function allUsersTables(bool $includeAll = false): array
    {
        unset($includeAll);

        return [
            self::Panel->usersTable(),
            self::Helpdesk->usersTable(),
            self::Crm->usersTable(),
            self::Shop->usersTable(),
        ];
    }

    /**
     * Checks if given table is a known users table across any tier.
     *
     * @param string|null $tableName Table name to check.
     * @return bool True if table stores user identities.
     */
    public static function isUsersTable(?string $tableName): bool
    {
        return $tableName !== null && in_array(
            $tableName,
            self::allUsersTables(),
            true
        );
    }

    /**
     * Resolves the primary user sessions table name for this tier.
     *
     * @return string Fully prefixed user sessions table name.
     */
    public function sessionsTable(): string
    {
        return $this->prefix() . 'mod_user_sessions';
    }

    /**
     * Returns canonical user session tables across all architectural tiers.
     *
     * @return list<string> Canonical user session table names.
     */
    public static function allSessionsTables(): array
    {
        return [
            self::Panel->sessionsTable(),
            self::Helpdesk->sessionsTable(),
            self::Crm->sessionsTable(),
            self::Shop->sessionsTable(),
        ];
    }

    public function menuTable(): string { return $this->prefix() . 'core_menu_records'; }
    public function moduleTable(string $baseName): string { return $this->prefix() . 'mod_' . $baseName . '_records'; }
    public function coreTable(string $baseName): string { return $this->prefix() . 'core_' . $baseName; }
    public function relationTable(string $baseName): string { return $this->prefix() . 'rel_' . $baseName; }
    public function logsTable(string $baseName): string { return $this->prefix() . 'logs_' . $baseName . '_records'; }
    public function sysTable(string $baseName): string { return $this->prefix() . 'sys_' . $baseName; }
    public function demoTable(string $baseName): string { return $this->prefix() . 'demo_' . $baseName . '_records'; }

    /**
     * Attempts to resolve tier instance from table prefix.
     *
     * @param string $prefix Database table prefix ('p_', 'h_', 'c_', 's_').
     * @return self|null Resolved AppTier or null.
     */
    public static function tryFromPrefix(string $prefix): ?self
    {
        return match (rtrim($prefix, '_')) {
            'h'     => self::Helpdesk,
            'c'     => self::Crm,
            'p'     => self::Panel,
            's'     => self::Shop,
            default => null,
        };
    }

    public static function fromPrefix(string $prefix): self
    {
        return self::tryFromPrefix($prefix) ?? self::Panel;
    }

    /** Resolves tier instance from URI path. */
    public static function fromPath(string $path): self
    {
        $pathOnly = explode('#', explode('?', $path, 2)[0], 2)[0];
        $normalized = '/' . ltrim($pathOnly, '/');

        return self::resolveTierFromPrefixMatch($normalized) ?? self::Panel;
    }

    private static function resolveTierFromPrefixMatch(string $normalized): ?self
    {
        return match (true) {
            self::matchesSegment($normalized, '/shop') || self::matchesSegment($normalized, '/api/v1/shop')
                => self::Shop,
            self::matchesSegment($normalized, '/crm') || self::matchesSegment($normalized, '/api/v1/crm')
                => self::Crm,
            self::matchesSegment($normalized, '/helpdesk') || self::matchesSegment($normalized, '/api/v1/helpdesk')
                => self::Helpdesk,
            default => null,
        };
    }

    private static function matchesSegment(string $normalized, string $prefix): bool
    {
        return $normalized === $prefix || str_starts_with($normalized, $prefix . '/');
    }

    /**
     * Attempts to resolve tier instance from application profile name.
     */
    public static function tryFromProfile(string $profile): ?self
    {
        return match (strtolower(trim($profile))) {
            'shop', 'store', 'ecommerce' => self::Shop,
            'crm', 'user', 'client'      => self::Crm,
            'helpdesk', 'tenant'         => self::Helpdesk,
            'panel', 'admin', 'platform' => self::Panel,
            default                      => null,
        };
    }

    public static function fromProfile(string $profile): self
    {
        return self::tryFromProfile($profile) ?? self::Panel;
    }

    /**
     * Attempts to resolve tier instance from HTTP Host header.
     */
    public static function tryFromHost(string $host): ?self
    {
        $cleanHost = strtolower(trim(explode(':', $host)[0]));

        return match (true) {
            str_starts_with($cleanHost, 'shop.') || str_contains($cleanHost, '.shop.') => self::Shop,
            str_starts_with($cleanHost, 'helpdesk.') || str_contains($cleanHost, '.helpdesk.') => self::Helpdesk,
            str_starts_with($cleanHost, 'crm.') || str_contains($cleanHost, '.crm.') => self::Crm,
            str_starts_with($cleanHost, 'panel.') || str_contains($cleanHost, '.panel.') => self::Panel,
            default => null,
        };
    }

    public function isCrm(): bool { return $this === self::Crm; }
    public function isHelpdesk(): bool { return $this === self::Helpdesk; }
    public function isPanel(): bool { return $this === self::Panel; }
    public function isShop(): bool { return $this === self::Shop; }

    public function displayName(): string
    {
        return match ($this) {
            self::Panel => 'Panel',
            self::Helpdesk => 'Helpdesk',
            self::Crm => 'CRM',
            self::Shop => 'Shop',
        };
    }

    public function label(): string
    {
        return $this->displayName();
    }

    public function iconClass(): string
    {
        return match ($this) {
            self::Panel => 'bi bi-hdd-rack',
            self::Helpdesk => 'bi bi-headset',
            self::Crm => 'bi bi-building',
            self::Shop => 'bi bi-shop',
        };
    }

    public function folderName(): string
    {
        return match ($this) {
            self::Panel => 'panel',
            self::Helpdesk => 'helpdesk',
            self::Crm => 'crm',
            self::Shop => 'shop',
        };
    }

    public function usersLabel(): string
    {
        return 'Users';
    }

    public function usersModuleName(): string
    {
        return 'users';
    }

    public function profileName(): string
    {
        return match ($this) {
            self::Panel => 'panel',
            self::Helpdesk => 'helpdesk',
            self::Crm => 'crm',
            self::Shop => 'shop',
        };
    }

    public function tierId(): int
    {
        return match ($this) {
            self::Panel => 1,
            self::Helpdesk => 2,
            self::Crm => 3,
            self::Shop => 4,
        };
    }

    public static function tryFromTierId(int $id): ?self
    {
        return match ($id) {
            1 => self::Panel,
            2 => self::Helpdesk,
            3 => self::Crm,
            4 => self::Shop,
            default => null,
        };
    }

    public static function fromTierId(int $id): self
    {
        return self::tryFromTierId($id) ?? self::Panel;
    }

    public function defaultUsername(): string
    {
        return match ($this) {
            self::Panel => 'panel',
            self::Helpdesk => 'helpdesk',
            self::Crm => 'crm',
            self::Shop => 'shop',
        };
    }

    public function defaultEmail(): string
    {
        return match ($this) {
            self::Panel => 'panel@example.invalid',
            self::Helpdesk => 'helpdesk@example.invalid',
            self::Crm => 'crm@example.invalid',
            self::Shop => 'shop@example.invalid',
        };
    }

    /** @return list<self> */
    public static function allTiers(): array
    {
        return self::cases();
    }
}
