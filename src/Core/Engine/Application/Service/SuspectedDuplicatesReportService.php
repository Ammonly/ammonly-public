<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\FieldMechanism\FuzzyEntityNameTokenizer;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlDuplicateFingerprintRepository;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Generates tier-local "Suspected Duplicates" clean-up clusters (`GET /api/v1/engine/{module}/suspected-duplicates`)
 * by grouping `{prefix}core_duplicate_fingerprints` collisions and enforcing `canRecord` BOLA + Helpdesk isolation.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class SuspectedDuplicatesReportService
{
    private string $defaultPrefix;
    private SqlDuplicateFingerprintRepository $fpRepo;
    private SqlRecordDuplicateRepository $modRepo;
    private LiveDuplicateCheckService $liveService;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
        ?LiveDuplicateCheckService $liveService = null,
    ) {
        $resolved = $defaultPrefix !== null && TierRegistry::isValidPrefix(trim($defaultPrefix))
            ? trim($defaultPrefix)
            : (new TierPrefixResolver())->resolvePrefix();
        $this->defaultPrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
        $this->fpRepo = new SqlDuplicateFingerprintRepository($this->pdo, $this->defaultPrefix);
        $this->modRepo = new SqlRecordDuplicateRepository($this->pdo, $this->defaultPrefix);
        $this->liveService = $liveService
            ?? new LiveDuplicateCheckService($this->pdo, $this->guard, $this->defaultPrefix);
    }

    /**
     * @return array{
     *     module_name: string,
     *     can_merge: bool,
     *     total_groups: int,
     *     groups: list<array<string, mixed>>
     * }
     */
    public function listSuspectedDuplicateGroups(
        string $moduleName,
        PermissionContext $context,
        ?string $tablePrefix = null,
        int $limit = 25,
    ): array {
        $mod = strtolower(trim($moduleName));
        $prefix = $this->guardAndResolvePrefix($mod, $tablePrefix, $context);
        $canMerge = $this->guard?->canAction($context, 'merge_records', $mod) ?? false;
        if ($this->pdo === null || $mod === '') {
            return ['module_name' => $mod, 'can_merge' => $canMerge, 'total_groups' => 0, 'groups' => []];
        }

        $modRow = $this->modRepo->resolveModuleRow($prefix, $mod);
        $table = is_array($modRow) ? (string) ($modRow['table_name'] ?? '') : '';
        $moduleId = is_array($modRow) ? (int) ($modRow['id'] ?? 0) : 0;
        if ($moduleId <= 0 || $table === '' || !SqlIdentifierValidator::isValid($table)) {
            return ['module_name' => $mod, 'can_merge' => $canMerge, 'total_groups' => 0, 'groups' => []];
        }

        $this->ensureFingerprintsSeeded($prefix, $moduleId, $mod, $modRow);
        $rawClusters = $this->modRepo->queryDuplicateClusters($prefix, $moduleId, max(1, min(100, $limit)));
        $groups = $this->hydrateAuthorizedGroups($prefix, $mod, $table, $moduleId, $rawClusters, $context);

        return [
            'module_name'  => $mod,
            'can_merge'    => $canMerge,
            'total_groups' => count($groups),
            'groups'       => $groups,
        ];
    }

    /** @param array<string, mixed> $modRow */
    private function ensureFingerprintsSeeded(string $prefix, int $moduleId, string $mod, array $modRow): void
    {
        if ($this->pdo === null || $this->modRepo->hasModuleFingerprints($prefix, $moduleId)) {
            return;
        }
        try {
            $fields = (new SqlMetadataRepository($this->pdo, tablePrefix: $prefix))->findFields($moduleId);
        } catch (PDOException) {
            return;
        }

        $meta = ModuleMetadata::fromRow([
            'id' => $moduleId, 'name' => $mod, 'type' => 'crud',
            'label' => (string) ($modRow['label'] ?? $mod), 'table_name' => (string) ($modRow['table_name'] ?? ''),
        ]);
        $this->liveService->backfillModuleFingerprints($meta, $fields, 1000);
    }

    /**
     * @param list<array{field_key: string, token_hash: string, cnt: int}> $clusters
     * @return list<array<string, mixed>>
     */
    private function hydrateAuthorizedGroups(
        string $prefix,
        string $mod,
        string $table,
        int $moduleId,
        array $clusters,
        PermissionContext $context,
    ): array {
        if ($this->pdo === null || $clusters === []) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $titleCol = LiveDuplicateCheckService::resolveTitleColumn($cols);
        $seenSignatures = [];
        $groups = [];

        foreach ($clusters as $cluster) {
            $fk = $cluster['field_key'];
            if ($fk === '' || !($this->guard?->canField($context, $mod, $fk, 'read') ?? false)) {
                continue;
            }
            $fieldMeta = $this->modRepo->loadFieldMetadata($prefix, $moduleId, $fk);
            $scopedCid = (
                \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCompanyIsolationForContext($context)
                && !$this->guard->canView($context, 'all_companies', $mod)
            ) ? $context->actorCompanyId : null;
            $rows = $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
                'module_id' => $moduleId, 'field_key' => $fk, 'token_hashes' => [$cluster['token_hash']],
                'normalized_value' => '', 'exclude_id' => 0, 'title_col' => $titleCol,
                'company_id' => $scopedCid,
            ]);
            $authorized = $this->filterAuthorizedClusterRows($mod, $fk, $fieldMeta?->duplicateMatcher, $rows, $context);
            if (count($authorized) < 2) {
                continue;
            }
            $ids = array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $authorized);
            sort($ids);
            $sig = $fk . ':' . implode('-', $ids);
            if (isset($seenSignatures[$sig])) {
                continue;
            }
            $seenSignatures[$sig] = true;
            $groups[] = $this->formatClusterGroup(
                $prefix,
                $mod,
                $fk,
                $fieldMeta !== null ? $fieldMeta->label : $fk,
                $titleCol,
                $authorized,
                $context
            );
        }

        return $groups;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterAuthorizedClusterRows(
        string $mod,
        string $fieldKey,
        ?string $matcher,
        array $rows,
        PermissionContext $context,
    ): array {
        $visible = [];
        foreach ($rows as $row) {
            if (
                (int) ($row['special_access'] ?? 1) === 1
                && ($this->guard?->canRecord($context, $row + ['module_name' => $mod], 'read') ?? false)
            ) {
                $visible[] = $row;
            }
        }
        if (count($visible) < 2 || $matcher !== 'entity_name_fuzzy') {
            return $visible;
        }

        $anchor = (string) ($visible[0][$fieldKey] ?? '');

        return array_values(array_filter(
            $visible,
            static fn(array $r): bool =>
                FuzzyEntityNameTokenizer::evaluateSimilarity($anchor, (string) ($r[$fieldKey] ?? ''))['score'] >= 75
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function formatClusterGroup(
        string $prefix,
        string $mod,
        string $fieldKey,
        string $fieldLabel,
        ?string $titleCol,
        array $rows,
        PermissionContext $context,
    ): array {
        $canReadOwner = $this->guard?->canField($context, $mod, 'owner', 'read') ?? false;
        $ownerIds = $canReadOwner
            ? array_values(array_map(static fn(array $r): int => (int) ($r['owner'] ?? 0), $rows))
            : [];
        $owners = $ownerIds !== [] ? $this->fpRepo->resolveOwnerDisplayNames($prefix, $ownerIds) : [];
        $canReadTitle = $titleCol !== null && ($this->guard?->canField($context, $mod, $titleCol, 'read') ?? false);

        $records = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $oid = (int) ($r['owner'] ?? 0);
            $records[] = [
                'id'            => $id,
                'title'         => ($canReadTitle && $titleCol !== null && !empty($r[$titleCol]))
                    ? (string) $r[$titleCol]
                    : "#{$id}",
                'matched_value' => (string) ($r[$fieldKey] ?? ''),
                'owner_name'    => $canReadOwner ? ($owners[$oid] ?? null) : null,
                'updated_at'    => !empty($r['updated_at']) ? substr((string) $r['updated_at'], 0, 16) : null,
            ];
        }

        return [
            'field_key'   => $fieldKey,
            'field_label' => $fieldLabel,
            'record_ids'  => array_map(static fn(array $rec): int => $rec['id'], $records),
            'records'     => $records,
        ];
    }

    private function guardAndResolvePrefix(string $mod, ?string $tablePrefix, PermissionContext $context): string
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw PermissionDeniedException::superuserRequired($mod !== '' ? $mod : 'engine');
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($mod, $context);
        $cand = $tablePrefix !== null ? trim($tablePrefix) : '';
        $tier = ($cand !== '' && TierRegistry::isValidPrefix($cand)) ? AppTier::tryFromPrefix($cand) : null;
        if ($cand !== '' && $tier === null) {
            throw new PermissionDeniedException(sprintf('Invalid tier table prefix "%s".', $cand));
        }
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($tier?->value, $context);
        if (!$this->guard->canView($context, 'module', $mod)) {
            throw PermissionDeniedException::superuserRequired($mod);
        }
        if (
            \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !$this->guard->canView($context, 'all_companies', $mod)
            && ($context->actorCompanyId === null || $context->actorCompanyId <= 0)
        ) {
            throw PermissionDeniedException::ownerRequired($mod, 0);
        }
        $tierPrefix = $safeLevel !== null ? AppTier::tryFromProfile($safeLevel)?->prefix() : null;

        return $tierPrefix ?? $this->defaultPrefix;
    }
}
