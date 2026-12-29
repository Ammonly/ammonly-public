<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook;
use App\Core\Installer\PostInstall\CmsBaselinePostInstallHook;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierManifestModuleDiscoverer;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Immutable Data Transfer Object defining a single architectural tier for installation.
 *
 * Loaded declaratively from `config/tiers.php`, `profiles/<tier>/install.php`,
 * or `extensions/<ext>/tiers/<tier>/install.php`.
 *
 * @package App\Core\Installer\Dto
 */
final readonly class TierInstallDefinition
{
    /**
     * @param list<string>                              $postInstallHooks
     * @param array<string, mixed>                      $defaultUser
     * @param array<string, list<array<string, mixed>>> $seeds
     * @param list<string>                              $modules
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $label,
        public string $prefix,
        public string $usersTable,
        public string $sessionTable,
        public string $sessionCookie,
        public array $defaultUser,
        public string $sqlDir,
        public array $postInstallHooks = [],
        public string $usersModuleName = 'users',
        public array $seeds = [],
        public ?string $modulesDir = null,
        public array $modules = [],
        public string $preset = 'workload',
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config, ?string $manifestPath = null, ?string $rootDir = null): self
    {
        $effectiveRoot = TierRegistry::getRootDir($rootDir);
        if (!isset($config['name']) || trim((string) $config['name']) === '') {
            $fallbackDesc = TierRegistry::findById(
                is_numeric($config['id'] ?? null) ? (int) $config['id'] : 1,
                $rootDir
            );
            if ($fallbackDesc !== null) {
                $config['name'] = $fallbackDesc->name;
                $config['label'] ??= $fallbackDesc->displayName;
            }
        }
        $enriched = TierManifestModuleDiscoverer::enrichManifestModules(
            $config,
            $manifestPath ?? ($effectiveRoot . '/config/tiers.php'),
            $effectiveRoot,
            TierRegistry::defaultRepositoryRoot()
        );
        $desc = TierDescriptor::fromManifestArray($enriched, $manifestPath, $rootDir);
        $module = (string) ($config['users_module'] ?? '');
        if ($module === '') {
            $module = AppTier::tryFromProfile($desc->name)?->usersModuleName() ?? $desc->usersModule;
        }
        $customHooks = (array) ($config['post_install'] ?? $config['post_install_hooks'] ?? []);
        $mergedHooks = array_values(array_unique([
            ...self::defaultPostInstallHooks($desc),
            ...array_values(array_filter(
                $customHooks,
                static fn(mixed $h): bool => is_string($h) && trim($h) !== ''
            )),
        ]));

        return new self(
            id: $desc->id,
            name: $desc->name,
            label: $desc->label,
            prefix: $desc->prefix,
            usersTable: (string) ($config['users_table'] ?? $desc->usersTable),
            sessionTable: (string) ($config['session_table'] ?? $desc->sessionsTable),
            sessionCookie: (string) ($config['session_cookie'] ?? $desc->sessionCookie),
            defaultUser: $desc->defaultUser,
            sqlDir: $desc->sqlDir,
            postInstallHooks: $mergedHooks,
            usersModuleName: $module,
            seeds: $desc->seeds,
            modulesDir: $desc->modulesDir,
            modules: $desc->modules,
            preset: $desc->preset,
        );
    }

    /** @return list<class-string> */
    private static function defaultPostInstallHooks(TierDescriptor $descriptor): array
    {
        $hooks = [
            TierApiMethodsPostInstallHook::class,
            ProfilePermissionsPostInstallHook::class,
        ];
        if ($descriptor->preset === 'cms' || $descriptor->hasCapability('cms')) {
            $hooks[] = CmsBaselinePostInstallHook::class;
        }
        $hooks[] = BuiltInApiAccountsPostInstallHook::class;
        $hooks[] = TierUiPluginsBaselineSeeder::class;

        return $hooks;
    }
}
