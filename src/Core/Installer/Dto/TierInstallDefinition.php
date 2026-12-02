<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Installer\PostInstall\StorefrontBaselinePostInstallHook;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;

/**
 * Immutable Data Transfer Object defining a single architectural tier for installation.
 *
 * Loaded declaratively from `profiles/<tier>/install.php` or `extensions/<ext>/tiers/<tier>/install.php`.
 *
 * @package App\Core\Installer\Dto
 */
final readonly class TierInstallDefinition
{
    /**
     * @param int                                       $id               Numeric tier identifier.
     * @param string                                    $name             Canonical tier machine name.
     * @param string                                    $label            Human-readable display name.
     * @param string                                    $prefix           Database table prefix with trailing '_'.
     * @param string                                    $usersTable       Target users records table.
     * @param string                                    $sessionTable     Target active session storage table.
     * @param string                                    $sessionCookie    Dedicated HTTP cookie name.
     * @param array<string, mixed>                      $defaultUser      Default user identity template.
     * @param string                                    $sqlDir           Relative path to tier SQL directory.
     * @param list<string>                              $postInstallHooks PostInstallHookInterface class names.
     * @param string                                    $usersModuleName  Identity module machine name.
     * @param array<string, list<array<string, mixed>>> $seeds            Baseline domain seed definitions.
     * @param string|null                               $modulesDir       Optional relative path to tier Modules dir.
     * @param list<string>                              $modules          Allowed shared operational modules.
     * @param string                                    $preset           Tier capability preset code.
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
     * Instantiates DTO from raw configuration array.
     *
     * @param array<string, mixed> $config Raw configuration array from install.php.
     */
    public static function fromArray(array $config, ?string $manifestPath = null, ?string $rootDir = null): self
    {
        $desc = TierDescriptor::fromManifestArray($config, $manifestPath, $rootDir);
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

        $fallbackPreset = match (true) {
            $desc->hasCapability('control_plane') => 'control_plane',
            $desc->hasCapability('storefront') => 'storefront',
            default => 'workload',
        };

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
            modules: \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::modules($desc),
            preset: (string) (get_object_vars($desc)['preset'] ?? $fallbackPreset),
        );
    }

    /**
     * @return list<class-string>
     */
    private static function defaultPostInstallHooks(TierDescriptor $descriptor): array
    {
        $hooks = [
            TierApiMethodsPostInstallHook::class,
            ProfilePermissionsPostInstallHook::class,
        ];
        $preset = (string) (get_object_vars($descriptor)['preset'] ?? '');
        if ($preset === 'storefront' || $descriptor->hasCapability('storefront')) {
            $hooks[] = StorefrontBaselinePostInstallHook::class;
        }
        $hooks[] = BuiltInApiAccountsPostInstallHook::class;
        $hooks[] = TierUiPluginsBaselineSeeder::class;

        return $hooks;
    }
}
