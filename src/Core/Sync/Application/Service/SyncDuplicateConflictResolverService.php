<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\FieldMechanism\FuzzyEntityNameTokenizer;
use App\Core\Engine\Application\Service\LiveDuplicateCheckService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlDuplicateFingerprintRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Model\ConflictResolution;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves cross-tier synchronization duplicate collisions strictly inside the target tier (`#622`).
 *
 * Prevents `HTTP 422` (`duplicate_mode = 'block'`) retry loops and silent duplicate inserts when
 * an incoming record matches an existing target-tier record not yet linked in `t1_core_sync_identity_map`,
 * enforcing `ConflictResolution` (`workspace_wins`, `cms_wins`, `last_write_wins`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncDuplicateConflictResolverService
{
    private const array PRIORITY_KEYS = [
        'tax_identifier' => 100, 'vat_id' => 100, 'nip' => 100, 'pesel' => 100,
        'email' => 90, 'phone' => 80, 'name' => 70, 'company_name' => 70,
    ];

    private const array PROTECTED_SYNC_KEYS = [
        'id', '_level', 'owner', 'created_by', 'created_at', 'updated_at', 'special_access', 'is_shared',
    ];

    private LiveDuplicateCheckService $dupService;
    private SqlDuplicateFingerprintRepository $fpRepo;
    private SqlRecordDuplicateRepository $modRepo;

    public function __construct(
        private PDO $targetPdo,
        ?LiveDuplicateCheckService $dupService = null,
    ) {
        $this->dupService = $dupService ?? new LiveDuplicateCheckService($this->targetPdo);
        $this->fpRepo = new SqlDuplicateFingerprintRepository($this->targetPdo);
        $this->modRepo = new SqlRecordDuplicateRepository($this->targetPdo);
    }

    /** @param array<string, mixed> $incomingPayload @return array<string, mixed> */
    public function resolveBeforeInboxCreate(
        AppTier $targetTier,
        string $moduleName,
        array $incomingPayload,
        ConflictResolution $policy = ConflictResolution::WORKSPACE_WINS,
        int $sourceTierId = 3,
    ): array {
        $prefix = $targetTier->prefix();
        $modRow = $this->modRepo->resolveModuleRow($prefix, strtolower(trim($moduleName)));
        $table = is_array($modRow) ? (string) ($modRow['table_name'] ?? '') : '';
        $cols = ($table !== '' && SqlIdentifierValidator::isValid($table))
            ? SqlTableSchemaHelper::getTableColumns($this->targetPdo, $table)
            : [];
        if ($modRow === null || $cols === []) {
            return self::createNewOutcome($incomingPayload);
        }

        $fields = $this->loadCandidateFields($prefix, (int) ($modRow['id'] ?? 0), $incomingPayload);
        $candidates = $this->collectMatchingCandidates($prefix, $table, $cols, $fields, $incomingPayload);
        if ($candidates === []) {
            return self::createNewOutcome($incomingPayload);
        }

        return $this->decideOutcomeFromCandidates(
            $targetTier, $sourceTierId, $table, $incomingPayload, $candidates, $policy
        );
    }

    /**
     * Executes an inbox `create` or links/updates the matched target-tier duplicate.
     *
     * @param array<string, mixed> $cleanPayload
     */
    public function createOrLinkViaCrud(
        UniversalCrudServiceInterface $crudService, AppTier $tier, string $moduleName,
        array $cleanPayload, PermissionContext $sysCtx, int $sourceTierId = 3,
        string $conflictPolicy = 'workspace_wins',
    ): int {
        $policy = ConflictResolution::tryFrom($conflictPolicy) ?? ConflictResolution::WORKSPACE_WINS;
        $resolved = $this->resolveBeforeInboxCreate($tier, $moduleName, $cleanPayload, $policy, $sourceTierId);
        if ($resolved['outcome'] === 'link_existing' && is_int($resolved['matched_id'])) {
            if (!empty($resolved['should_update']) && $resolved['effective_payload'] !== []) {
                $crudService->update(
                    $moduleName, $resolved['matched_id'], ['_level' => $tier->value] + $resolved['effective_payload'],
                    $sysCtx
                );
            }
            return $resolved['matched_id'];
        }
        return $crudService->create($moduleName, ['_level' => $tier->value] + $cleanPayload, $sysCtx);
    }

    /** @param array<string, mixed> $recordData */
    public function syncDirectRecordFingerprints(
        AppTier $tier,
        string $moduleName,
        int $recordId,
        array $recordData,
    ): void {
        if ($recordId <= 0) {
            return;
        }
        $prefix = $tier->prefix();
        $modRow = $this->modRepo->resolveModuleRow($prefix, strtolower(trim($moduleName)));
        if ($modRow === null) {
            return;
        }
        $moduleId = (int) ($modRow['id'] ?? 0);
        $fields = array_values($this->loadCandidateFields($prefix, $moduleId, $recordData));
        $moduleMeta = ModuleMetadata::fromRow([
            'id' => $moduleId, 'name' => $moduleName, 'type' => 'crud',
            'label' => (string) ($modRow['label'] ?? $moduleName),
            'table_name' => (string) ($modRow['table_name'] ?? ''),
        ]);
        $this->dupService->syncRecordFingerprints($moduleMeta, $fields, $recordId, $recordData);
    }

    /** @param array<string, mixed> $incomingPayload @return array<string, FieldMetadata> */
    private function loadCandidateFields(string $prefix, int $moduleId, array $incomingPayload): array
    {
        $fields = [];
        foreach (array_keys($incomingPayload) as $key) {
            if (!is_string($key) || in_array($key, self::PROTECTED_SYNC_KEYS, true)) {
                continue;
            }
            $meta = $this->modRepo->loadFieldMetadata($prefix, $moduleId, $key);
            $isPriority = isset(self::PRIORITY_KEYS[$key]);
            if ($meta !== null && ($meta->duplicateMode !== 'none' || $meta->isUnique || $isPriority)) {
                $fields[$key] = $meta;
            } elseif ($meta === null && $isPriority) {
                $fields[$key] = self::buildSyntheticPriorityField($moduleId, $key);
            }
        }
        uksort(
            $fields,
            static fn(string $a, string $b): int => (self::PRIORITY_KEYS[$b] ?? 50) <=> (self::PRIORITY_KEYS[$a] ?? 50)
        );

        return $fields;
    }

    private static function buildSyntheticPriorityField(int $moduleId, string $key): FieldMetadata
    {
        [$uitypeId, $uitypeName, $matcher] = match ($key) {
            'email'                => [1003, 'email_input', 'email_canonical'],
            'phone'                => [1006, 'phone_input', 'phone_national_digits'],
            'name', 'company_name' => [1001, 'string_input', 'entity_name_fuzzy'],
            default                => [1001, 'string_input', 'exact_normalized'],
        };

        return FieldMetadata::fromRow([
            'id' => 1, 'module_id' => $moduleId, 'field_key' => $key, 'column_expression' => $key,
            'label' => $key, 'uitype_id' => $uitypeId, 'uitype_name' => $uitypeName,
            'duplicate_matcher' => $matcher, 'duplicate_mode' => 'warn',
        ]);
    }

    /**
     * @param array<string, mixed>         $cols
     * @param array<string, FieldMetadata> $fields
     * @param array<string, mixed>         $incomingPayload
     * @return list<array{id: int, field_key: string, priority: int, exact: bool, row: array<string, mixed>}>
     */
    private function collectMatchingCandidates(
        string $prefix,
        string $table,
        array $cols,
        array $fields,
        array $incomingPayload,
    ): array {
        $byId = [];
        foreach ($fields as $key => $field) {
            $rawVal = $incomingPayload[$key] ?? null;
            if (!is_scalar($rawVal) || trim((string) $rawVal) === '') {
                continue;
            }
            [$norm, $hashes] = $this->dupService->computeValueAndTokenHashes(
                $field,
                (string) $rawVal,
                $incomingPayload
            );
            $rows = $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
                'module_id' => $field->moduleId, 'field_key' => $key, 'token_hashes' => $hashes,
                'normalized_value' => $norm, 'exclude_id' => 0, 'title_col' => null,
            ]);
            $this->accumulateFieldMatches($byId, $rows, $field, (string) $rawVal, $incomingPayload);
        }

        $list = array_values($byId);
        usort($list, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return $list;
    }

    /**
     * @param array<int, array{id: int, field_key: string, priority: int, exact: bool, row: array<string, mixed>}> $byId
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $incoming
     */
    private function accumulateFieldMatches(
        array &$byId,
        array $rows,
        FieldMetadata $field,
        string $probeVal,
        array $incoming,
    ): void {
        $key = $field->fieldKey;
        $priority = self::PRIORITY_KEYS[$key] ?? 50;
        $isFuzzy = $field->duplicateMatcher === 'entity_name_fuzzy';

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($byId[$id]) || self::hasContradictingTaxIdentifier($incoming, $row)) {
                continue;
            }
            $exact = true;
            if ($isFuzzy) {
                $sim = FuzzyEntityNameTokenizer::evaluateSimilarity($probeVal, (string) ($row[$key] ?? ''));
                if ($sim['score'] <= 0) {
                    continue;
                }
                $exact = $sim['score'] >= 95;
            }
            $byId[$id] = [
                'id' => $id, 'field_key' => $key, 'priority' => $priority, 'exact' => $exact, 'row' => $row,
            ];
        }
    }

    /** @param array<string, mixed> $incoming @param array<string, mixed> $existing */
    private static function hasContradictingTaxIdentifier(array $incoming, array $existing): bool
    {
        $inTax = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($incoming['tax_identifier'] ?? '')));
        $exTax = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($existing['tax_identifier'] ?? '')));
        $inStripped = (string) preg_replace('/^[A-Z]{2}/', '', $inTax);
        $exStripped = (string) preg_replace('/^[A-Z]{2}/', '', $exTax);

        return $inStripped !== '' && $exStripped !== '' && $inStripped !== $exStripped;
    }

    /**
     * @param array<string, mixed> $incoming
     * @param list<array{id: int, field_key: string, priority: int, exact: bool, row: array<string, mixed>}> $candidates
     * @return array<string, mixed>
     */
    private function decideOutcomeFromCandidates(
        AppTier $targetTier, int $sourceTierId, string $table, array $incoming, array $candidates,
        ConflictResolution $policy,
    ): array {
        $exactTop = array_values(array_filter($candidates, static fn(array $c): bool => $c['exact']));
        $topPriority = $exactTop[0]['priority'] ?? 0;
        $samePriority = array_values(array_filter(
            $exactTop,
            static fn(array $c): bool => $c['priority'] === $topPriority
        ));
        if (count($samePriority) !== 1) {
            return [
                'outcome' => 'ambiguous_conflict', 'matched_id' => null, 'should_update' => false,
                'effective_payload' => $incoming, 'resolution_note' => 'ambiguous_duplicate_candidates',
                'candidate_ids' => array_values(array_map(static fn(array $c): int => $c['id'], $candidates)),
            ];
        }

        $matchedId = $samePriority[0]['id'];
        $existingRow = $this->modRepo->fetchRowById($table, $matchedId) ?? $samePriority[0]['row'];
        [$effective, $note] = $this->resolveMergePayload($targetTier, $sourceTierId, $incoming, $existingRow, $policy);

        return [
            'outcome' => 'link_existing', 'matched_id' => $matchedId, 'should_update' => $effective !== [],
            'effective_payload' => $effective, 'resolution_note' => $note, 'candidate_ids' => [$matchedId],
        ];
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function resolveMergePayload(
        AppTier $targetTier,
        int $sourceTierId,
        array $incoming,
        array $existing,
        ConflictResolution $policy,
    ): array {
        $isWorkspacePolicy = $policy === ConflictResolution::WORKSPACE_WINS
            || $policy === ConflictResolution::CRM_WINS;
        $sourceTier = AppTier::tryFromTierId($sourceTierId);
        $targetWins = ($isWorkspacePolicy && $targetTier->hasCapability('workspace'))
            || ($policy === ConflictResolution::CMS_WINS && $targetTier->hasCapability('cms'));
        if ($targetWins) {
            return [self::buildBackfillEmptyDiff($incoming, $existing), 'linked_target_wins_backfill'];
        }
        $sourceWins = $sourceTier !== null && (
            ($policy === ConflictResolution::CMS_WINS && $sourceTier->hasCapability('cms'))
            || ($isWorkspacePolicy && $sourceTier->hasCapability('workspace'))
        );
        if ($sourceWins) {
            return [self::buildNonEmptyOverwriteDiff($incoming, $existing), 'linked_source_wins_update'];
        }

        $inTs = strtotime((string) ($incoming['updated_at'] ?? $incoming['occurred_at'] ?? '')) ?: 0;
        $exTs = strtotime((string) ($existing['updated_at'] ?? '')) ?: 0;
        $diff = ($inTs > 0 && $inTs >= $exTs)
            ? self::buildNonEmptyOverwriteDiff($incoming, $existing)
            : self::buildBackfillEmptyDiff($incoming, $existing);

        return [$diff, 'linked_last_write_wins'];
    }

    /** @param array<string, mixed> $incoming @param array<string, mixed> $existing @return array<string, mixed> */
    private static function buildBackfillEmptyDiff(array $incoming, array $existing): array
    {
        $diff = [];
        foreach ($incoming as $k => $v) {
            $cur = $existing[$k] ?? null;
            $isEmpty = $cur === null || (is_scalar($cur) && trim((string) $cur) === '');
            $isWritable = !in_array($k, self::PROTECTED_SYNC_KEYS, true) && is_scalar($v) && trim((string) $v) !== '';
            if ($isWritable && $isEmpty) {
                $diff[$k] = $v;
            }
        }
        return $diff;
    }

    /** @param array<string, mixed> $incoming @param array<string, mixed> $existing @return array<string, mixed> */
    private static function buildNonEmptyOverwriteDiff(array $incoming, array $existing): array
    {
        $diff = [];
        foreach ($incoming as $k => $v) {
            if (!in_array($k, self::PROTECTED_SYNC_KEYS, true) && is_scalar($v) && trim((string) $v) !== ''
                && (string) ($existing[$k] ?? '') !== (string) $v
            ) {
                $diff[$k] = $v;
            }
        }
        return $diff;
    }

    /** @param array<string, mixed> $incomingPayload @return array<string, mixed> */
    private static function createNewOutcome(array $incomingPayload): array
    {
        return [
            'outcome' => 'create_new', 'matched_id' => null, 'should_update' => false,
            'effective_payload' => $incomingPayload, 'resolution_note' => null, 'candidate_ids' => [],
        ];
    }
}
