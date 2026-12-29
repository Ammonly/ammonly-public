<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Grid\Widget\Domain\Repository\WidgetAutoInstallerRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetAutoInstallerRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Places and synchronizes widget relations in core_relation_grid_records during installation.
 *
 * Supports dashboard placement, module grid placement, and catalog-only configurations strictly
 * within the active architectural tier.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class ModuleWidgetPlacementManager
{
    private const string TARGET_DASHBOARD = 'dashboard';
    private const string TARGET_NONE = 'none';
    private const string TARGET_CATALOG_ONLY = 'catalog_only';

    /**
     * Places the widget onto the target layout (dashboard or module grid) if placement is configured.
     *
     * @param array<string, mixed> $config
     */
    public static function configureDefaultPlacement(
        PDO|WidgetAutoInstallerRepositoryInterface $pdo,
        int $widgetId,
        array $config,
        ?string $tablePrefix = null,
    ): void {
        $targetPlacement = (string) ($config['target_placement'] ?? '');
        if ($targetPlacement === self::TARGET_NONE || $targetPlacement === self::TARGET_CATALOG_ONLY) {
            return;
        }

        $repo = self::resolveRepository($pdo);
        $placement = (array) ($config['default_placement'] ?? []);
        $resolved = self::resolvePlacementTarget($repo, $config, $placement, $targetPlacement, $tablePrefix);
        if ($resolved === null) {
            return;
        }

        $prefix = self::resolveEffectivePrefix($tablePrefix);
        $userId = self::resolveSystemUserId($repo, $prefix);
        $repo->upsertDefaultPlacementRelation(
            $prefix,
            $resolved['moduleId'],
            $widgetId,
            $resolved['moduleName'],
            $config,
            $placement,
            $userId
        );
    }

    /**
     * Resolves module primary key ID by module system name.
     */
    public static function resolveModuleId(
        PDO|WidgetAutoInstallerRepositoryInterface $pdo,
        string $moduleName,
        ?string $tablePrefix = null,
    ): ?int {
        $prefix = self::resolveEffectivePrefix($tablePrefix);

        return self::resolveRepository($pdo)->findModuleIdByName($prefix, $moduleName);
    }

    /**
     * Resolves first existing user ID strictly within the active tier to satisfy foreign key constraints.
     */
    public static function resolveSystemUserId(
        PDO|WidgetAutoInstallerRepositoryInterface $pdo,
        ?string $tablePrefix = null,
    ): int {
        $prefix = self::resolveEffectivePrefix($tablePrefix);
        $tier = AppTier::tryFromPrefix($prefix) ?? (new TierPrefixResolver())->resolveTier();
        $userId = self::resolveRepository($pdo)->findFirstTierUserId($tier->usersTable());

        return $userId ?? 1;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $placement
     * @return array{moduleId: int, moduleName: string}|null
     */
    private static function resolvePlacementTarget(
        WidgetAutoInstallerRepositoryInterface $repo,
        array $config,
        array $placement,
        string $targetPlacement,
        ?string $tablePrefix = null,
    ): ?array {
        if (empty($placement)) {
            return null;
        }

        $placementTarget = (string) ($placement['target'] ?? $targetPlacement);
        $moduleName = (string) ($placement['module_name'] ?? '');
        if ($placementTarget === self::TARGET_DASHBOARD) {
            $moduleName = self::TARGET_DASHBOARD;
        } elseif ($moduleName === '') {
            $moduleName = (string) ($config['source_module'] ?? '');
        }
        if ($moduleName === '') {
            return null;
        }

        $moduleId = self::resolveModuleId($repo, $moduleName, $tablePrefix);

        return $moduleId !== null ? ['moduleId' => $moduleId, 'moduleName' => $moduleName] : null;
    }

    private static function resolveEffectivePrefix(?string $tablePrefix): string
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
    }

    private static function resolveRepository(
        PDO|WidgetAutoInstallerRepositoryInterface $pdo,
    ): WidgetAutoInstallerRepositoryInterface {
        return $pdo instanceof WidgetAutoInstallerRepositoryInterface
            ? $pdo
            : new SqlWidgetAutoInstallerRepository($pdo);
    }
}
