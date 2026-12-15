<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use ReflectionClass;
use Exception;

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
     *
     * @param PDO         $pdo         Active PDO database connection.
     * @param string      $projectRoot Project root directory path.
     * @param string      $profile     Installation profile ('admin'|'user').
     * @param string|null $tablePrefix Optional table prefix.
     * @return int Count of registered or updated widgets.
     */
    public static function install(
        PDO $pdo,
        string $projectRoot,
        string $profile = 'crm',
        ?string $tablePrefix = null
    ): int {
        $resolvedPrefix = $tablePrefix ?? self::detectOrResolvePrefix($pdo, $profile);
        $prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $widgetConfigs = self::discoverWidgetConfigurations($projectRoot, $profile);
        $installedCount = 0;

        foreach ($widgetConfigs as $config) {
            try {
                if (empty($config['name']) || empty($config['label'])) {
                    continue;
                }

                if (!self::canInstallWidget($pdo, $config, $profile, $prefix)) {
                    continue;
                }

                $widgetId = self::upsertWidgetRecord($pdo, $config, $prefix);
                if ($widgetId > 0) {
                    ModuleWidgetPlacementManager::configureDefaultPlacement($pdo, $widgetId, $config, $prefix);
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
            $projectRoot . '/src/Modules/*/Presentation/Widgets/*.php',
            $projectRoot . '/src/Modules/*/*/Presentation/Widgets/*.php',
            $projectRoot . '/src/Modules/*/Infrastructure/Widget/*.php',
            $projectRoot . '/src/Modules/*/*/Infrastructure/Widget/*.php',
        ];

        $configs = [];
        $srcDir = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/src/';

        foreach ($patterns as $pattern) {
            $matched = glob($pattern) ?: [];
            foreach ($matched as $file) {
                $base = basename($file);
                if (str_starts_with($base, 'Abstract')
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
        $blocked = ($tier->isControlPlane() && str_contains($normalized, '/src/Modules/User/'))
            || (!$tier->isControlPlane() && str_contains($normalized, '/src/Modules/Admin/'))
            || (!$tier->isStorefront() && !$tier->isControlPlane() && str_contains($normalized, '/src/Modules/Shop/'));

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
            $shortClass = (string) preg_replace(
                '/^App\\\\Modules\\\\(?:User|Admin|Platform)\\\\/',
                'App\\Modules\\',
                $className
            );

            foreach (array_unique([$shortClass, $className]) as $candidate) {
                if (class_exists($candidate, true)
                    && is_subclass_of($candidate, DeclarativeWidgetInterface::class)
                ) {
                    $ref = new ReflectionClass($candidate);
                    return !$ref->isAbstract() ? $candidate::getWidgetDefinition() : null;
                }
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
     * Validates if widget profile requirements and source module dependencies are met.
     *
     * @param array<string, mixed> $config
     * @param string $profile
     * @param string $prefix
     */
    private static function canInstallWidget(PDO $pdo, array $config, string $profile, string $prefix): bool
    {
        $allowedProfiles = $config['allowed_profiles'] ?? null;
        if (is_array($allowedProfiles) && $allowedProfiles !== []) {
            $activeTier = AppTier::fromProfile($profile);
            $matched = array_any(
                $allowedProfiles,
                static fn(mixed $p): bool => is_string($p)
                    && ($p === $profile || AppTier::tryFromProfile($p) === $activeTier)
            );
            if (!$matched) {
                return false;
            }
        }

        $sourceModule = (string) ($config['source_module']
            ?? $config['default_params']['source_module']
            ?? '');

        if ($sourceModule !== '' && !self::isSourceModuleAvailable($pdo, $sourceModule, $profile, $prefix)) {
            return false;
        }

        return true;
    }

    /**
     * Verifies that the source module is registered and active for the active profile host.
     */
    private static function isSourceModuleAvailable(
        PDO $pdo,
        string $sourceModule,
        string $profile,
        string $prefix
    ): bool {
        $table = $prefix . 'core_module_records';
        try {
            $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns($pdo, $table);
            $pmSelect = isset($cols['is_panel_managed']) ? ', `is_panel_managed`' : '';
            $stmt = $pdo->prepare(
                "SELECT `id`, `is_active`, `allowed_hosts`{$pmSelect} FROM `{$table}` WHERE `name` = :name LIMIT 1"
            );
            $stmt->execute([':name' => $sourceModule]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int) $row['is_active'] !== 1) {
                return false;
            }

            return (int) ($row['is_panel_managed'] ?? 0) === 1
                || self::isHostAllowed((string) ($row['allowed_hosts'] ?? ''), $profile);
        } catch (Exception) {
            return self::isSourceModuleRecordPresent($pdo, $sourceModule, $prefix);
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
            || ($tier->hasCapability('crm') && in_array(2, $hosts, true));
    }

    /**
     * Fallback check for module record presence in simplified environments.
     */
    private static function isSourceModuleRecordPresent(PDO $pdo, string $sourceModule, string $prefix): bool
    {
        $table = $prefix . 'core_module_records';
        try {
            $stmt = $pdo->prepare("SELECT `id` FROM `{$table}` WHERE `name` = :name LIMIT 1");
            $stmt->execute([':name' => $sourceModule]);
            return $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[ModuleWidgetAutoInstaller] Module presence check error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Upserts a widget entry into core_widget_records.
     *
     * @param array<string, mixed> $config
     * @param string $prefix
     */
    private static function upsertWidgetRecord(PDO $pdo, array $config, string $prefix): int
    {
        $table = $prefix . 'core_widget_records';
        $idStmt = $pdo->prepare("SELECT `id` FROM `{$table}` WHERE `name` = :name LIMIT 1");
        $idStmt->execute([':name' => (string) $config['name']]);
        $existingId = $idStmt->fetchColumn();

        $defaultParams = (array) ($config['default_params'] ?? []);
        $sourceModule = (string) ($config['source_module'] ?? '');
        if ($sourceModule !== '' && empty($defaultParams['source_module'])) {
            $defaultParams['source_module'] = $sourceModule;
        }

        $params = [
            ':label'          => (string) $config['label'],
            ':category'       => (string) ($config['category'] ?? 'chart'),
            ':handler_class'  => !empty($config['handler_class']) ? (string) $config['handler_class'] : null,
            ':default_w'      => (int) ($config['default_w'] ?? 6),
            ':default_h'      => (int) ($config['default_h'] ?? 4),
            ':min_w'          => (int) ($config['min_w'] ?? 3),
            ':max_w'          => (int) ($config['max_w'] ?? 12),
            ':min_h'          => (int) ($config['min_h'] ?? 3),
            ':max_h'          => (int) ($config['max_h'] ?? 12),
            ':is_resizable'   => (int) ($config['is_resizable'] ?? 1),
            ':is_movable'     => (int) ($config['is_movable'] ?? 1),
            ':is_active'      => (int) ($config['is_active'] ?? 1),
            ':is_system'      => (int) ($config['is_system'] ?? 1),
            ':description'    => (string) ($config['description'] ?? ''),
            ':default_params' => !empty($defaultParams)
                ? json_encode($defaultParams, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                : null,
        ];

        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        $hasTargetTier = isset($tableCols['target_tier']);
        $targetTier = (string) ($config['target_tier'] ?? 'all');
        if ($hasTargetTier) {
            $params[':target_tier'] = $targetTier;
        }

        if ($existingId !== false && (int) $existingId > 0) {
            $tierSetSql = $hasTargetTier ? ', `target_tier` = :target_tier' : '';
            $sql = "UPDATE `{$table}` SET
                `label` = :label, `category` = :category, `handler_class` = :handler_class,
                `default_w` = :default_w, `default_h` = :default_h, `min_w` = :min_w, `max_w` = :max_w,
                `min_h` = :min_h, `max_h` = :max_h, `is_resizable` = :is_resizable,
                `is_movable` = :is_movable, `is_active` = :is_active, `is_system` = :is_system,
                `description` = :description, `default_params` = :default_params{$tierSetSql}
                WHERE `id` = :id";
            $params[':id'] = (int) $existingId;
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $existingId;
        }

        $userId = ModuleWidgetPlacementManager::resolveSystemUserId($pdo);
        $tierColSql = $hasTargetTier ? ', `target_tier`' : '';
        $tierValSql = $hasTargetTier ? ', :target_tier' : '';
        $sql = "INSERT INTO `{$table}` (
            `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
            `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`,
            `is_active`, `is_system`, `description`, `default_params`{$tierColSql},
            `special_access`, `created_by`, `owner`
        ) VALUES (
            :name, :label, :category, :handler_class, :default_w, :default_h,
            :min_w, :max_w, :min_h, :max_h, :is_resizable, :is_movable,
            :is_active, :is_system, :description, :default_params{$tierValSql},
            1, :created_by, :owner
        )";
        $params[':name'] = (string) $config['name'];
        $params[':created_by'] = $userId;
        $params[':owner'] = $userId;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Resolves tier view prefix (e.g. p_, u_) or falls back to physical core table prefix a_.
     */
    private static function detectOrResolvePrefix(PDO $pdo, string $profile): string
    {
        $panelPrefix = AppTier::panel()->prefix();
        $tierPrefix = AppTier::fromProfile($profile)->prefix();
        try {
            $stmt = $pdo->query("SELECT 1 FROM `{$tierPrefix}core_widget_records` LIMIT 1");
            if ($stmt !== false) {
                return $tierPrefix;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        try {
            $stmt = $pdo->query("SELECT 1 FROM `{$panelPrefix}core_widget_records` LIMIT 1");
            if ($stmt !== false) {
                return AppTier::panel()->prefix();
            }
        } catch (\PDOException $e) {
            error_log($e->getMessage());
        }

        return $tierPrefix;
    }
}
