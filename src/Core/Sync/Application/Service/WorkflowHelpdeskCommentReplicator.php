<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Replicates eligible public CRM ticket comments (`c_mod_comments_records`) to Helpdesk (`h_mod_comments_records`).
 *
 * Enforces strict ticket scoping (`target_module = 'tickets'` or explicit `ticket_id > 0`),
 * mapped Helpdesk ticket presence, sharing flags (`is_sync_enabled` / `is_shared`), and
 * non-internal / non-private visibility filters.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class WorkflowHelpdeskCommentReplicator
{
    public function __construct(
        private WorkflowCrossTierPersistenceBridge $bridge,
        private HelpdeskDeclarativeFieldMapper $fieldMapper,
        private ?SyncRecordIdMapperService $idMapper = null,
        private ?PDO $rawPdo = null,
    ) {
    }

    /**
     * @param array<int, int> $ticketMap Map of CRM ticket ID => Helpdesk ticket ID.
     */
    public function syncComments(array $ticketMap, int $workflowId): int
    {
        if (
            !$this->bridge->tableExists(AppTier::crm()->moduleTable('comments'))
            || !$this->bridge->tableExists(AppTier::helpdesk()->moduleTable('comments'))
            || !SqlDeclarativeSyncProfileReader::isModulePairActive('crm', 'helpdesk', 'comments', null, $this->rawPdo)
        ) {
            return 0;
        }

        $crmCols = $this->bridge->getColumns(AppTier::crm()->moduleTable('comments'));
        $hdCols = $this->bridge->getColumns(AppTier::helpdesk()->moduleTable('comments'));
        $idMap = $this->bridge->preloadIdentityMap('crm', 'comments', 'helpdesk', 'comments');
        $rows = $this->bridge->iteratePublicCrmCommentsKeyset(in_array('is_internal', $crmCols, true));
        $mappings = $this->fieldMapper->resolveFieldMappings('comments');
        $filterCriteria = $this->fieldMapper->resolveFilterCriteria('comments');
        $count = 0;

        foreach ($rows as $row) {
            $replicated = $this->replicateSingleComment(
                $row,
                $ticketMap,
                $hdCols,
                $idMap,
                $mappings,
                $filterCriteria,
                $workflowId
            );
            if ($replicated) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed>                              $row
     * @param array<int, int>                                   $ticketMap
     * @param list<string>                                      $hdCols
     * @param array<int, array{target_id: int, hash: string}>   $idMap
     * @param list<array<string, mixed>>                        $mappings
     * @param array<string, mixed>                              $filterCriteria
     */
    private function replicateSingleComment(
        array $row,
        array $ticketMap,
        array $hdCols,
        array $idMap,
        array $mappings,
        array $filterCriteria,
        int $workflowId
    ): bool {
        $helpdeskCommentsTable = AppTier::helpdesk()->moduleTable('comments');
        $crmTicketId = $this->isPublicSharedComment($row)
            && $this->fieldMapper->matchesFilterCriteria('comments', $row, $filterCriteria)
            ? $this->resolveEligibleCrmTicketId($row)
            : 0;
        if ($crmTicketId <= 0 || !isset($ticketMap[$crmTicketId])) {
            return false;
        }

        $crmId = (int) $row['id'];
        $payload = $this->fieldMapper->mapRowToTargetPayload($row, $mappings, $hdCols);
        $this->bindCommentTicketColumns($payload, $hdCols, $ticketMap[$crmTicketId]);
        if ($this->bridge->isUnchangedDelta('crm', 'comments', $crmId, 'helpdesk', 'comments', $payload)) {
            return true;
        }

        $existingId = $idMap[$crmId]['target_id'] ?? null;
        $targetId = $this->bridge->upsertRecord($helpdeskCommentsTable, $hdCols, $payload, $existingId);
        if ($targetId > 0) {
            $base = new SyncIdentityMapPayloadDto(
                $workflowId,
                'crm',
                'comments',
                $crmId,
                'helpdesk',
                'comments',
                $targetId
            );
            $this->bridge->recordSyncCorrelation($base, $payload, 'crm.comments.* <-> helpdesk.*');
            $this->idMapper?->recordFullMapping($base, $payload, $payload);
        }

        return $targetId > 0;
    }

    /** @param array<string, mixed> $row */
    private function resolveEligibleCrmTicketId(array $row): int
    {
        $targetModule = strtolower(trim((string) ($row['target_module'] ?? '')));
        if ($targetModule !== '') {
            if ($targetModule !== 'tickets') {
                return 0;
            }
            $explicitTicketId = isset($row['ticket_id']) ? (int) $row['ticket_id'] : 0;

            return $explicitTicketId > 0
                ? $explicitTicketId
                : (int) ($row['target_record_id'] ?? $row['record_id'] ?? 0);
        }

        return isset($row['ticket_id']) ? (int) $row['ticket_id'] : 0;
    }

    /** @param array<string, mixed> $row */
    private function isPublicSharedComment(array $row): bool
    {
        if (array_key_exists('is_sync_enabled', $row) && (int) $row['is_sync_enabled'] !== 1) {
            return false;
        }
        if (
            !array_key_exists('is_sync_enabled', $row)
            && array_key_exists('is_shared', $row)
            && (int) $row['is_shared'] !== 1
        ) {
            return false;
        }
        $visibility = strtolower(trim((string) ($row['visibility'] ?? '')));

        return empty($row['is_internal'])
            && empty($row['is_private'])
            && !in_array($visibility, ['private', 'internal'], true);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string>         $hdCols
     */
    private function bindCommentTicketColumns(array &$payload, array $hdCols, int $hdTicketId): void
    {
        foreach (['ticket_id', 'record_id', 'target_record_id'] as $fkCol) {
            if (in_array($fkCol, $hdCols, true)) {
                $payload[$fkCol] = $hdTicketId;
            }
        }
        if (in_array('target_module', $hdCols, true)) {
            $payload['target_module'] = 'tickets';
        }
    }
}
