<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for install-time widget auto-registration and default placement synchronization.
 */
interface WidgetAutoInstallerRepositoryInterface
{
    public function detectAvailableWidgetTablePrefix(string $tierPrefix, string $panelPrefix): string;

    /**
     * @return array<string, mixed>|null
     */
    public function findModuleAvailabilityRow(string $prefix, string $sourceModule): ?array;

    public function isModuleRecordPresent(string $prefix, string $sourceModule): bool;

    /**
     * @param array<string, mixed> $config
     */
    public function upsertWidgetCatalogRecord(string $prefix, array $config, int $systemUserId): int;

    public function findModuleIdByName(string $prefix, string $moduleName): ?int;

    public function findFirstTierUserId(string $usersTable): ?int;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $placement
     */
    public function upsertDefaultPlacementRelation(
        string $prefix,
        int $moduleId,
        int $widgetId,
        string $moduleName,
        array $config,
        array $placement,
        int $systemUserId,
    ): void;
}
