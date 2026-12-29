<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;

/**
 * Persistence contract for module catalog records, sequence prefixes, settings, actions, and SQL deployment.
 */
interface ModuleRegistrationRepositoryInterface
{
    public function upsertModuleRecord(
        CrudModuleManifestInterface $manifest,
        string $moduleType,
        ?string $resolvedTable,
        string $tier,
        int $tierId,
        int $userId,
        bool $isExtension,
    ): int;

    /**
     * @param array<string, mixed> $prefixConfig
     */
    public function upsertPrefixRecord(int $moduleId, array $prefixConfig, int $userId): void;

    /**
     * @param array<string, mixed> $settings
     */
    public function upsertSettings(array $settings, int $userId): void;

    /**
     * @param list<array<string, mixed>> $actions
     */
    public function upsertActions(int $moduleId, array $actions, int $userId): void;

    /**
     * @param array<string, array<string, mixed>> $parameterSchema
     */
    public function upsertParameterSchema(int $moduleId, array $parameterSchema, int $userId): void;

    public function setForeignKeyChecks(bool $enabled): void;

    public function executeSqlStatement(string $sql): void;
}
