<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable declarative metadata descriptor for an architectural tier (`config/tiers.php` or extension tier).
 *
 * @package App\Core\Tier\Domain\Model
 */
final readonly class TierDescriptor
{
    /**
     * @param list<string>                              $capabilities
     * @param list<string>                              $aliases
     * @param array<string, mixed>                      $defaultUser
     * @param list<string>                              $postInstallHooks
     * @param array<string, list<array<string, mixed>>> $seeds
     * @param list<string>                              $modules
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $label,
        public string $displayName,
        public string $prefix,
        public string $iconClass,
        public string $route,
        public string $folderName,
        public string $usersTable,
        public string $usersModule,
        public string $sessionsTable,
        public string $sessionCookie,
        public string $sqlDir,
        public ?string $modulesDir = null,
        public ?string $extensionDir = null,
        public string $description = '',
        public array $capabilities = [],
        public array $aliases = [],
        public array $defaultUser = [],
        public array $postInstallHooks = [],
        public array $seeds = [],
        public bool $isExtensionTier = false,
        public array $modules = [],
        public string $preset = 'workload',
        public TierResidencyMode $residencyMode = TierResidencyMode::Persistent,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromManifestArray(
        array $config,
        ?string $manifestFile = null,
        ?string $rootDir = null,
    ): self {
        $rawId = is_numeric($config['id'] ?? null) ? (int) $config['id'] : 1;
        $id = $rawId >= 1 ? $rawId : 1;
        $rawName = strtolower(trim((string) ($config['name'] ?? ('t' . $id))));
        $name = $rawName !== '' ? $rawName : ('t' . $id);
        $defaultPrefix = 't' . $id . '_';
        $rawPrefix = trim((string) ($config['prefix'] ?? $defaultPrefix));
        $cleanPrefix = rtrim(strtolower($rawPrefix !== '' ? $rawPrefix : $defaultPrefix), '_');
        $prefix = ($cleanPrefix !== '' ? $cleanPrefix : ('t' . $id)) . '_';
        $label = trim((string) ($config['label'] ?? ucfirst($name)));
        $displayName = trim((string) ($config['display_name'] ?? $label));
        $icon = trim((string) ($config['icon'] ?? ($config['icon_class'] ?? 'bi bi-layers')));
        $rawRoute = trim((string) ($config['route'] ?? ('/' . $name)));
        $folder = trim($rawRoute, '/');
        $folderName = $folder !== '' ? $folder : $name;
        $route = '/' . $folderName;

        [$isExt, $extDir, $sqlDir, $modulesDir] = self::resolveDirectories(
            $config,
            $name,
            $manifestFile,
            $rootDir
        );
        [$capabilities, $aliases, $hooks, $modules, $preset] = self::resolveNormalizedLists($config, $name);
        $residencyMode = self::resolveResidencyMode($config, $preset, $capabilities);

        return new self(
            id: $id,
            name: $name,
            label: $label !== '' ? $label : ucfirst($name),
            displayName: $displayName !== '' ? $displayName : ucfirst($name),
            prefix: $prefix,
            iconClass: $icon !== '' ? $icon : 'bi bi-layers',
            route: $route,
            folderName: $folderName,
            usersTable: (string) ($config['users_table'] ?? ($prefix . 'mod_users_records')),
            usersModule: trim((string) ($config['users_module'] ?? 'users')) ?: 'users',
            sessionsTable: (string) ($config['session_table'] ?? ($prefix . 'mod_user_sessions')),
            sessionCookie: (string) ($config['session_cookie'] ?? ('ammonly_' . $name . '_sess')),
            sqlDir: $sqlDir,
            modulesDir: $modulesDir,
            extensionDir: $extDir,
            description: trim((string) ($config['description'] ?? $label)),
            capabilities: $capabilities,
            aliases: $aliases,
            defaultUser: is_array($config['default_user'] ?? null) ? $config['default_user'] : [],
            postInstallHooks: $hooks,
            seeds: is_array($config['seeds'] ?? null) ? $config['seeds'] : [],
            isExtensionTier: $isExt,
            modules: $modules,
            preset: $preset,
            residencyMode: $residencyMode,
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>, 4: string}
     */
    private static function resolveNormalizedLists(array $config, string $name): array
    {
        $rawCaps = self::normalizeLowerStringList((array) ($config['capabilities'] ?? []));
        $preset = self::resolvePreset($config, $rawCaps);
        $defaultCaps = match ($preset) {
            'control_plane' => ['control_plane', 'multi_tier_management'],
            'cms'           => ['workload', 'cms'],
            default         => ['workload'],
        };
        $capabilities = array_values(array_unique([...$defaultCaps, ...$rawCaps]));
        $aliases = array_values(array_filter(
            self::normalizeLowerStringList((array) ($config['aliases'] ?? [])),
            static fn(string $a): bool => $a !== $name
        ));
        $hooks = array_values(array_filter(
            (array) ($config['post_install'] ?? []),
            static fn(mixed $h): bool => is_string($h) && $h !== ''
        ));
        $shared = is_array($config['shared_modules'] ?? null)
            ? self::normalizeLowerStringList($config['shared_modules'])
            : [];
        $modules = is_array($config['modules'] ?? null)
            ? array_values(array_unique([...self::normalizeLowerStringList($config['modules']), ...$shared]))
            : array_values(array_unique(['dashboard', ...$shared]));

        return [$capabilities, $aliases, $hooks, $modules, $preset];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string>         $capabilities
     */
    private static function resolveResidencyMode(
        array $config,
        string $preset,
        array $capabilities,
    ): TierResidencyMode {
        $fallback = TierResidencyMode::Persistent;
        if ($preset === 'control_plane') {
            $fallback = TierResidencyMode::ControlPlane;
        } elseif (in_array('on_demand', $capabilities, true)) {
            $fallback = TierResidencyMode::OnDemand;
        }
        $raw = $config['residency_mode'] ?? null;

        return is_string($raw) ? TierResidencyMode::fromRaw($raw, $fallback) : $fallback;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string>         $capabilities
     */
    private static function resolvePreset(array $config, array $capabilities): string
    {
        $rawPreset = is_string($config['preset'] ?? null) ? strtolower(trim($config['preset'])) : '';
        if (in_array($rawPreset, ['control_plane', 'workload', 'cms'], true)) {
            return $rawPreset;
        }
        if (in_array('control_plane', $capabilities, true)) {
            return 'control_plane';
        }

        return in_array('cms', $capabilities, true) ? 'cms' : 'workload';
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function normalizeLowerStringList(array $items): array
    {
        $clean = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $val = strtolower(trim($item));
                if ($val !== '') {
                    $clean[] = $val;
                }
            }
        }

        return array_values(array_unique($clean));
    }

    public function hasCapability(string $capability): bool
    {
        return in_array(strtolower(trim($capability)), $this->capabilities, true);
    }

    /**
     * Indicates whether this tier exposes public unauthenticated (`ApiPlane::Guest`) modules beyond pre-auth login.
     */
    public function exposesGuestPlane(): bool
    {
        return $this->preset === 'cms'
            || $this->residencyMode === TierResidencyMode::OnDemand
            || $this->hasCapability('cms')
            || $this->hasCapability('guest_portal');
    }

    /**
     * Resolves the default residency mode when this tier is paired as a standalone remote DMZ/cluster node.
     */
    public function defaultRemoteResidencyMode(): TierResidencyMode
    {
        if ($this->preset === 'control_plane' || $this->residencyMode === TierResidencyMode::ControlPlane) {
            return TierResidencyMode::ControlPlane;
        }

        return ($this->exposesGuestPlane() || $this->residencyMode === TierResidencyMode::OnDemand)
            ? TierResidencyMode::OnDemand
            : TierResidencyMode::Persistent;
    }

    public function allowsOperationalModule(string $moduleName): bool
    {
        $clean = strtolower(trim($moduleName));

        return $clean !== '' && in_array($clean, $this->modules, true);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: bool, 1: ?string, 2: string, 3: ?string}
     */
    private static function resolveDirectories(
        array $config,
        string $name,
        ?string $manifestFile,
        ?string $rootDir,
    ): array {
        $normManifest = $manifestFile !== null ? str_replace('\\', '/', $manifestFile) : null;
        $normRoot = $rootDir !== null ? rtrim(str_replace('\\', '/', $rootDir), '/') : null;
        $isExt = $normManifest !== null && str_contains($normManifest, '/extensions/');
        $isTierManifest = $normManifest !== null && basename($normManifest) === 'install.php';
        $tierDir = $isTierManifest ? dirname($normManifest) : null;
        $extDir = ($isExt && $normManifest !== null) ? dirname($normManifest, 3) : null;

        $rawSql = trim((string) ($config['sql_dir'] ?? ($config['sql'] ?? '')));
        $sqlDir = self::resolveSingleSubdir(
            $rawSql,
            $isExt && $tierDir !== null ? ($tierDir . '/sql') : ('profiles/' . $name . '/sql'),
            $tierDir,
            $extDir,
            $normRoot
        );

        $rawMods = self::extractModulesDirectorySetting($config);
        $defaultMods = '';
        if ($tierDir !== null && ($isExt || is_dir($tierDir . '/Modules'))) {
            $defaultMods = $tierDir . '/Modules';
        }
        $resolvedMods = self::resolveSingleSubdir($rawMods, $defaultMods, $tierDir, $extDir, $normRoot);

        return [$isExt, $extDir, $sqlDir, $resolvedMods !== '' ? $resolvedMods : null];
    }

    /** @param array<string, mixed> $config */
    private static function extractModulesDirectorySetting(array $config): string
    {
        foreach (['modules_dir', 'Modules', 'modules'] as $key) {
            if (isset($config[$key]) && is_string($config[$key])) {
                return trim($config[$key]);
            }
        }

        return '';
    }

    private static function resolveSingleSubdir(
        string $raw,
        string $fallback,
        ?string $tierDir,
        ?string $extDir,
        ?string $normRoot,
    ): string {
        $candidate = $raw !== '' ? str_replace('\\', '/', $raw) : $fallback;
        if ($candidate === '') {
            return '';
        }
        $isAbs = str_starts_with($candidate, '/') || preg_match('/^[a-zA-Z]:\//', $candidate) === 1;
        $isRootRel = $normRoot !== null
            && (str_starts_with($candidate, 'profiles/') || str_starts_with($candidate, 'extensions/'));
        if ($isAbs) {
            $resolved = self::relativizeToRoot($candidate, $normRoot);
        } elseif ($isRootRel) {
            $resolved = ltrim($candidate, '/');
        } elseif ($extDir !== null && (str_starts_with($candidate, 'tiers/') || is_dir($extDir . '/' . $candidate))) {
            $resolved = self::relativizeToRoot($extDir . '/' . ltrim($candidate, '/'), $normRoot);
        } elseif ($tierDir !== null && is_dir($tierDir . '/' . $candidate)) {
            $resolved = self::relativizeToRoot($tierDir . '/' . ltrim($candidate, '/'), $normRoot);
        } else {
            $resolved = $extDir !== null
                ? self::relativizeToRoot($extDir . '/' . ltrim($candidate, '/'), $normRoot)
                : $candidate;
        }

        return $resolved;
    }

    private static function relativizeToRoot(string $path, ?string $normRoot): string
    {
        $clean = rtrim(str_replace('\\', '/', $path), '/');
        if ($normRoot !== null && str_starts_with($clean, $normRoot . '/')) {
            return substr($clean, strlen($normRoot) + 1);
        }

        return $clean;
    }
}
