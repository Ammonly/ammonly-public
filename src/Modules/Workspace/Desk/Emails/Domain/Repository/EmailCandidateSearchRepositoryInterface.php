<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for CBAC/BOLA-scoped CRM candidate typeahead searches in Webmail associations.
 */
interface EmailCandidateSearchRepositoryInterface
{
    /**
     * Checks whether the physical module records table exists in the active tier schema.
     */
    public function isModuleTableAvailable(string $moduleName): bool;

    /**
     * @param array<string, mixed> $ownerScopeParams
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchContacts(
        string $query,
        int $limit,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array;

    /**
     * @param array<string, mixed> $ownerScopeParams
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchCompanies(
        string $query,
        int $limit,
        string $defaultSubtext,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array;

    /**
     * @param array<string, mixed> $ownerScopeParams
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchPartners(
        string $query,
        int $limit,
        string $defaultSubtext,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array;

    /**
     * Searches generic single-column, numbered two-column, or schema-filtered extended module tables.
     *
     * @param list<string>                                                                      $candidateColumns
     * @param array{owner_scope_sql?: string, owner_scope_params?: array<string, mixed>, filter_schema?: bool} $options
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchModuleCandidates(
        string $type,
        string $moduleName,
        array $candidateColumns,
        string $query,
        int $limit,
        string $subtext,
        array $options = [],
    ): array;
}
