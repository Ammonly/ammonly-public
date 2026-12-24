<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use ValueError;

/**
 * Interned Flyweight Value Object representing an architectural tier of the Ammonly platform.
 *
 * Backed by `TierRegistry` (`profiles/<tier>/install.php` + `extensions/<ext>/tiers/<tier>/install.php`)
 * while preserving 100% `BackedEnum` API compatibility and strict reference identity (`$a === $b`).
 */
final class AppTier
{
    public const string PREFIX_PANEL = 'p_';
    public const string PREFIX_HELPDESK = 'h_';
    public const string PREFIX_CRM = 'c_';
    public const string PREFIX_SHOP = 's_';

    /** @var array<string, self> Interned flyweight pool keyed by canonical lowercase tier slug. */
    private static array $pool = [];

    private function __construct(public readonly string $value, public readonly string $name)
    {
    }

    public static function controlPlane(): self
    {
        $desc = TierRegistry::controlPlaneDescriptor();

        return $desc !== null ? self::intern($desc->name) : self::intern('panel');
    }

    public static function panel(): self { return self::controlPlane(); }
    public static function helpdesk(): self { return self::intern('helpdesk'); }
    public static function crm(): self { return self::intern('crm'); }
    public static function shop(): self { return self::intern('shop'); }

    public static function tryFrom(int|string $value): ?self
    {
        return (is_string($value) && $value !== '' && isset(TierRegistry::all()[$value]))
            ? self::intern($value)
            : null;
    }

    public static function from(int|string $value): self
    {
        return self::tryFrom($value) ?? throw new ValueError(
            sprintf('"%s" is not a valid backing value for tier %s', (string) $value, self::class)
        );
    }

    /** @return list<self> */
    public static function cases(): array
    {
        return array_map(static fn(string $slug): self => self::intern($slug), array_keys(TierRegistry::all()));
    }

    /** @return list<self> */
    public static function allTiers(): array
    {
        return self::cases();
    }

    public function descriptor(): TierDescriptor
    {
        return TierRegistry::descriptor($this->value)
            ?? TierDescriptor::fromManifestArray(['name' => $this->value]);
    }

    public function prefix(): string
    {
        return $this->descriptor()->prefix;
    }

    public const string HOST_COOKIE_PREFIX = '__Host-';
    private const string API_V1_PREFIX = '/api/v1/';

    public function sessionCookieName(): string
    {
        return $this->descriptor()->sessionCookie;
    }

    public function effectiveSessionCookieName(bool $isHttps = false, bool $useHostPrefix = true): string
    {
        $base = $this->sessionCookieName();

        return ($isHttps && $useHostPrefix && !str_starts_with($base, self::HOST_COOKIE_PREFIX))
            ? self::HOST_COOKIE_PREFIX . $base
            : $base;
    }

    public function matchesSessionCookieName(string $cookieName): bool
    {
        $base = $this->sessionCookieName();

        return $cookieName === $base || $cookieName === self::HOST_COOKIE_PREFIX . $base;
    }

    public function baseUri(?string $host = null): string
    {
        $trustedExplicitHost = ($host !== null && TrustedTierHostPolicy::isHostTrusted($host)) ? trim($host) : '';
        $targetHost = $host !== null
            ? $trustedExplicitHost
            : TrustedTierHostPolicy::resolveTrustedServerHost($_SERVER);

        return ($targetHost !== '' && self::tryFromHost($targetHost) === $this) ? '' : '/' . $this->folderName();
    }

    public function apiBaseUri(): string
    {
        return self::API_V1_PREFIX . $this->folderName();
    }

    public function usersTable(): string
    {
        return $this->descriptor()->usersTable;
    }

    /** @return list<string> */
    public static function allUsersTables(bool $includeAll = false): array
    {
        unset($includeAll);

        return array_map(static fn(self $tier): string => $tier->usersTable(), self::cases());
    }

    public static function isUsersTable(?string $tableName): bool
    {
        return $tableName !== null && in_array($tableName, self::allUsersTables(), true);
    }

    public function sessionsTable(): string
    {
        return $this->descriptor()->sessionsTable;
    }

    /** @return list<string> */
    public static function allSessionsTables(): array
    {
        return array_map(static fn(self $tier): string => $tier->sessionsTable(), self::cases());
    }

    public function menuTable(): string { return $this->prefix() . 'core_menu_records'; }
    public static function controlPlaneTiersTable(): string { return self::controlPlane()->prefix() . 'core_tiers'; }
    public function moduleTable(string $baseName): string { return $this->prefix() . 'mod_' . $baseName . '_records'; }
    public function moduleSubTable(string $baseName): string { return $this->prefix() . 'mod_' . $baseName; }
    public function coreTable(string $baseName): string { return $this->prefix() . 'core_' . $baseName; }
    public function relationTable(string $baseName): string { return $this->prefix() . 'rel_' . $baseName; }
    public function logsTable(string $baseName): string { return $this->prefix() . 'logs_' . $baseName . '_records'; }
    public function securityTable(string $baseName): string { return $this->prefix() . 'security_' . $baseName; }
    public function sysTable(string $baseName): string { return $this->prefix() . 'sys_' . $baseName; }
    public function demoTable(string $baseName): string { return $this->prefix() . 'demo_' . $baseName . '_records'; }

    public static function tryFromPrefix(string $prefix): ?self
    {
        $desc = TierRegistry::findByPrefix($prefix);
        return $desc !== null ? self::intern($desc->name) : null;
    }

