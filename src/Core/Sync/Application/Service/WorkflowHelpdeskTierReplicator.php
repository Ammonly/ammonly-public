<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Declarative CRM -> Helpdesk (`c_mod_*` -> `h_mod_*`) record replicator driven by `#1061 sync_profiles`.
 */
final class WorkflowHelpdeskTierReplicator
{
    private readonly WorkflowCrossTierPersistenceBridge $bridge;
    private readonly ?SyncIdentityOwnershipBridgeService $ownershipBridge;
    private readonly HelpdeskDeclarativeFieldMapper $fieldMapper;
    private readonly ?SyncOwnershipResolverService $ownershipResolver;
    private readonly WorkflowHelpdeskCommentReplicator $commentReplicator;
    private readonly ?PDO $rawPdo;

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $pdo,
        ?WorkflowCrossTierPersistenceBridge $bridge = null,
        private readonly ?SyncRecordIdMapperService $idMapper = null,
        ?SyncIdentityOwnershipBridgeService $ownershipBridge = null,
        ?HelpdeskDeclarativeFieldMapper $fieldMapper = null,
        ?SyncOwnershipResolverService $ownershipResolver = null,
        ?WorkflowHelpdeskCommentReplicator $commentReplicator = null,
    ) {
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->bridge = $bridge ?? new WorkflowCrossTierPersistenceBridge($pdo);
        $fallbackBridge = $this->rawPdo !== null ? new SyncIdentityOwnershipBridgeService($this->rawPdo) : null;
        $this->ownershipBridge = $ownershipBridge ?? $fallbackBridge;
        $this->fieldMapper = $fieldMapper ?? new HelpdeskDeclarativeFieldMapper($this->rawPdo);
        $this->ownershipResolver = $ownershipResolver
            ?? ($this->rawPdo !== null ? new SyncOwnershipResolverService($this->rawPdo) : null);
        $this->commentReplicator = $commentReplicator ?? new WorkflowHelpdeskCommentReplicator(
            $this->bridge,
            $this->fieldMapper,
            $this->idMapper,
            $this->rawPdo
        );
    }

    /** @return array<string, int> */
    public function replicateFromCrmToHelpdesk(int $workflowId = 2): array
    {
        return SyncExecutionContext::runSuppressed(
            fn(): array => $this->bridge->runInTransaction(function () use ($workflowId): array {
                $companyMap = $this->syncCompanies($workflowId);
                $contactMap = $this->syncContacts($companyMap, $workflowId);
                $contractMap = $this->syncContracts($companyMap, $contactMap, $workflowId);
                $soldItemMap = $this->syncSoldItems($companyMap, $contractMap, $workflowId);
                $ticketMap = $this->syncTickets($companyMap, $contactMap, $contractMap, $soldItemMap, $workflowId);

                return [
                    'companies'  => count($companyMap),
                    'contacts'   => count($contactMap),
                    'contracts'  => count($contractMap),
                    'sold_items' => count($soldItemMap),
                    'tickets'    => count($ticketMap),
                    'comments'   => $this->commentReplicator->syncComments($ticketMap, $workflowId),
                ];
            })
        );
    }

    /** @return array<int, int> */
    private function syncCompanies(int $workflowId): array
    {
        $helpdeskCompaniesTable = AppTier::helpdesk()->moduleTable('companies');
        if (
            !$this->hasPair(AppTier::crm()->moduleTable('companies'), AppTier::helpdesk()->moduleTable('companies'))
            || !SqlDeclarativeSyncProfileReader::isModulePairActive('crm', 'helpdesk', 'companies', null, $this->rawPdo)
        ) {
            return [];
        }
        $crmCols = $this->bridge->getColumns(AppTier::crm()->moduleTable('companies'));
        $hdCols = $this->bridge->getColumns(AppTier::helpdesk()->moduleTable('companies'));
        $idMap = $this->bridge->preloadIdentityMap('crm', 'companies', 'helpdesk', 'companies');
        $taxLookup = $this->bridge->preloadUniqueLookup($helpdeskCompaniesTable, 'tax_identifier');
        $nameLookup = $this->bridge->preloadUniqueLookup(AppTier::helpdesk()->moduleTable('companies'), 'name');
        $rows = $this->bridge->iterateEligibleCrmCompaniesKeyset(in_array('is_helpdesk_enabled', $crmCols, true));
        $mappings = $this->fieldMapper->resolveFieldMappings('companies');
        $filterCriteria = $this->fieldMapper->resolveFilterCriteria('companies');
        $map = [];
        $now = date('Y-m-d H:i:s');

        foreach ($rows as $row) {
            if (!$this->fieldMapper->matchesFilterCriteria('companies', $row, $filterCriteria)) {
                continue;
            }
            $crmId = (int) $row['id'];
            $payload = $this->fieldMapper->mapRowToTargetPayload($row, $mappings, $hdCols);
            $this->enrichHelpdeskCompanyDefaults($payload, $hdCols);
            if ($this->bridge->isUnchangedDelta('crm', 'companies', $crmId, 'helpdesk', 'companies', $payload)) {
                $map[$crmId] = $idMap[$crmId]['target_id'];
                continue;
            }
            if (in_array('helpdesk_synced_at', $hdCols, true)) {
                $payload['helpdesk_synced_at'] = $now;
            }
            $lookups = [
                [(string) ($row['tax_identifier'] ?? ''), $taxLookup],
                [(string) ($row['name'] ?? ''), $nameLookup],
            ];
            $existingId = $this->resolveExistingId($idMap[$crmId]['target_id'] ?? null, $lookups);
            $targetId = $this->bridge->upsertRecord($helpdeskCompaniesTable, $hdCols, $payload, $existingId);
            if ($targetId > 0) {
                $map[$crmId] = $targetId;
                if (in_array('helpdesk_synced_at', $crmCols, true)) {
                    $this->bridge->markCompanyHelpdeskSyncedAt($crmId, $now);
                }
                $this->record('companies', $crmId, $targetId, $payload, $workflowId, 'crm.companies.* <-> helpdesk.*');
            }
        }

        return $map;
    }

    /** @param array<int, int> $coMap @return array<int, int> */
    private function syncContacts(array $coMap, int $wfId): array
    {
        return $this->syncCompanyBoundRows(
            'contacts',
            'crm.contacts.* <-> helpdesk.*',
            ['company_id' => $coMap],
            $wfId
        );
    }

    /** @param array<int, int> $coMap @param array<int, int> $ctMap @return array<int, int> */
    private function syncContracts(array $coMap, array $ctMap, int $wfId): array
    {
        $fks = ['company_id' => $coMap, 'contact_id' => $ctMap];
        return $this->syncCompanyBoundRows('contracts', 'crm.contracts.* > helpdesk.*', $fks, $wfId);
    }

    /** @param array<int, int> $coMap @param array<int, int> $cnMap @return array<int, int> */
    private function syncSoldItems(array $coMap, array $cnMap, int $wfId): array
    {
        $fks = ['company_id' => $coMap, 'contract_id' => $cnMap];
        return $this->syncCompanyBoundRows('sold_items', 'crm.sold_items.* > helpdesk.*', $fks, $wfId);
    }

    /** @return array<int, int> */
    private function syncTickets(array $coMap, array $ctMap, array $cnMap, array $siMap, int $wfId): array
    {
        $fks = ['company_id' => $coMap, 'contact_id' => $ctMap, 'contract_id' => $cnMap, 'sold_item_id' => $siMap];
        return $this->syncCompanyBoundRows('tickets', 'crm.tickets.* <-> helpdesk.*', $fks, $wfId);
    }

    /** @param array<string, array<int,int>> $fkMaps  @return array<int, int> */
    private function syncCompanyBoundRows(string $mod, string $rule, array $fkMaps, int $wfId): array
    {
        $crmTable = AppTier::crm()->moduleTable($mod);
        $hdTable = AppTier::helpdesk()->moduleTable($mod);
        if (
            !$this->hasPair($crmTable, $hdTable)
            || !SqlDeclarativeSyncProfileReader::isModulePairActive('crm', 'helpdesk', $mod, null, $this->rawPdo)
        ) {
            return [];
        }
        $hdCols = $this->bridge->getColumns($hdTable);
        $idMap = $this->bridge->preloadIdentityMap('crm', $mod, 'helpdesk', $mod);
        $lookup = $this->bridge->preloadUniqueLookup($hdTable, $this->resolveChildLookupColumn($mod, $hdCols));
        $rows = $this->bridge->iterateRowsKeyset($crmTable, ['special_access' => 1]);
        $mappings = $this->fieldMapper->resolveFieldMappings($mod);
        $filterCriteria = $this->fieldMapper->resolveFilterCriteria($mod);
        $coMap = $fkMaps['company_id'] ?? [];
        $map = [];
        foreach ($rows as $row) {
            if (
                !$this->isReplicableChildRow($mod, $row, $coMap)
                || !$this->fieldMapper->matchesFilterCriteria($mod, $row, $filterCriteria)
            ) {
                continue;
            }
            $crmId = (int) $row['id'];
            $payload = $this->fieldMapper->mapRowToTargetPayload($row, $mappings, $hdCols);
            $this->bindMappedForeignKeys($payload, $row, $hdCols, $fkMaps);
            $resolvedOwn = $this->applyHelpdeskRowOwnership($mod, $row, $payload, $hdCols);
            if ($this->bridge->isUnchangedDelta('crm', $mod, $crmId, 'helpdesk', $mod, $payload)) {
                $map[$crmId] = $idMap[$crmId]['target_id'];
                continue;
            }
            $key = $this->extractChildLookupKey($mod, $row);
            $existingId = $this->resolveExistingId($idMap[$crmId]['target_id'] ?? null, [[$key, $lookup]]);
            $targetId = $this->bridge->upsertRecord($hdTable, $hdCols, $payload, $existingId);
            if ($targetId > 0) {
                $map[$crmId] = $targetId;
                $this->finalizeSyncedHelpdeskRow($mod, $crmId, $targetId, $payload, $wfId, $rule, $resolvedOwn);
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $payload  @param array<string, mixed>|null $resolvedOwn */
    private function finalizeSyncedHelpdeskRow(
        string $mod, int $crmId, int $targetId, array $payload, int $wfId, string $rule, ?array $resolvedOwn
    ): void {
        if ($resolvedOwn !== null) {
            $this->ownershipResolver?->persistTargetSharedEmails(
                'helpdesk', $mod, $targetId, $resolvedOwn['shared_with']
            );
        }
        $this->record($mod, $crmId, $targetId, $payload, $wfId, $rule);
        if ($mod === 'tickets') {
            $this->bridgeTicketCoOwners($crmId, $targetId);
        }
    }

    /** @param list<string> $hdCols */
    private function resolveChildLookupColumn(string $mod, array $hdCols): string
    {
        return match ($mod) {
            'contacts'   => 'email',
            'sold_items' => 'sold_item_no',
            'tickets'    => in_array('ticket_no', $hdCols, true) ? 'ticket_no' : 'ticket_number',
            default      => in_array('contract_no', $hdCols, true) ? 'contract_no' : 'contract_number',
        };
    }

    /** @param array<string, mixed> $row */
    private function extractChildLookupKey(string $mod, array $row): string
    {
        return match ($mod) {
            'contacts'   => (string) ($row['email'] ?? ''),
            'sold_items' => (string) ($row['sold_item_no'] ?? ''),
            'tickets'    => (string) ($row['ticket_no'] ?? $row['ticket_number'] ?? ''),
            default      => (string) ($row['contract_no'] ?? $row['contract_number'] ?? ''),
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $companyMap
     */
    private function isReplicableChildRow(string $mod, array $row, array $companyMap): bool
    {
        $crmCompanyId = isset($row['company_id']) ? (int) $row['company_id'] : 0;
        if ($crmCompanyId <= 0 || !isset($companyMap[$crmCompanyId])) {
            return false;
        }
        if ($mod !== 'tickets') {
            return true;
        }
        $syncOk = !array_key_exists('is_sync_enabled', $row) || (int) $row['is_sync_enabled'] === 1;
        $visibility = strtolower(trim((string) ($row['visibility'] ?? '')));

        return $syncOk
            && empty($row['is_private'])
            && empty($row['is_internal'])
            && !in_array($visibility, ['private', 'internal'], true);
    }

    private function bridgeTicketCoOwners(int $crmTicketId, int $hdTicketId): void
    {
        if ($this->ownershipBridge === null) {
            return;
        }
        try {
            $this->ownershipBridge->syncCrmTicketContactsToHelpdeskCoOwners($crmTicketId, $hdTicketId);
        } catch (PDOException $e) {
            error_log('WorkflowHelpdeskTierReplicator co-owner bridge skipped: ' . $e->getMessage());
        }
    }

    private function hasPair(string $crmTable, string $hdTable): bool
    {
        return $this->bridge->tableExists($crmTable) && $this->bridge->tableExists($hdTable);
    }

    /** @param array<string, mixed> $data */
    private function record(string $mod, int $crmId, int $hdId, array $data, int $wfId, string $expr): void
    {
        $base = new SyncIdentityMapPayloadDto($wfId, 'crm', $mod, $crmId, 'helpdesk', $mod, $hdId);
        $this->bridge->recordSyncCorrelation($base, $data, $expr);
        $this->idMapper?->recordFullMapping($base, $data, $data);
    }

    /** @param array<string, mixed> $payload  @param list<string> $hdCols */
    private function enrichHelpdeskCompanyDefaults(array &$payload, array $hdCols): void
    {
        if (in_array('is_helpdesk_enabled', $hdCols, true)) {
            $payload['is_helpdesk_enabled'] = 1;
        }
        if (in_array('helpdesk_client_status', $hdCols, true) && empty($payload['helpdesk_client_status'])) {
            $payload['helpdesk_client_status'] = 'active';
        }
    }

    /** @param list<array{0: string, 1: array<string, int>}> $lookups */
    private function resolveExistingId(?int $mappedId, array $lookups): ?int
    {
        if ($mappedId !== null) {
            return $mappedId;
        }
        foreach ($lookups as [$key, $table]) {
            if ($key !== '' && isset($table[$key])) {
                return $table[$key];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload  @param array<string, mixed> $row
     * @param list<string> $hdCols           @param array<string, array<int,int>> $fkMaps
     */
    private function bindMappedForeignKeys(array &$payload, array $row, array $hdCols, array $fkMaps): void
    {
        foreach ($fkMaps as $col => $idMap) {
            if (in_array($col, $hdCols, true)) {
                $srcId = isset($row[$col]) ? (int) $row[$col] : 0;
                $payload[$col] = $srcId > 0 ? ($idMap[$srcId] ?? null) : null;
            }
        }
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $payload @param list<string> $hdCols */
    private function applyHelpdeskRowOwnership(string $mod, array $row, array &$payload, array $hdCols): ?array
    {
        if ($this->ownershipResolver === null) {
            return null;
        }
        $fks = [
            'company_id' => isset($payload['company_id']) ? (int) $payload['company_id'] : null,
            'contact_id' => isset($payload['contact_id']) ? (int) $payload['contact_id'] : null,
        ];
        $resolved = $this->ownershipResolver->resolveTargetOwnership('crm', 'helpdesk', $mod, $mod, $row, $fks);
        if (in_array('owner', $hdCols, true)) {
            $payload['owner'] = $resolved['owner'];
        }
        if (in_array('shared_with', $hdCols, true) && $resolved['shared_with_json'] !== null) {
            $payload['shared_with'] = $resolved['shared_with_json'];
        }
        return $resolved;
    }
}
