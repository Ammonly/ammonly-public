<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncOwnershipResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Compiles per-direction Step 3 ownership & `shared_with` policies and executes Step 4
 * zero-mutation Dry-Run simulations for `#1061 Sync Profiles`.
 */
final readonly class SyncStudioDryRunAndPolicyHelper
{
    private const array ALLOWED_SHARED_SOURCES = [
        'source_owner_user',
        'source_co_owner_users',
        'passthrough_shared_with',
        'related_contacts_all',
        'related_primary_contact',
        'related_company_email',
        'source_customer_payload',
    ];

    public function __construct(
        private ?PDO $rawPdo = null
    ) {
    }

    /**
     * Resolves ownership & identity bridge policy for any module pair across both directions.
     *
     * @param array<string, mixed>|null $moduleRow
     * @return array<string, mixed>
     */
    public function resolveOwnershipPolicy(?array $moduleRow): array
    {
        $srcTier = is_array($moduleRow) && !empty($moduleRow['source_tier'])
            ? (string) $moduleRow['source_tier']
            : 'workspace';
        $dstTier = is_array($moduleRow) && !empty($moduleRow['target_tier'])
            ? (string) $moduleRow['target_tier']
            : 'cms';

        $policy = [
            'crm_contacts_to_helpdesk' => 'co_owners_all',
            'helpdesk_owner_mode'      => 'sync_system_user',
            'sync_linked_emails'       => true,
            'require_sync_flag'        => true,
            'source_to_target'         => SyncOwnershipResolverService::defaultDirectionPolicy($srcTier, $dstTier),
            'target_to_source'         => SyncOwnershipResolverService::defaultDirectionPolicy($dstTier, $srcTier),
        ];

        if (is_array($moduleRow) && !empty($moduleRow['ownership_policy_json'])) {
            $decoded = json_decode((string) $moduleRow['ownership_policy_json'], true);
            if (is_array($decoded)) {
                $policy = $this->mergeOwnershipPolicy($policy, $decoded);
            }
        }

        return $policy;
    }

    /**
     * Merges persisted ownership policy maps without corrupting sequential list arrays (`sources`, `strategy_chain`).
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function mergeOwnershipPolicy(array $defaults, array $decoded): array
    {
        $merged = array_replace($defaults, $decoded);
        foreach (['source_to_target', 'target_to_source'] as $dirKey) {
            if (!isset($decoded[$dirKey]) || !is_array($decoded[$dirKey])) {
                $merged[$dirKey] = $defaults[$dirKey];
                continue;
            }
            $baseDir = $defaults[$dirKey];
            $decDir = $decoded[$dirKey];
            $merged[$dirKey] = [
                'shared_with' => array_replace($baseDir['shared_with'], (array) ($decDir['shared_with'] ?? [])),
                'owner'       => array_replace($baseDir['owner'], (array) ($decDir['owner'] ?? [])),
                'co_owners'   => array_replace($baseDir['co_owners'], (array) ($decDir['co_owners'] ?? [])),
            ];
        }

        return $merged;
    }

    /**
     * Compiles submitted Step 3 form inputs (or legacy ticket bridge inputs) into `ownership_policy_json`.
     *
     * @param array<string, mixed> $body
     */
    public function buildOwnershipPolicyJsonFromForm(
        array $body,
        string $srcTier = 'workspace',
        string $dstTier = 'cms'
    ): ?string {
        $payload = null;

        if (isset($body['s2t_owner_strategy']) || isset($body['t2s_owner_strategy'])) {
            $payload = [
                'source_to_target'  => $this->parseDirectionFormBlock($body, 's2t_', $srcTier, $dstTier),
                'target_to_source'  => $this->parseDirectionFormBlock($body, 't2s_', $dstTier, $srcTier),
                'sync_linked_emails' => !empty($body['sync_linked_emails']),
                'require_sync_flag' => !empty($body['require_sync_flag']),
            ];
        } elseif (isset($body['crm_contacts_to_helpdesk']) || isset($body['helpdesk_owner_mode'])) {
            $payload = [
                'crm_contacts_to_helpdesk' => (string) ($body['crm_contacts_to_helpdesk'] ?? 'co_owners_all'),
                'helpdesk_owner_mode'      => (string) ($body['helpdesk_owner_mode'] ?? 'sync_system_user'),
                'sync_linked_emails'       => !empty($body['sync_linked_emails']),
                'require_sync_flag'        => !empty($body['require_sync_flag']),
            ];
        }

        if ($payload === null) {
            return null;
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return $encoded !== false ? $encoded : null;
    }

    /**
     * Executes a zero-mutation Dry-Run Simulation (Step 4) for a given source record ID.
     *
     * @param array<string, mixed>|null $moduleRow
     * @return array<string, mixed>|null
     */
    public function simulateDryRun(
        ?array $moduleRow,
        int $sourceRecordId,
        string $directionMode = 'source_to_target',
        ?PermissionContext $actorContext = null,
        ?PermissionGuard $permissionGuard = null,
    ): ?array {
        if ($moduleRow === null || $sourceRecordId <= 0) {
            return null;
        }

        $isReverse = $directionMode === 'target_to_source';
        $srcKey = $isReverse ? 'target_tier' : 'source_tier';
        $dstKey = $isReverse ? 'source_tier' : 'target_tier';
        $defSrcTier = $isReverse ? 'cms' : 'workspace';
        $defDstTier = $isReverse ? 'workspace' : 'cms';
        $srcTier = (string) ($moduleRow[$srcKey] ?? $defSrcTier);
        $dstTier = (string) ($moduleRow[$dstKey] ?? $defDstTier);
        $srcModKey = $isReverse ? 'target_module' : 'source_module';
        $dstModKey = $isReverse ? 'source_module' : 'target_module';
        $srcMod = (string) ($moduleRow[$srcModKey] ?? 'tickets');
        $dstMod = (string) ($moduleRow[$dstModKey] ?? 'tickets');

        $record = $this->fetchSampleSourceRecord($srcTier, $srcMod, $sourceRecordId);
        $allowed = $record !== null
            && $this->canActorSimulateSourceRecord($record, $srcMod, $actorContext, $permissionGuard);
        if (!$allowed) {
            return [
                'found'         => false,
                'record_id'     => $sourceRecordId,
                'direction'     => $directionMode,
                'source_tier'   => $srcTier,
                'target_tier'   => $dstTier,
                'source_module' => $srcMod,
                'target_module' => $dstMod,
            ];
        }

        $fullPolicy = $this->resolveOwnershipPolicy($moduleRow);
        $dirKey = $isReverse ? 'target_to_source' : 'source_to_target';
        $dirPolicy = is_array($fullPolicy[$dirKey] ?? null) ? $fullPolicy[$dirKey] : [];
        // Enforce strict zero-mutation on Dry-Run simulation: never auto-provision virtual users on GET
        if (!isset($dirPolicy['owner']) || !is_array($dirPolicy['owner'])) {
            $dirPolicy['owner'] = [];
        }
        $dirPolicy['owner']['auto_provision_virtual'] = false;

        $resolved = (new SyncOwnershipResolverService($this->rawPdo))->resolveTargetOwnership(
            $srcTier,
            $dstTier,
            $srcMod,
            $dstMod,
            $record,
            $this->extractRelationIds($record),
            null,
            $dirPolicy
        );

        return [
            'found'         => true,
            'record_id'     => $sourceRecordId,
            'direction'     => $directionMode,
            'source_tier'   => $srcTier,
            'target_tier'   => $dstTier,
            'source_module' => $srcMod,
            'target_module' => $dstMod,
            'resolved'      => $resolved,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function parseDirectionFormBlock(array $body, string $pfx, string $srcTier, string $dstTier): array
    {
        $defaults = SyncOwnershipResolverService::defaultDirectionPolicy($srcTier, $dstTier);
        $primaryStrategy = (string) ($body[$pfx . 'owner_strategy'] ?? $defaults['owner']['strategy_chain'][0]);
        $chain = array_values(array_unique([$primaryStrategy, 'fixed_target_user']));

        $rawSources = $body[$pfx . 'shared_sources'] ?? [];
        $sources = is_array($rawSources)
            ? array_values(array_intersect(array_map('strval', $rawSources), self::ALLOWED_SHARED_SOURCES))
            : [];

        $rawPrio = trim((string) ($body[$pfx . 'entity_priority'] ?? 'company,contact,partner,supplier'));
        $prio = array_values(array_filter(array_map('trim', explode(',', $rawPrio))));

        return [
            'shared_with' => [
                'enabled'    => !empty($body[$pfx . 'shared_enabled']),
                'sources'    => $sources,
                'merge_mode' => (string) ($body[$pfx . 'merge_mode'] ?? 'append_unique'),
            ],
            'owner' => [
                'strategy_chain'           => $chain,
                'entity_priority'          => $prio !== [] ? $prio : ['company', 'contact'],
                'auto_provision_virtual'   => !empty($body[$pfx . 'auto_virtual']),
                'fallback_user_id'         => max(0, (int) ($body[$pfx . 'fallback_user_id'] ?? 0)),
                'preserve_owner_on_update' => !empty($body[$pfx . 'preserve_owner']),
            ],
            'co_owners' => [
                'strategy'       => (string) ($body[$pfx . 'co_owners_strategy'] ?? 'none'),
                'fixed_user_ids' => $this->parseCsvPositiveInts((string) ($body[$pfx . 'co_owners_fixed_ids'] ?? '')),
            ],
        ];
    }

    /**
     * @return list<int>
     */
    private function parseCsvPositiveInts(string $csv): array
    {
        if (trim($csv) === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $csv) as $part) {
            $val = (int) trim($part);
            if ($val > 0) {
                $ids[$val] = $val;
            }
        }

        return array_values($ids);
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, int|null>
     */
    private function extractRelationIds(array $record): array
    {
        $relations = [];
        foreach (['company_id', 'contact_id', 'partner_id', 'supplier_id', 'vendor_id'] as $col) {
            if (isset($record[$col]) && (int) $record[$col] > 0) {
                $relations[$col] = (int) $record[$col];
            }
        }

        return $relations;
    }

    /** @param array<string, mixed> $record */
    private function canActorSimulateSourceRecord(
        array $record,
        string $sourceModule,
        ?PermissionContext $actorContext,
        ?PermissionGuard $permissionGuard,
    ): bool {
        if ($permissionGuard === null) {
            return true;
        }
        if ($actorContext === null || !$actorContext->isAuthenticated()) {
            return false;
        }
        $cleanMod = preg_replace('/^cms_/', '', strtolower(trim($sourceModule))) ?: $sourceModule;

        return $permissionGuard->canRecord($actorContext, [...$record, 'module_name' => $cleanMod], 'view');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSampleSourceRecord(string $tier, string $moduleName, int $recordId): ?array
    {
        $resolvedTier = AppTier::tryFromProfile(strtolower(trim($tier)));
        $cleanMod = preg_replace('/^cms_/', '', strtolower(trim($moduleName))) ?: $moduleName;
        $table = $resolvedTier !== null ? "{$resolvedTier->prefix()}mod_{$cleanMod}_records" : '';
        $canQuery = $this->rawPdo !== null
            && $resolvedTier !== null
            && !$resolvedTier->isControlPlane()
            && preg_match('/^[a-z0-9_]{1,64}$/', $cleanMod) === 1
            && SqlIdentifierValidator::isValid($table);
        $rawCols = ($canQuery && $this->rawPdo !== null)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->rawPdo, $table))
            : [];
        $safeCols = array_values(array_filter(
            $rawCols,
            static fn(string $c): bool => preg_match(
                '/password|secret|token|private_key|passphrase|api_key|mfa_/i',
                $c
            ) === 0
        ));
        $row = ($this->rawPdo !== null && in_array('id', $rawCols, true))
            ? (new RecordSecurityRowReader())->fetch($this->rawPdo, $table, $recordId, $safeCols)
            : null;
        $isActive = is_array($row) && (!in_array('special_access', $rawCols, true)
            || (int) ($row['special_access'] ?? 1) === 1);

        return $isActive ? $row : null;
    }
}
