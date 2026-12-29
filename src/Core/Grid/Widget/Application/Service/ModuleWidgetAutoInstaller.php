<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Core\Grid\Widget\Domain\Repository\WidgetAutoInstallerRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetAutoInstallerRepository;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use ReflectionClass;

/**
 * Automatically discovers, registers and places domain module widgets during installation.
 *
 * Enforces profile scoping, source module dependencies and target placement policies
 * (dashboard vs module grid).
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class ModuleWidgetAutoInstaller
{
    /**
     * Scans module directories, upserts widget records and configures default placements.
     */
    public static function install(
        PDO|WidgetAutoInstallerRepositoryInterface $pdo,
        string $projectRoot,
        string $profile = 'workspace',
        ?string $tablePrefix = null,
    ): int {
        $repo = $pdo instanceof WidgetAutoInstallerRepositoryInterface
            ? $pdo
            : new SqlWidgetAutoInstallerRepository($pdo);
        $resolvedPrefix = $tablePrefix ?? self::detectOrResolvePrefix($repo, $profile);
        $prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $widgetConfigs = self::discoverWidgetConfigurations($projectRoot, $profile);
        $installedCount = 0;

        foreach ($widgetConfigs as $config) {
            try {
                if (
                    empty($config['name'])
                    || empty($config['label'])
                    || !self::canInstallWidget($repo, $config, $profile, $prefix)
                ) {
                    continue;
                }

                $systemUserId = ModuleWidgetPlacementManager::resolveSystemUserId($repo, $prefix);
                $widgetId = $repo->upsertWidgetCatalogRecord($prefix, $config, $systemUserId);
                if ($widgetId > 0) {
                    ModuleWidgetPlacementManager::configureDefaultPlacement($repo, $widgetId, $config, $prefix);
                }
                $installedCount++;
            } catch (Exception $e) {
                error_log(sprintf('[ModuleWidgetAutoInstaller] Error registering widget: %s', $e->getMessage()));
            }
        }

        return $installedCount;
    }

    /**
     * Discovers declarative widget definitions compatible with active installation profile.
     *
     * @return list<array<string, mixed>>
     */
    private static function discoverWidgetConfigurations(string $projectRoot, string $profile): array
    {
        $patterns = [
            $projectRoot . '/src/Modules/*/Widgets/*.php',
            $projectRoot . '/src/Modules/*/*/Widgets/*.php',
            $projectRoot . '/src/Modules/*/*/*/Widgets/*.php',
            $projectRoot . '/src/Modules/*/Presentation/Widgets/*.php',
            $projectRoot . '/src/Modules/*/*/Presentation/Widgets/*.php',
            $projectRoot . '/src/Modules/*/*/*/Presentation/Widgets/*.php',
            $projectRoot . '/src/Modules/*/Infrastructure/Widget/*.php',
            $projectRoot . '/src/Modules/*/*/Infrastructure/Widget/*.php',
            $projectRoot . '/src/Modules/*/*/*/Infrastructure/Widget/*.php',
        ];

        $configs = [];
        $srcDir = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/src/';

        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $base = basename($file);
                if (
                    str_starts_with($base, 'Abstract')
                    || str_ends_with($base, 'Interface.php')
                    || str_ends_with($base, 'Trait.php')
                    || str_ends_with($base, 'Test.php')
                    || !self::isPathCompatibleWithProfile($file, $profile)
                ) {
                    continue;
                }

                $config = self::resolveWidgetConfigFromFile($file, $srcDir);
                if ($config !== null && !empty($config['name'])) {
                    $configs[(string) $config['name']] = $config;
                }
            }
        }

        return array_values($configs);
    }

    /**
     * Checks if directory path is compatible with target installation profile.
     */
    private static function isPathCompatibleWithProfile(string $filePath, string $profile): bool
    {
        $normalized = str_replace('\\', '/', $filePath);
        $tier = AppTier::fromProfile($profile);
        $inWorkspace = str_contains($normalized, '/src/Modules/Workspace/')
            || str_contains($normalized, '/src/Modules/User/');
        $inPanel = str_contains($normalized, '/src/Modules/Panel/')
            || str_contains($normalized, '/src/Modules/Admin/');
        $inCms = str_contains($normalized, '/src/Modules/Cms/');
        $isCmsTier = $tier->hasCapability('cms') || $tier->hasCapability('storefront');
        $blocked = ($tier->isControlPlane() && ($inWorkspace || $inCms))
            || (!$tier->isControlPlane() && $inPanel)
            || (!$isCmsTier && $inCms)
            || ($isCmsTier && $inWorkspace);

        return !$blocked;
    }

    /**
     * Resolves widget configuration array from either a DeclarativeWidgetInterface class or file array.
     *
     * @return array<string, mixed>|null
     */
    private static function resolveWidgetConfigFromFile(string $file, string $srcDir): ?array
    {
        $normalizedFile = str_replace('\\', '/', $file);
        if (str_starts_with($normalizedFile, $srcDir)) {
            $rel = substr($normalizedFile, strlen($srcDir));
            $className = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $rel);
            if (class_exists($className, true) && is_subclass_of($className, DeclarativeWidgetInterface::class)) {
                $ref = new ReflectionClass($className);

                return !$ref->isAbstract() ? $className::getWidgetDefinition() : null;
            }
        }

        try {
            /** @var mixed $config */
            $config = include $file;

            return is_array($config) ? $config : null;
        } catch (Exception $e) {
            error_log(sprintf('[ModuleWidgetAutoInstaller] Failed loading %s: %s', $file, $e->getMessage()));

            return null;
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function canInstallWidget(
        WidgetAutoInstallerRepositoryInterface $repo,
        array $config,
        string $profile,
        string $prefix,
    ): bool {
        $allowedProfiles = $config['allowed_profiles'] ?? null;
        if (
            is_array($allowedProfiles)
            && $allowedProfiles !== []
            && !ProfileAllowListMatcher::isAllowed($allowedProfiles, $profile, true)
        ) {
            return false;
        }

        $sourceModule = (string) ($config['source_module'] ?? $config['default_params']['source_module'] ?? '');

        return $sourceModule === '' || self::isSourceModuleAvailable($repo, $sourceModule, $profile, $prefix);
    }

    private static function isSourceModuleAvailable(
        WidgetAutoInstallerRepositoryInterface $repo,
        string $sourceModule,
        string $profile,
        string $prefix,
    ): bool {
        try {
            $row = $repo->findModuleAvailabilityRow($prefix, $sourceModule);
            if ($row === null || (int) ($row['is_active'] ?? 0) !== 1) {
                return false;
            }

            return (int) ($row['is_panel_managed'] ?? 0) === 1
                || self::isHostAllowed((string) ($row['allowed_hosts'] ?? ''), $profile);
        } catch (Exception) {
            return $repo->isModuleRecordPresent($prefix, $sourceModule);
        }
    }

    private static function isHostAllowed(string $allowedHostsRaw, string $profile): bool
    {
        if ($allowedHostsRaw === '') {
            return true;
        }
        $hosts = json_decode($allowedHostsRaw, true);
        if (!is_array($hosts) || $hosts === []) {
            return true;
        }
        $tier = AppTier::fromProfile($profile);

        return in_array($tier->tierId(), $hosts, true)
            || ($tier->hasCapability('workspace') && in_array(2, $hosts, true));
    }

    private static function detectOrResolvePrefix(
        WidgetAutoInstallerRepositoryInterface $repo,
        string $profile,
    ): string {
        return $repo->detectAvailableWidgetTablePrefix(
            AppTier::fromProfile($profile)->prefix(),
            AppTier::panel()->prefix()
        );
    }
}