    public static function fromPrefix(string $prefix): self
    {
        return self::requireFromPrefix($prefix);
    }

    public static function requireFromPrefix(string $prefix): self
    {
        return self::tryFromPrefix($prefix) ?? throw new ValueError(
            sprintf("Unknown tier table prefix '%s'.", $prefix)
        );
    }

    public static function fromPath(string $path): self
    {
        $normalized = '/' . ltrim(explode('#', explode('?', $path, 2)[0], 2)[0], '/');
        return self::resolveTierFromPrefixMatch($normalized) ?? self::controlPlane();
    }

    public static function requireFromProfile(string $profile): self
    {
        return self::tryFromProfile($profile) ?? throw new ValueError(
            sprintf("Unknown tier profile '%s'.", $profile)
        );
    }

    public static function requireFromTierId(int $id): self
    {
        return self::tryFromTierId($id) ?? throw new ValueError(
            sprintf('Unknown tier ID %d.', $id)
        );
    }

    private static function resolveTierFromPrefixMatch(string $normalized): ?self
    {
        $controlDesc = TierRegistry::controlPlaneDescriptor();
        $controlSlug = $controlDesc->name;
        foreach (TierRegistry::all() as $desc) {
            if ($desc->name === $controlSlug) {
                continue;
            }
            if (
                self::matchesSegment($normalized, '/' . $desc->folderName)
                || self::matchesSegment($normalized, self::API_V1_PREFIX . $desc->folderName)
            ) {
                return self::intern($desc->name);
            }
        }
        $cpFolder = $controlDesc->folderName;
        if (self::matchesSegment($normalized, '/' . $cpFolder)
            || self::matchesSegment($normalized, self::API_V1_PREFIX . $cpFolder)
        ) {
            return self::controlPlane();
        }

        return null;
    }

    private static function matchesSegment(string $normalized, string $prefix): bool
    {
        return $normalized === $prefix || str_starts_with($normalized, $prefix . '/');
    }

    public static function tryFromProfile(string $profile): ?self
    {
        $desc = TierRegistry::descriptor($profile);
        return $desc !== null ? self::intern($desc->name) : null;
    }

    public static function fromProfile(string $profile): self
    {
        return self::tryFromProfile($profile) ?? self::controlPlane();
    }

    public static function tryFromHost(string $host): ?self
    {
        $cleanHost = strtolower(trim(explode(':', $host)[0]));
        foreach ($cleanHost !== '' ? TierRegistry::all() : [] as $desc) {
            $seg = $desc->folderName;
            if (str_starts_with($cleanHost, $seg . '.') || str_contains($cleanHost, '.' . $seg . '.')) {
                return self::intern($desc->name);
            }
        }
        return null;
    }

    public function isControlPlane(): bool
    {
        return $this->hasCapability('control_plane') || $this->descriptor()->preset === 'control_plane';
    }

    public function supportsMultiTierManagement(): bool
    {
        return $this->hasCapability('multi_tier_management') || $this->isControlPlane();
    }

    public function isPanel(): bool { return $this->isControlPlane(); }

    public function isWorkloadTier(): bool { return !$this->isControlPlane(); }

    public function isStorefront(): bool { return $this->hasCapability('storefront'); }

    public function isCrm(): bool { return $this->hasCapability('crm'); }

    public function isHelpdesk(): bool { return $this->hasCapability('helpdesk'); }

    public function isShop(): bool { return $this->isStorefront() || $this->hasCapability('shop'); }

    public function defaultResidencyMode(): TierResidencyMode
    {
        return $this->isControlPlane()
            ? TierResidencyMode::ControlPlane
            : $this->descriptor()->residencyMode;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->descriptor()->capabilities;
    }

    public function hasCapability(string $capability): bool
    {
        return $this->descriptor()->hasCapability($capability);
    }

    public function allowsOperationalModule(string $moduleName): bool
    {
        return $this->descriptor()->allowsOperationalModule($moduleName);
    }

    public function displayName(): string
    {
        return $this->descriptor()->displayName;
    }

    public function label(): string
    {
        return $this->displayName();
    }

    public function description(): string
    {
        return $this->descriptor()->description;
    }

    public function iconClass(): string
    {
        return $this->descriptor()->iconClass;
    }

    public function folderName(): string
    {
        return $this->descriptor()->folderName;
    }

    public function route(): string
    {
        return $this->descriptor()->route;
    }

    public function usersLabel(): string
    {
        return 'Users';
    }

    public function usersModuleName(): string
    {
        return $this->descriptor()->usersModule;
    }

    public function profileName(): string
    {
        return $this->value;
    }

    public function tierId(): int
    {
        return $this->descriptor()->id;
    }

    public static function tryFromTierId(int $id): ?self
    {
        $desc = TierRegistry::findById($id);

        return $desc !== null ? self::intern($desc->name) : null;
    }

    public static function fromTierId(int $id): self
    {
        return self::tryFromTierId($id) ?? self::controlPlane();
    }

    public function defaultUsername(): string
    {
        return $this->value;
    }

    public function defaultEmail(): string
    {
        return $this->value . '@example.invalid';
    }

    private static function intern(string $canonicalSlug): self
    {
        return self::$pool[$canonicalSlug] ??= new self($canonicalSlug, self::toPascalCase($canonicalSlug));
    }

    private static function toPascalCase(string $slug): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $slug)));
    }
}
