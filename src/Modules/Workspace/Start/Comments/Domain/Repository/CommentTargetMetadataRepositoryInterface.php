<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for loading active target-record authorization metadata
 * (`id`, `owner`, `co_owners`, `special_access`, `company_id`, `shared_with`) and author names.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentTargetMetadataRepositoryInterface
{
    /**
     * Loads active record authorization metadata for a single target module record.
     *
     * Must fail closed by returning null when the table/column is absent, the record is missing,
     * or `special_access !== 1`.
     *
     * @param string      $module      Target module machine name.
     * @param int         $recordId    Target record primary key.
     * @param string|null $tablePrefix Optional explicit tier table prefix.
     * @param int|null    $actorTierId Optional actor tier ID for prefix disambiguation.
     * @return array<string, mixed>|null
     */
    public function findActiveRecordMetadata(
        string $module,
        int $recordId,
        ?string $tablePrefix = null,
        ?int $actorTierId = null
    ): ?array;

    /**
     * Batch-loads active record authorization metadata (and an optional title column) for multiple IDs.
     *
     * @param string          $module      Target module machine name.
     * @param array<int, int> $recordIds   Target record primary keys.
     * @param string|null     $tablePrefix Optional explicit tier table prefix.
     * @param string|null     $titleColumn Optional title column to project alongside ACL columns.
     * @param int|null        $actorTierId Optional actor tier ID for prefix disambiguation.
     * @return array<int, array<string, mixed>> Rows indexed by integer record ID.
     */
    public function findActiveRecordsMetadataBatch(
        string $module,
        array $recordIds,
        ?string $tablePrefix = null,
        ?string $titleColumn = null,
        ?int $actorTierId = null
    ): array;

    /**
     * Resolves display name or username for an author user within the specified tier.
     */
    public function findAuthorDisplayName(int $userId, int $actorTierId): string;
}
