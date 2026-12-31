<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Dto\DuplicatePreviewRequestDto;
use App\Core\Engine\Application\FieldMechanism\{FuzzyEntityNameTokenizer, SmartPatternEngine};
use App\Core\Engine\Application\Registry\{FieldMechanismRegistry, FieldMechanismRegistryFactory};
use App\Core\Engine\Application\Security\{CrossTierBoundaryGuard, PermissionGuard};
use App\Core\Engine\Application\Service\Support\DuplicateCollisionCardFormatter;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Core\Engine\Infrastructure\Repository\{SqlDuplicateFingerprintRepository, SqlRecordDuplicateRepository};
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Central Axis-3 single-field Duplicate Detection & Fingerprint Synchronization Engine (`#622`).
 */
final readonly class LiveDuplicateCheckService
{
    public const string OVERRIDE_REASON_KEY = '_duplicate_override_reason';
    private const string SETTING_DEFAULT_COUNTRY = 'regional.default_country_code';

    private string $defaultPrefix;
    private FieldMechanismRegistry $registry;
    private SmartPatternEngine $patternEngine;
    private SqlDuplicateFingerprintRepository $fpRepo;
    private SqlRecordDuplicateRepository $modRepo;
    private DuplicateCollisionCardFormatter $cardFormatter;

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
        $this->cardFormatter = new DuplicateCollisionCardFormatter(
            $this->pdo, $this->guard, $this->fpRepo, $this->modRepo
        );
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

    /** @param array<int, FieldMetadata> $fields @param array<string, mixed> $data @return array<string, string> */
    public function validateBlockingDuplicates(
        array $fields, array $data, string $table, ?int $recordId, ?PermissionContext $context = null,
    ): array {
        $cols = ($this->pdo !== null && $fields !== [])
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($cols === []) {
            return [];
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->defaultPrefix;
        $enriched = $this->withTierCountryContext($prefix, $data);
        $enriched['_scoped_company_id'] = $this->resolveWriteScopedCompanyId($context, $enriched);
        $reason = trim((string) ($data[self::OVERRIDE_REASON_KEY] ?? ''));
        $errors = [];
        foreach ($fields as $field) {
            $err = $this->checkSingleFieldWritePolicy($prefix, $table, $cols, $field, $enriched, $recordId, $reason);
            if ($err !== null) {
                $errors[$field->fieldKey] = $err;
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
        array $fields,
        array $data,
        string $table,
        ?int $recordId,
        callable $callback,
        ?PermissionContext $context = null,
    ): mixed {
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->defaultPrefix;
        $enriched = $this->withTierCountryContext($prefix, $data);
        $lockKeys = [];
        foreach ($fields as $field) {
            $rawVal = $data[$field->fieldKey] ?? null;
            if (!in_array($field->duplicateMode, ['block', 'require_reason'], true)
                || !is_scalar($rawVal) || trim((string) $rawVal) === ''
            ) {
                continue;
            }
            [$norm, $hashes] = $this->computeValueAndTokenHashes($field, (string) $rawVal, $enriched, true);
            foreach ($hashes !== [] ? $hashes : [hash('sha256', strtolower($norm))] as $hash) {
                $lockKeys[] = sprintf('dup:%s%d:%s', $prefix, $field->moduleId, substr($hash, 0, 24));
            }
        }
        return (new DuplicateBlockConcurrencyGuard($this->pdo, $this->lockService, $this))
            ->execute($fields, $data, $table, $recordId, $lockKeys, $callback, $context);
    }

    /** @param array<int, FieldMetadata> $fields @param array<string, mixed> $recordData */
    public function syncRecordFingerprints(
        ModuleMetadata $module, array $fields, int $recordId, array $recordData,
    ): void {
        if ($this->pdo === null || $recordId <= 0) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($module->tableName)) ?? $this->defaultPrefix;
        $enriched = $this->withTierCountryContext($prefix, $recordData);
        $hashesByField = [];
        foreach ($fields as $field) {
            $val = $recordData[$field->fieldKey] ?? null;
            $active = $field->duplicateMode !== 'none' || $field->isUnique || $field->duplicateMatcher !== null;
            if ($active && is_scalar($val) && trim((string) $val) !== '') {
                [, $hashes] = $this->computeValueAndTokenHashes($field, (string) $val, $enriched);
                if ($hashes !== []) {
                    $hashesByField[$field->fieldKey] = $hashes;
                }
            }
        }
        $this->fpRepo->syncRecordFingerprints(
            $prefix, $module->id, $recordId, $hashesByField, (int) ($recordData['special_access'] ?? 1)
        );
    }

    /**
     * @param array<string, mixed> $context
     * @return array{0: string, 1: list<string>}
     */
    public function computeValueAndTokenHashes(
        FieldMetadata $field,
        string $rawValue,
        array $context = [],
        bool $exactTokensOnly = false,
    ): array {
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
        if ($exactTokensOnly) {
            $tokens = array_values(array_filter(
                $tokens,
                static fn(string $t): bool => !FuzzyEntityNameTokenizer::isBlockingToken($t)
            ));
        }
        $hashes = array_values(array_unique(array_map(
            static fn(string $tok): string => hash('sha256', $tok),
            array_filter($tokens, static fn(string $t): bool => $t !== '')
        )));

        return [$normalized, $hashes];
    }

    /** @param array<int, FieldMetadata> $fields */
    public function backfillModuleFingerprints(ModuleMetadata $module, array $fields, int $limit = 5000): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        $fieldKeys = array_values(array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $fields));
        $rows = $this->modRepo->fetchActiveRowsForBackfill($module->tableName, $fieldKeys, $limit);
        foreach ($rows as $row) {
            $this->syncRecordFingerprints($module, $fields, (int) ($row['id'] ?? 0), $row);
        }

        return count($rows);
    }

    /** @param array<string, mixed> $cols @param array<string, mixed> $enriched */
    private function checkSingleFieldWritePolicy(
        string $prefix, string $table, array $cols, FieldMetadata $field,
        array $enriched, ?int $recordId, string $reason,
    ): ?string {
        $mode = $field->duplicateMode;
        $rawVal = $enriched[$field->fieldKey] ?? null;
        $bypassed = !in_array($mode, ['block', 'require_reason'], true) || !is_scalar($rawVal)
            || trim((string) $rawVal) === '' || ($mode === 'require_reason' && mb_strlen($reason, 'UTF-8') >= 3);
        if ($bypassed) {
            return null;
        }
        [$norm, $hashes] = $this->computeValueAndTokenHashes($field, (string) $rawVal, $enriched, true);
        $scopedCid = isset($enriched['_scoped_company_id']) && is_int($enriched['_scoped_company_id'])
            ? $enriched['_scoped_company_id']
            : null;
        $matches = $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
            'module_id' => $field->moduleId, 'field_key' => $field->fieldKey, 'token_hashes' => $hashes,
            'normalized_value' => $norm, 'exclude_id' => $recordId ?? 0, 'title_col' => null,
            'company_id' => $scopedCid,
        ], true);
        $msg = $mode === 'require_reason'
            ? sprintf('Field "%s" matches an existing record. Provide a reason to continue.', $field->label)
            : sprintf('A record with a matching value in "%s" already exists.', $field->label);
        return $matches === [] ? null : $msg;
    }

    private function assertPreviewFieldPermitted(string $mod, string $fieldKey, PermissionContext $context): void
    {
        if (
            !$this->guard?->canField($context, $mod, $fieldKey, 'read')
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
        [$norm, $hashes] = $this->computeValueAndTokenHashes(
            $field,
            $dto->value,
            $this->withTierCountryContext($prefix, $dto->context)
        );
        $cols = ($this->pdo !== null && ($norm !== '' || $hashes !== []))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $titleCol = self::resolveTitleColumn($cols);
        $rows = $cols !== []
            ? $this->fpRepo->findMatchingRows($prefix, $table, $cols, [
                'module_id' => (int) ($modRow['id'] ?? 0), 'field_key' => $field->fieldKey,
                'token_hashes' => $hashes, 'normalized_value' => $norm,
                'exclude_id' => max(0, (int) ($dto->excludeRecordId ?? 0)), 'title_col' => $titleCol,
                'company_id' => $this->resolveReadScopedCompanyId($mod, $context),
            ])
            : [];
        if ($rows === []) {
            return ['duplicate_mode' => $mode, 'matches' => []];
        }
        $probe = $norm !== '' ? $norm : $dto->value;
        $cards = $this->cardFormatter->formatCards([
            'prefix' => $prefix, 'module_name' => $mod, 'module_label' => (string) ($modRow['label'] ?? $mod),
            'field' => $field, 'probe_value' => $probe, 'title_col' => $titleCol,
        ], $rows, $context);

        return ['duplicate_mode' => $mode, 'matches' => $cards];
    }

    /** @param array<string, mixed> $context @return array<string, mixed> */
    private function withTierCountryContext(string $prefix, array $context): array
    {
        if (isset($context['_tier_country']) && is_scalar($context['_tier_country'])) {
            return $context;
        }
        $tierCountry = $this->cardFormatter->readTierLocalSetting($prefix, self::SETTING_DEFAULT_COUNTRY);
        if ($tierCountry !== null && $tierCountry !== '') {
            $context['_tier_country'] = $tierCountry;
        }

        return $context;
    }

    private function resolveAuthorizedPrefix(string $mod, ?string $tablePrefix, PermissionContext $context): string
    {
        CrossTierBoundaryGuard::assertModuleTierBoundary($mod, $context);
        $cand = $tablePrefix !== null ? trim($tablePrefix) : '';
        $tier = ($cand !== '' && TierRegistry::isValidPrefix($cand)) ? AppTier::tryFromPrefix($cand) : null;
        if ($cand !== '' && $tier === null) {
            throw new PermissionDeniedException(sprintf('Invalid tier table prefix "%s".', $cand));
        }
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($tier?->value, $context);
        $tierPrefix = $safeLevel !== null ? AppTier::tryFromProfile($safeLevel)?->prefix() : null;

        return $tierPrefix ?? $this->defaultPrefix;
    }

    /** @param array<string, mixed> $enriched */
    private function resolveWriteScopedCompanyId(?PermissionContext $context, array $enriched): ?int
    {
        if (
            $context === null
            || !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || PermissionGuard::hasSuperuserCapability($context)
        ) {
            return null;
        }
        $payloadCid = isset($enriched['company_id']) && is_numeric($enriched['company_id'])
            ? (int) $enriched['company_id']
            : 0;
        $cid = $payloadCid > 0 ? $payloadCid : (int) ($context->actorCompanyId ?? 0);

        return $cid > 0 ? $cid : null;
    }

    private function resolveReadScopedCompanyId(string $mod, PermissionContext $context): ?int
    {
        $isolated = TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !($this->guard?->canView($context, 'all_companies', $mod) ?? false);

        return ($isolated && $context->actorCompanyId !== null && $context->actorCompanyId > 0)
            ? $context->actorCompanyId
            : null;
    }

    private function assertHelpdeskCompanyBound(string $mod, PermissionContext $context): void
    {
        if (
            TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !($this->guard?->canView($context, 'all_companies', $mod) ?? false)
            && ($context->actorCompanyId === null || $context->actorCompanyId <= 0)
        ) {
            throw PermissionDeniedException::ownerRequired($mod, 0);
        }
    }

    /** @param array<string, mixed> $cols */
    public static function resolveTitleColumn(array $cols): ?string
    {
        foreach (['name', 'company_name', 'formatted_name', 'title', 'subject', 'label', 'email'] as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }
}
