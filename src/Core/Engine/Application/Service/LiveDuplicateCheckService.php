<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Dto\DuplicatePreviewRequestDto;
use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Application\Registry\FieldMechanismRegistry;
use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlDuplicateFingerprintRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Central Axis-3 single-field Duplicate Detection & Fingerprint Synchronization Engine (`#622`).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class LiveDuplicateCheckService
{
    private string $defaultPrefix;
    private FieldMechanismRegistry $registry;
    private SmartPatternEngine $patternEngine;
    private SqlDuplicateFingerprintRepository $fpRepo;
    private SqlRecordDuplicateRepository $modRepo;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
        ?FieldMechanismRegistry $registry = null,
        ?SqlDuplicateFingerprintRepository $fpRepo = null,
        private ?DistributedLockService $lockService = null,
    ) {
        $resolved = $defaultPrefix !== null && TierRegistry::isValidPrefix(trim($defaultPrefix))
            ? trim($defaultPrefix)
            : (new TierPrefixResolver())->resolvePrefix();
        $this->defaultPrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
        $this->registry = $registry ?? FieldMechanismRegistryFactory::createDefault();
        $this->patternEngine = new SmartPatternEngine($this->registry);
        $this->fpRepo = $fpRepo ?? new SqlDuplicateFingerprintRepository($this->pdo, $this->defaultPrefix);
        $this->modRepo = new SqlRecordDuplicateRepository($this->pdo, $this->defaultPrefix);
    }

    /** @return array{duplicate_mode: string, matches: list<array<string, mixed>>} */
    public function previewFieldDuplicates(
        string $moduleName,
        DuplicatePreviewRequestDto $dto,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        $prefix = $this->guardAndResolvePreviewPrefix($mod, $tablePrefix, $context);
        if ($this->pdo === null || $mod === '' || trim($dto->value) === '') {
            return ['duplicate_mode' => 'none', 'matches' => []];
        }

        $modRow = $this->modRepo->resolveModuleRow($prefix, $mod);
        $field = $modRow !== null
            ? $this->modRepo->loadFieldMetadata($prefix, (int) ($modRow['id'] ?? 0), $dto->fieldKey)
            : null;
        if ($field !== null) {
            $this->assertPreviewFieldPermitted($mod, $field->fieldKey, $context);
        }
        if ($modRow === null || $field === null || ($field->duplicateMode === 'none' && !$field->isUnique)) {
            return ['duplicate_mode' => 'none', 'matches' => []];
        }

        return $this->executeFieldDuplicateLookup($prefix, $mod, $modRow, $field, $dto, $context);
    }

    private function assertPreviewFieldPermitted(string $mod, string $fieldKey, PermissionContext $context): void
    {
        if (!$this->guard?->canField($context, $mod, $fieldKey, 'read')
            || !$this->guard->canField($context, $mod, $fieldKey, 'write')
        ) {
            throw PermissionDeniedException::superuserRequired($mod);
        }
    }

    private function guardAndResolvePreviewPrefix(string $mod, ?string $tablePrefix, PermissionContext $context): string
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw PermissionDeniedException::superuserRequired($mod !== '' ? $mod : 'engine');
        }
        $prefix = $this->resolveAuthorizedPrefix($mod, $tablePrefix, $context);
        $this->assertHelpdeskCompanyBound($mod, $context);
        if (!$this->guard->canView($context, 'module', $mod)) {
            throw PermissionDeniedException::superuserRequired($mod);
        }

        return $prefix;
    }

    /**
     * @param array<string, mixed> $modRow
     * @return array{duplicate_mode: string, matches: list<array<string, mixed>>}
     */
    private function executeFieldDuplicateLookup(
        string $prefix,
        string $mod,
        array $modRow,
        FieldMetadata $field,
        DuplicatePreviewRequestDto $dto,
        PermissionContext $context,
    ): array {
        $mode = $field->duplicateMode !== 'none' ? $field->duplicateMode : 'warn';
        $table = (string) ($modRow['table_name'] ?? '');
        [$normalizedVal, $tokenHashes] = $this->computeValueAndTokenHashes($field, $dto->value, $dto->context);
        $cols = ($this->pdo !== null && ($normalizedVal !== '' || $tokenHashes !== []))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $titleCol = self::resolveTitleColumn($cols);
        $rows = $cols !== []
            ? $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
                'module_id'        => (int) ($modRow['id'] ?? 0),
                'field_key'        => $field->fieldKey,
                'token_hashes'     => $tokenHashes,
                'normalized_value' => $normalizedVal,
                'exclude_id'       => max(0, (int) ($dto->excludeRecordId ?? 0)),
                'title_col'        => $titleCol,
            ])
            : [];
        $label = (string) ($modRow['label'] ?? $mod);
        $cards = $rows !== []
            ? $this->formatCollisionCards($prefix, $mod, $label, $field, $rows, $titleCol, $context)
            : [];

        return ['duplicate_mode' => $mode, 'matches' => $cards];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @return array<string, string>
     */
    public function validateBlockingDuplicates(array $fields, array $data, string $table, ?int $recordId): array
    {
        $cols = ($this->pdo !== null && $fields !== [])
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($cols === []) {
            return [];
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->defaultPrefix;
        $errors = [];
        foreach ($fields as $field) {
            $rawVal = $data[$field->fieldKey] ?? null;
            if ($field->duplicateMode !== 'block' || !is_scalar($rawVal) || trim((string) $rawVal) === '') {
                continue;
            }
            [$norm, $hashes] = $this->computeValueAndTokenHashes($field, (string) $rawVal, $data);
            $matches = $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
                'module_id' => $field->moduleId, 'field_key' => $field->fieldKey, 'token_hashes' => $hashes,
                'normalized_value' => $norm, 'exclude_id' => $recordId ?? 0, 'title_col' => null,
            ], true);
            if ($matches !== []) {
                $errors[$field->fieldKey] = sprintf(
                    'A record with a matching value in "%s" already exists.', $field->label
                );
            }
        }

        return $errors;
    }

    /**
     * @template T
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param callable(): T             $callback
     * @return T
     */
    public function executeWithBlockingDuplicateLocks(
        array $fields, array $data, string $table, ?int $recordId, callable $callback,
    ): mixed {
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->defaultPrefix;
        $lockKeys = [];
        foreach ($fields as $field) {
            $rawVal = $data[$field->fieldKey] ?? null;
            if ($field->duplicateMode !== 'block' || !is_scalar($rawVal) || trim((string) $rawVal) === '') {
                continue;
            }
            [$norm, $hashes] = $this->computeValueAndTokenHashes($field, (string) $rawVal, $data);
            foreach ($hashes !== [] ? $hashes : [hash('sha256', strtolower($norm))] as $hash) {
                $lockKeys[] = sprintf('dup:%s%d:%s', $prefix, $field->moduleId, substr($hash, 0, 24));
            }
        }

        return (new DuplicateBlockConcurrencyGuard($this->pdo, $this->lockService, $this))
            ->execute($fields, $data, $table, $recordId, $lockKeys, $callback);
    }

    /** @param array<int, FieldMetadata> $fields @param array<string, mixed> $recordData */
    public function syncRecordFingerprints(
        ModuleMetadata $module, array $fields, int $recordId, array $recordData,
    ): void {
        if ($this->pdo === null || $recordId <= 0) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($module->tableName)) ?? $this->defaultPrefix;
        $hashes = [];
        foreach ($fields as $field) {
            $val = $recordData[$field->fieldKey] ?? null;
            $skip = ($field->duplicateMode === 'none' && !$field->isUnique)
                || !is_scalar($val)
                || trim((string) $val) === '';
            if ($skip) {
                continue;
            }
            [, $tokenHashes] = $this->computeValueAndTokenHashes($field, (string) $val, $recordData);
            if ($tokenHashes !== []) {
                $hashes[$field->fieldKey] = $tokenHashes[0];
            }
        }
        $sa = (int) ($recordData['special_access'] ?? 1);
        $this->fpRepo->syncRecordFingerprints($prefix, $module->id, $recordId, $hashes, $sa);
    }

    /**
     * @param array<string, mixed> $context
     * @return array{0: string, 1: list<string>}
     */
    private function computeValueAndTokenHashes(FieldMetadata $field, string $rawValue, array $context): array
    {
        $normalized = trim($rawValue);
        if ($field->inputPattern !== null && $field->inputPattern !== '') {
            $eval = $this->patternEngine->evaluate($field->inputPattern, $normalized, $context, $field->label);
            if ($eval->isValid) {
                $normalized = $eval->storageValue;
            }
        }

        $matcherKey = ($field->duplicateMatcher !== null && $field->duplicateMatcher !== '')
            ? $field->duplicateMatcher
            : 'exact_normalized';
        $matcher = $this->registry->getDuplicateMatcher($matcherKey)
            ?? $this->registry->getDuplicateMatcher('exact_normalized');
        $tokens = $matcher !== null ? $matcher->buildTokens($normalized, $field, $context) : [$normalized];
        $hashes = array_values(array_unique(array_map(
            static fn(string $tok): string => hash('sha256', $tok),
            array_filter($tokens, static fn(string $t): bool => $t !== '')
        )));

        return [$normalized, $hashes];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function formatCollisionCards(
        string $prefix,
        string $mod,
        string $moduleLabel,
        FieldMetadata $field,
        array $rows,
        ?string $titleCol,
        PermissionContext $context,
    ): array {
        $filtered = $this->filterVisibleDuplicateRows($mod, $rows, $context);
        $canReadOwner = $this->guard?->canField($context, $mod, 'owner', 'read') ?? false;
        $isStaffTier = in_array($prefix, [AppTier::panel()->prefix(), AppTier::crm()->prefix()], true)
            && !in_array($context->actorTierId, [AppTier::helpdesk()->tierId(), AppTier::shop()->tierId()], true);
        $ownerIds = $canReadOwner
            ? array_values(array_filter(array_map(static fn(array $r): int => (int) ($r['owner'] ?? 0), $filtered)))
            : [];
        $ownerNames = $ownerIds !== [] ? $this->fpRepo->resolveOwnerDisplayNames($prefix, $ownerIds) : [];
        $canReadTitleField = $titleCol !== null
            && ($this->guard?->canField($context, $mod, $titleCol, 'read') ?? false);

        $cards = [];
        foreach ($filtered as $row) {
            $canReadRecord = $this->guard?->canRecord($context, $row + ['module_name' => $mod], 'read') ?? false;
            $oid = (int) ($row['owner'] ?? 0);
            $id = (int) ($row['id'] ?? 0);
            $title = self::resolveCollisionCardTitle($row, $id, $titleCol, $canReadRecord, $canReadTitleField);
            $showOwner = $canReadOwner && ($canReadRecord || $isStaffTier);
            $cards[] = [
                'id' => $canReadRecord ? $id : null, 'can_open' => $canReadRecord && $id > 0,
                'module_name' => $mod, 'module_label' => $moduleLabel, 'title' => $title,
                'matched_field' => $field->fieldKey, 'matched_field_label' => $field->label,
                'owner_name' => $showOwner ? ($ownerNames[$oid] ?? null) : null,
            ];
        }

        return $cards;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterVisibleDuplicateRows(string $mod, array $rows, PermissionContext $context): array
    {
        $filtered = [];
        foreach ($rows as $row) {
            $active = (int) ($row['special_access'] ?? 1) === 1;
            if ($active && $this->passesHelpdeskRowCompanyIsolation($mod, $row, $context)) {
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    /** @param array<string, mixed> $row */
    private static function resolveCollisionCardTitle(
        array $row,
        int $id,
        ?string $titleCol,
        bool $canReadRecord,
        bool $canReadTitleField,
    ): ?string {
        if (!$canReadRecord) {
            return null;
        }
        if ($canReadTitleField && $titleCol !== null && !empty($row[$titleCol])) {
            return (string) $row[$titleCol];
        }

        return "#{$id}";
    }

    /** @param array<string, mixed> $row */
    private function passesHelpdeskRowCompanyIsolation(string $mod, array $row, PermissionContext $context): bool
    {
        $bypass = $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || ($this->guard?->canView($context, 'all_companies', $mod) ?? false)
            || !array_key_exists('company_id', $row);

        return $bypass || (
            $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) ($row['company_id'] ?? 0) === $context->actorCompanyId
        );
    }

    private function resolveAuthorizedPrefix(string $mod, ?string $tablePrefix, PermissionContext $context): string
    {
        CrossTierBoundaryGuard::assertModuleTierBoundary($mod, $context);
        $requestedLevel = null;
        if ($tablePrefix !== null && trim($tablePrefix) !== '') {
            $cand = trim($tablePrefix);
            $tier = TierRegistry::isValidPrefix($cand) ? AppTier::tryFromPrefix($cand) : null;
            if ($tier === null) {
                throw new PermissionDeniedException(sprintf('Invalid tier table prefix "%s".', $cand));
            }
            $requestedLevel = $tier->value;
        }
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($requestedLevel, $context);

        return $safeLevel !== null
            ? (AppTier::tryFromProfile($safeLevel)?->prefix() ?? $this->defaultPrefix)
            : $this->defaultPrefix;
    }

    private function assertHelpdeskCompanyBound(string $mod, PermissionContext $context): void
    {
        if (
            $context->actorTierId === AppTier::from('helpdesk')->tierId()
            && !($this->guard?->canView($context, 'all_companies', $mod) ?? false)
            && ($context->actorCompanyId === null || $context->actorCompanyId <= 0)
        ) {
            throw PermissionDeniedException::ownerRequired($mod, 0);
        }
    }

    /** @param array<string, mixed> $cols */
    private static function resolveTitleColumn(array $cols): ?string
    {
        foreach (['name', 'company_name', 'title', 'subject', 'label', 'email'] as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }
}
