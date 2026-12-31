<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierManifestModuleDiscoverer;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Central Single Source of Truth enforcing tier capability and operational module boundaries
 * uniformly across all tiers — including `Panel` (`control_plane`), workload tiers, and custom tiers.
 */
final readonly class TierAccessPolicy
{
    /** @var array<string, string> Canonical module slug aliases shared across tiers. */
    private const array GLOBAL_MODULE_ALIASES = [
        'system_users' => 'users', 'structure' => 'system_structure', 'pages' => 'cms_pages',
        'menu' => 'system_menu', 'modules' => 'system_modules', 'fields' => 'system_fields',
        'sections' => 'system_sections', 'filters' => 'system_filters', 'picklists' => 'system_picklists',
        'tags' => 'system_tags', 'uitypes' => 'system_uitypes', 'prefixes' => 'system_prefixes',
        'actions' => 'system_actions', 'profiles' => 'system_profiles', 'access' => 'system_access',
        'relations_1m' => 'system_relations_1m', 'relations_mm' => 'system_relations_mm',
        'relations_grid' => 'system_relations_grid', 'widgets' => 'system_widgets',
        'widgets_layout' => 'layout_widgets', 'system_widgets_layout' => 'layout_widgets',
        'settings' => 'settings_parameters', 'platform_settings' => 'settings_parameters',
        'cron' => 'automation_cron', 'queue' => 'automation_queue',
        'instances' => 'server_instances', 'serverinstances' => 'server_instances',
        'system_instances' => 'server_instances', 'system_view_templates' => 'view_templates',
        'about' => 'about_licenses', 'system_logs' => 'logs_api', 'systemlogs' => 'logs_api',
        'usermailboxes' => 'user_mailboxes', 'mail' => 'webmail', 'accounts' => 'companies',
    ];

    /** @var array<string, string> CMS/E-Commerce module aliases mapped on `cms` capability tiers. */
    private const array CMS_MODULE_ALIASES = [
        'orders' => 'cms_orders', 'order' => 'cms_orders', 'cart' => 'cms_cart',
        'checkout' => 'cms_checkout', 'products' => 'cms_products', 'services' => 'cms_services',
        'shop' => 'cms_catalog', 'store' => 'cms_catalog', 'product_variants' => 'cms_products',
        'product_attributes' => 'cms_products', 'product_media' => 'cms_products',
    ];

    /** @var list<string> API path prefixes restricted strictly to `control_plane` tiers. */
    private const array CONTROL_PLANE_API_PREFIXES = [
        '/api/v1/admin/', '/api/v1/system/', '/api/v1/profiles', '/api/v1/debugging',
        '/api/v1/security/sharing-policies', '/api/v1/security/lockouts', '/api/v1/administrators',
        '/api/v1/sync', '/api/v1/instance', '/api/v1/about', '/api/v1/audit', '/api/v1/cron',
        '/api/v1/layout', '/api/v1/structure', '/api/v1/access', '/api/v1/server/instances',
        '/api/v1/server-dns', '/api/v1/settings',
    ];

    /** @var list<string> API path prefixes restricted to `control_plane` or `commerce_catalog` tiers. */
    private const array COMMERCE_API_PREFIXES = [
        '/api/v1/tax', '/api/v1/currencies', '/api/v1/line-items', '/api/v1/discounts',
        '/api/v1/quotes', '/api/v1/inquiries', '/api/v1/carts', '/api/v1/logistics',
    ];

    /** @var list<string> Exact sales/pricing conversion endpoints restricted to `sales_conversions`. */
    private const array SALES_CONVERSION_EXACT_ROUTES = [
        '/api/v1/quotes/convert-to-order',
        '/api/v1/line-items/calculate',
    ];

    public static function hasCapability(AppTier $tier, string $capability): bool
    {
        $desc = TierRegistry::descriptor($tier->value);
        $direct = $desc !== null ? $desc->hasCapability($capability) : ($capability === 'company_isolation');

        return $direct || (
            ($capability === 'commerce_catalog' || $capability === 'sales_conversions')
            && $desc !== null
            && $desc->hasCapability('sales')
        );
    }

    public static function hasCompanyIsolationForContext(PermissionContext $ctx): bool
    {
        return self::hasCompanyIsolationForTierId($ctx->actorTierId);
    }

    /** Fails closed (`true`) when a positive tier ID has no registered descriptor. */
    public static function hasCompanyIsolationForTierId(?int $tierId): bool
    {
        if ($tierId === null || $tierId <= 0) {
            return false;
        }
        $tier = AppTier::tryFromTierId($tierId);

        return $tier === null || self::hasCapability($tier, 'company_isolation');
    }

    /** Fails closed (`true`) when a table prefix has no registered tier descriptor. */
    public static function hasCompanyIsolationForPrefix(string $prefix): bool
    {
        if (trim($prefix) === '') {
            return false;
        }
        $tier = AppTier::tryFromPrefix($prefix);

        return $tier === null || self::hasCapability($tier, 'company_isolation');
    }

    /** Evaluates `company_isolation` capability from a physical SQL table name's registered tier prefix. */
    public static function hasCompanyIsolationForTable(string $tableName): bool
    {
        $prefix = TierRegistry::extractTablePrefix($tableName);

        return $prefix !== null && self::hasCompanyIsolationForPrefix($prefix);
    }

    public static function allowsModule(AppTier $tier, string $moduleSlug, ?string $projectRoot = null): bool
    {
        $desc = TierRegistry::descriptor($tier->value, $projectRoot);

        return $desc !== null && $desc->allowsOperationalModule($moduleSlug);
    }

    public static function canManageSystemMetadata(AppTier $tier): bool
    {
        return self::hasCapability($tier, 'control_plane');
    }

    public static function isControlPlaneApiEndpoint(string $normalizedPath): bool
    {
        $fn = static fn(string $p): bool => str_starts_with($normalizedPath, $p);

        return array_any(self::CONTROL_PLANE_API_PREFIXES, $fn);
    }

    public static function isApiEndpointAllowedForTier(AppTier $tier, string $normalizedPath): bool
    {
        $salesConversionRx = '#^/api/v1/(?:inquiries/\d+/convert-to-opportunity'
            . '|carts/\d+/convert/|orders/\d+/generate-invoice)#';
        if (in_array($normalizedPath, self::SALES_CONVERSION_EXACT_ROUTES, true)
            || preg_match($salesConversionRx, $normalizedPath) === 1
        ) {
            return self::hasCapability($tier, 'sales_conversions');
        }
        if (self::canManageSystemMetadata($tier)) { return true; }
        $invoiceMutationRx = '#^/api/v1/invoices/\d+/(?!visualization$)#';
        $isCommerce = preg_match($invoiceMutationRx, $normalizedPath) === 1 || array_any(
            self::COMMERCE_API_PREFIXES,
            static fn(string $p): bool => str_starts_with($normalizedPath, $p)
        );

        return !self::isControlPlaneApiEndpoint($normalizedPath)
            && (self::hasCapability($tier, 'commerce_catalog') || !$isCommerce);
    }

    public static function resolveCanonicalModuleSlug(AppTier $tier, string $rawModuleName): string
    {
        $slug = str_replace('-', '_', strtolower(trim($rawModuleName)));
        if (str_contains($slug, '.')) {
            $slug = substr($slug, (int) strpos($slug, '.') + 1);
        }
        $isCmsTier = self::hasCapability($tier, 'cms');
        if ($isCmsTier && isset(self::CMS_MODULE_ALIASES[$slug])) {
            return self::CMS_MODULE_ALIASES[$slug];
        }

        return (!$isCmsTier && $slug === 'order') ? 'orders' : (self::GLOBAL_MODULE_ALIASES[$slug] ?? $slug);
    }

    /** Evaluates whether `$moduleName` is operationally active on `$tier` (including `Panel`). */
    public static function isModuleOperationalOnTier(
        AppTier $tier, string $moduleName, ?PDO $pdo = null, ?AppTier $issuerTier = null,
    ): bool {
        $raw = strtolower(trim($moduleName));
        if ($raw === '' || str_contains($raw, '/') || self::violatesExplicitTierPrefix($tier, $raw)) {
            return false;
        }
        $canonical = self::resolveCanonicalModuleSlug($tier, $raw);
        $isControlPlane = self::canManageSystemMetadata($tier);
        $effectiveControlPlane = $isControlPlane
            || ($issuerTier !== null && self::canManageSystemMetadata($issuerTier));
        if (
            (!$isControlPlane && self::isStrictlyControlPlaneOnly($raw, $canonical, $pdo))
            || (!$effectiveControlPlane && self::isRestrictedToControlPlane($raw, $canonical, $pdo)
                && !self::isDeclaredForTier($tier, $raw, $canonical))
        ) {
            return false;
        }

        return $pdo !== null
            ? self::evaluateWithDatabase($tier, $raw, $canonical, $effectiveControlPlane, $pdo)
            : self::matchesDeclarativeAllowance($tier, $raw, $canonical, $effectiveControlPlane, null);
    }

    private static function isStrictlyControlPlaneOnly(string $raw, string $canonical, ?PDO $pdo): bool
    {
        return SqlModuleCatalogReader::isControlPlaneOnlyModule($canonical, $pdo)
            || ($raw !== $canonical && SqlModuleCatalogReader::isControlPlaneOnlyModule($raw, $pdo));
    }

    private static function violatesExplicitTierPrefix(AppTier $tier, string $raw): bool
    {
        if (!str_contains($raw, '.')) {
            return false;
        }
        [$tierPrefix] = explode('.', $raw, 2);
        $explicitTier = AppTier::tryFromProfile($tierPrefix);

        return $explicitTier !== null && $explicitTier !== $tier && !self::canManageSystemMetadata($tier);
    }

    /** A catalog-declared multi-tier module runs on its tier even if the panel also lists it as configuration. */
    private static function isDeclaredForTier(AppTier $tier, string $raw, string $canonical): bool
    {
        $declared = static fn(string $name): bool
            => in_array($tier->tierId(), BootstrapModuleCatalogConfig::resolveMultiTierIds($name), true);

        return $declared($canonical) || ($raw !== $canonical && $declared($raw));
    }

    private static function isRestrictedToControlPlane(string $raw, string $canonical, ?PDO $pdo): bool
    {
        return SqlModuleCatalogReader::isControlPlaneOnlyModule($canonical, $pdo)
            || SqlModuleCatalogReader::isConfigurationModule($canonical, $pdo)
            || ($raw !== $canonical && (
                SqlModuleCatalogReader::isControlPlaneOnlyModule($raw, $pdo)
                || SqlModuleCatalogReader::isConfigurationModule($raw, $pdo)
            ));
    }

    private static function evaluateWithDatabase(
        AppTier $tier, string $raw, string $canonical, bool $isControlPlane, PDO $pdo,
    ): bool {
        $prefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $querySlug = str_contains($raw, '.') ? substr($raw, (int) strpos($raw, '.') + 1) : $raw;
        if (!SqlModuleCatalogReader::isRealDriver($pdo)) {
            $mockAllowed = SqlModuleCatalogReader::resolveAllowedTiersForModule($querySlug, $pdo, $prefix);

            return in_array($tier->tierId(), $mockAllowed, true)
                || ($isControlPlane && self::isRestrictedToControlPlane($raw, $canonical, $pdo));
        }
        $allowed = SqlModuleCatalogReader::resolveAllowedTiersForModule($canonical, $pdo, $prefix);
        if (!in_array($tier->tierId(), $allowed, true) && $tier->prefix() !== $prefix) {
            $tierAllowed = SqlModuleCatalogReader::resolveAllowedTiersForModule($canonical, $pdo, $tier->prefix());
            $allowed = array_values(array_unique([...$allowed, ...$tierAllowed]));
        }

        return in_array($tier->tierId(), $allowed, true)
            || self::matchesDeclarativeAllowance($tier, $raw, $canonical, $isControlPlane, $pdo);
    }

    private static function matchesDeclarativeAllowance(
        AppTier $tier, string $raw, string $canonical, bool $isControlPlane, ?PDO $pdo,
    ): bool {
        return self::allowsModule($tier, $canonical)
            || self::allowsModule($tier, $raw)
            || self::isDeclaredForTier($tier, $raw, $canonical)
            || TierRegistry::ownsTierModule($tier->value, $canonical)
            || ($isControlPlane && self::isRestrictedToControlPlane($raw, $canonical, $pdo));
    }

    public static function isManifestCompatibleWithProfile(
        CrudModuleManifestInterface $manifest, string $moduleDir, string $projectRoot, string $profile,
    ): bool {
        $targetTier = AppTier::fromProfile($profile);
        $modSlug = self::resolveCanonicalModuleSlug($targetTier, $manifest->getName());
        $sysList = BootstrapModuleCatalogConfig::getStringList('workload_system_modules');
        $isOwnTierUsers = $modSlug === 'users' && AppTier::tryFromProfile($manifest->getTier()) === $targetTier;
        $isWorkloadSys = $targetTier->isWorkloadTier() && (in_array($modSlug, $sysList, true) || $isOwnTierUsers);
        if (!self::canManageSystemMetadata($targetTier) && $manifest->isConfiguration() && !$isWorkloadSys) {
            return false;
        }
        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $normDir = str_replace('\\', '/', $moduleDir);
        $rel = ltrim(str_starts_with($normDir, $normRoot) ? substr($normDir, strlen($normRoot)) : $normDir, '/');
        if (!self::isCoreThreeLevelTierAllowed($manifest, $rel, $targetTier, $projectRoot, $isWorkloadSys)) {
            return false;
        }

        return match (true) {
            preg_match('#^(?:extensions/[^/]+/tiers|profiles)/([^/]+)/Modules/#i', $rel, $tm) === 1 =>
                strtolower($tm[1]) === $targetTier->value,
            str_starts_with($rel, 'extensions/') =>
                self::isExtensionOverlayCompatible($manifest, $rel, $targetTier, $modSlug),
            TierRegistry::discoverPhysical($projectRoot) === [] =>
                self::isSyntheticManifestCompatible($manifest, $rel, $targetTier, $modSlug),
            self::canManageSystemMetadata($targetTier) =>
                $manifest->isConfiguration()
                || self::allowsModule($targetTier, $modSlug, $projectRoot)
                || ProfileAllowListMatcher::isAllowed($manifest->getAllowedProfiles(), $targetTier->value, false),
            default => $isWorkloadSys || self::isCoreWorkloadManifestCompatible($manifest, $rel, $targetTier, $modSlug),
        };
    }

    private static function isCoreThreeLevelTierAllowed(
        CrudModuleManifestInterface $manifest, string $rel, AppTier $targetTier, string $projectRoot, bool $isSys,
    ): bool {
        $folderDesc = (!$isSys && preg_match('#^src/Modules/([^/]+)/[^/]+/[^/]+#', $rel, $m) === 1)
            ? TierRegistry::descriptor(strtolower($m[1]), $projectRoot)
            : null;
        if ($folderDesc === null || $folderDesc->name === $targetTier->value) {
            return true;
        }
        $explicit = self::filterNonWildcardProfiles($manifest->getAllowedProfiles());
        $explicitlyAllowed = $explicit !== []
            && ProfileAllowListMatcher::isAllowed($explicit, $targetTier->value, false);
        $rawSlug = strtolower(trim($manifest->getName()));
        $hasOwn = $projectRoot !== ''
            && TierManifestModuleDiscoverer::tierHasOwnCoreManifest($projectRoot, $targetTier->value, $rawSlug);

        return $hasOwn
            ? ($targetTier->isControlPlane() && $explicitlyAllowed)
            : ($targetTier->isControlPlane()
                || $explicitlyAllowed
                || ($folderDesc->hasCapability('control_plane')
                    && self::allowsModule($targetTier, $rawSlug, $projectRoot)));
    }

    private static function isExtensionOverlayCompatible(
        CrudModuleManifestInterface $manifest, string $rel, AppTier $targetTier, string $modSlug,
    ): bool {
        $explicit = self::filterNonWildcardProfiles($manifest->getAllowedProfiles());
        if ($explicit !== []) {
            return ProfileAllowListMatcher::isAllowed($explicit, $targetTier->value, false);
        }
        if (self::allowsModule($targetTier, $modSlug)) {
            return true;
        }

        return match (true) {
            str_contains($rel, '/Modules/Panel/'),
            str_contains($rel, '/Modules/Admin/'),
            str_contains($rel, '/Modules/Platform/') => self::canManageSystemMetadata($targetTier),
            str_contains($rel, '/Modules/Cms/') => self::hasCapability($targetTier, 'cms'),
            str_contains($rel, '/Modules/User/'),
            str_contains($rel, '/Modules/Workspace/') => $targetTier->hasCapability('workspace'),
            default => self::canManageSystemMetadata($targetTier),
        };
    }

    private static function isSyntheticManifestCompatible(
        CrudModuleManifestInterface $manifest, string $rel, AppTier $targetTier, string $modSlug,
    ): bool {
        $explicit = self::filterNonWildcardProfiles($manifest->getAllowedProfiles());
        if ($explicit !== []) {
            return ProfileAllowListMatcher::isAllowed($explicit, $targetTier->value, false);
        }

        return self::allowsModule($targetTier, $modSlug)
            || (self::canManageSystemMetadata($targetTier) && $manifest->isConfiguration())
            || (!str_contains($rel, '/Modules/Panel/') && !str_contains($rel, '/Modules/Admin/'))
            || self::canManageSystemMetadata($targetTier);
    }

    private static function isCoreWorkloadManifestCompatible(
        CrudModuleManifestInterface $manifest, string $rel, AppTier $targetTier, string $modSlug,
    ): bool {
        if (!self::allowsModule($targetTier, $modSlug)) {
            return false;
        }
        $manifestTier = AppTier::tryFromProfile($manifest->getTier());
        if ($manifestTier !== null && $manifestTier->hasCapability('company_isolation')) {
            return $targetTier->hasCapability('company_isolation');
        }

        return !($targetTier->hasCapability('company_isolation')
                && (str_contains($rel, '/Modules/Workspace/') || str_contains($rel, '/Modules/User/')))
            || ProfileAllowListMatcher::isAllowed($manifest->getAllowedProfiles(), $targetTier->value, false);
    }

    /** @param list<string> $allowed @return list<string> */
    private static function filterNonWildcardProfiles(array $allowed): array
    {
        return array_values(array_filter(
            $allowed,
            static fn(string $p): bool => !in_array(strtolower(trim($p)), ['', 'all', '*'], true)
        ));
    }
}
