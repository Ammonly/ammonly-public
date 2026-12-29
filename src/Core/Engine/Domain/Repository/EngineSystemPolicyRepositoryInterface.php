<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for lockout user lookups, avatar uniqueness, integration guards, and tier levels.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineSystemPolicyRepositoryInterface
{
    /**
     * Resolves `username` (or `email` fallback) for `$userId` in `$usersTable`.
     */
    public function findUserLoginIdentifierById(string $usersTable, int $userId): ?string;

    /**
     * Resolves user `id` matching `$identifier` (`username` or `email`) in `$usersTable`.
     */
    public function findUserIdByLoginIdentifier(string $usersTable, string $identifier): ?int;

    /**
     * Resolves `[table_name, module_name]` for `$moduleId` when its table matches `$prefix`.
     *
     * @return array{0: string, 1: string}|null
     */
    public function findModuleAvatarTarget(string $modulesTable, string $prefix, int $moduleId): ?array;

    /**
     * Executes a distinct `avatar_url` query and returns non-empty string URLs.
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    public function fetchDistinctTakenAvatars(string $sql, array $params): array;

    /**
     * Finds any competing active exchange-rate provider (`nbp_rates_a` or `ecb_rates`) excluding `$excludeId`.
     */
    public function findOtherActiveExchangeRateDriver(string $integrationsTable, int $excludeId): ?string;

    /**
     * Fetches active picklist level options (`value`, `label`, `color`, `icon`) for `$picklistName`.
     *
     * @return list<array{value: string, label: string, color: ?string, icon: ?string}>
     */
    public function fetchActivePicklistLevels(
        string $picklistsTable,
        string $valuesTable,
        string $picklistName,
    ): array;
}
