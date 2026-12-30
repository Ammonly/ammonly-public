<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Enriches audit log records (create, read, update, delete, actions) with batch-loaded,
 * tenant- and lifecycle-scoped target record labels and resolved old/new field values.
 */
final class AuditLogRecordEnricher
{
    /** @var array<int|string, string> */
    private const array LIFECYCLE_STATUS_LABELS = [
        '0' => 'Hidden', '1' => 'Available', '2' => 'Archived', '3' => 'Deleted',
    ];

    /** @var list<string> */
    private const array BOOLEAN_UITYPES = ['boolean_toggle', 'superuser_toggle', 'boolean', 'toggle'];

    /** @var list<string> */
    private const array USER_FIELD_KEYS = ['owner', 'created_by', 'user_id', 'actor_id'];

    private const string KEY_RECORD_ID_LABEL = 'record_id_label';
    private const string VIEW_ALL_COMPANIES = 'all_companies';

    /** @var array<string, array<string, FieldMetadata>> */
    private array $moduleFieldsCache = [];

    /** @var array<string, bool> */
    private array $companyTableCache = [];

    private readonly PolymorphicRelationLabelResolver $polyResolver;

    public function __construct(
        private readonly ?MetadataRepositoryInterface $metadata = null,
        ?PolymorphicRelationLabelResolver $polyResolver = null,
        private readonly ?PermissionGuard $guard = null,
    ) {
        $this->polyResolver = $polyResolver ?? new PolymorphicRelationLabelResolver($this->guard);
    }

    /**
     * Enriches a list of grid rows when audit columns are present in O(tables) SQL queries.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function enrichRows(array $rows, PDO $pdo, ?PermissionContext $context = null): array
    {
        if ($rows === []) {
            return [];
        }

        $neededByModule = $this->collectBatchLabelRequirements($rows);
        $resolvedLabels = ($this->metadata !== null && $neededByModule !== [])
            ? $this->polyResolver->batchResolveByModules($pdo, $neededByModule, $this->metadata, $context)
            : [];

        foreach ($rows as &$row) {
            $this->enrichRowWithResolvedLabels($row, $resolvedLabels, $context);
        }
        unset($row);

        return $rows;
    }

    /** @param array<string, mixed> $row */
    public function enrichSingleRow(array &$row, PDO $pdo, ?PermissionContext $context = null): void
    {
        $enriched = $this->enrichRows([$row], $pdo, $context);
        $row = $enriched[0];
    }

    /** @param list<array<string, mixed>> $rows @return array<string, list<int>> */
    private function collectBatchLabelRequirements(array $rows): array
    {
        if ($this->metadata === null) {
            return [];
        }

        $needed = [];
        foreach ($rows as $row) {
            $moduleName = $this->extractTrimmedString($row, 'module_name');
            if ($moduleName === null) {
                continue;
            }
            $this->collectRowRecordIdTarget($row, $moduleName, $needed);
            $this->collectRowRelationalValueTargets($row, $moduleName, $needed);
        }

        $grouped = [];
        foreach ($needed as $module => $idMap) {
            $grouped[$module] = array_values($idMap);
        }
        return $grouped;
    }

    /** @param array<string, mixed> $row @param array<string, array<int, int>> $needed */
    private function collectRowRecordIdTarget(array $row, string $moduleName, array &$needed): void
    {
        if (isset($row[self::KEY_RECORD_ID_LABEL]) || !isset($row['record_id']) || !is_numeric($row['record_id'])) {
            return;
        }
        $recordId = (int) $row['record_id'];
        if ($recordId > 0) {
            $needed[$moduleName][$recordId] = $recordId;
        }
    }

    /** @param array<string, mixed> $row @param array<string, array<int, int>> $needed */
    private function collectRowRelationalValueTargets(array $row, string $moduleName, array &$needed): void
    {
        $fieldKey = $this->extractTrimmedString($row, 'field_key');
        if ($fieldKey === null) {
            return;
        }
        $field = $this->findModuleField($moduleName, $fieldKey);
        $targetModule = $this->resolveRelationalTargetModule($fieldKey, $field);
        if ($targetModule === null) {
            return;
        }

        foreach (['old_value', 'new_value'] as $col) {
            if (!isset($row[$col]) || !is_scalar($row[$col])) {
                continue;
            }
            $rawVal = (string) $row[$col];
            if (
                $rawVal !== ''
                && $this->resolveStaticOrPicklistValue($rawVal, $fieldKey, $field) === null
                && ctype_digit($rawVal)
                && (int) $rawVal > 0
            ) {
                $id = (int) $rawVal;
                $needed[$targetModule][$id] = $id;
            }
        }
    }

    /** @param array<string, mixed> $row @param array<string, array<int, string>> $resolvedLabels */
    private function enrichRowWithResolvedLabels(array &$row, array $resolvedLabels, ?PermissionContext $context): void
    {
        $moduleName = $this->extractTrimmedString($row, 'module_name');
        if ($moduleName === null) {
            return;
        }

        $this->applyRecordIdLabel($row, $moduleName, $resolvedLabels, $context);
        $this->applyAuditUpdateValues($row, $moduleName, $resolvedLabels);
    }

    /** @param array<string, mixed> $row @param array<string, array<int, string>> $resolvedLabels */
    private function applyRecordIdLabel(
        array &$row,
        string $moduleName,
        array $resolvedLabels,
        ?PermissionContext $context,
    ): void {
        if (isset($row[self::KEY_RECORD_ID_LABEL]) || !isset($row['record_id']) || !is_numeric($row['record_id'])) {
            return;
        }
        $recordId = (int) $row['record_id'];
        if ($recordId <= 0) {
            return;
        }

        $liveLabel = $this->lookupResolvedLabel($resolvedLabels, $moduleName, $recordId);
        if ($liveLabel !== null) {
            $row[self::KEY_RECORD_ID_LABEL] = "{$liveLabel} (#{$recordId})";
            $row['record_id_id'] = (string) $recordId;
            $row['record_id_module'] = $moduleName;
            return;
        }

        $fallbackLabel = $this->extractLabelFromJsonPayload(
            $row['snapshot'] ?? $row['payload'] ?? null,
            $moduleName,
            $recordId,
            $context
        );
        if ($fallbackLabel !== null) {
            $row[self::KEY_RECORD_ID_LABEL] = "{$fallbackLabel} (#{$recordId})";
        }
    }

    /** @param array<string, array<int, string>> $resolvedLabels */
    private function lookupResolvedLabel(array $resolvedLabels, string $moduleName, int $recordId): ?string
    {
        $label = $resolvedLabels[$moduleName][$recordId] ?? null;

        return ($label !== null && $label !== '' && $label !== '#' . $recordId) ? $label : null;
    }

    private function extractLabelFromJsonPayload(
        mixed $rawJson,
        string $moduleName,
        int $recordId,
        ?PermissionContext $context,
    ): ?string {
        if (!is_string($rawJson) || trim($rawJson) === '') {
            return null;
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !$this->isSnapshotVisibleToContext($decoded, $moduleName, $recordId, $context)) {
            return null;
        }
        $derived = $this->polyResolver->deriveRowLabel($decoded, $recordId);

        return $derived !== '#' . $recordId ? $derived : null;
    }

    /** @param array<string, mixed> $decoded */
    private function isSnapshotVisibleToContext(
        array $decoded,
        string $moduleName,
        int $recordId,
        ?PermissionContext $context,
    ): bool {
        if (array_key_exists('special_access', $decoded) && (int) $decoded['special_access'] === 0) {
            return false;
        }
        if ($context === null) {
            return true;
        }
        $isIsolated = TierAccessPolicy::hasCompanyIsolationForContext($context);
        $hasAllCompanies = $isIsolated
            && $this->guard !== null
            && $this->guard->canView($context, self::VIEW_ALL_COMPANIES, $moduleName);

        return $context->isAuthenticated() && (
            !$isIsolated
            || $hasAllCompanies
            || $this->matchesHelpdeskCompanySnapshot($decoded, $moduleName, $recordId, $context->actorCompanyId)
        );
    }

    /** @param array<string, mixed> $decoded */
    private function matchesHelpdeskCompanySnapshot(
        array $decoded,
        string $moduleName,
        int $recordId,
        ?int $actorCompanyId,
    ): bool {
        if ($actorCompanyId === null || $actorCompanyId <= 0) {
            return false;
        }
        if (array_key_exists('company_id', $decoded)) {
            return (int) $decoded['company_id'] === $actorCompanyId;
        }

        return !$this->isCompaniesTableModule($moduleName) || $recordId === $actorCompanyId;
    }

    private function isCompaniesTableModule(string $moduleName): bool
    {
        if (!isset($this->companyTableCache[$moduleName])) {
            $tableName = '';
            try {
                $tableName = $this->metadata?->findModule($moduleName)->tableName ?? '';
            } catch (Exception) {
                $tableName = '';
            }
            $this->companyTableCache[$moduleName] = str_ends_with($tableName, 'mod_companies_records');
        }

        return $this->companyTableCache[$moduleName];
    }

    /** @param array<string, mixed> $row @param array<string, array<int, string>> $resolvedLabels */
    private function applyAuditUpdateValues(array &$row, string $moduleName, array $resolvedLabels): void
    {
        $fieldKey = $this->extractTrimmedString($row, 'field_key');
        if ($fieldKey === null) {
            return;
        }
        $field = $this->findModuleField($moduleName, $fieldKey);
        foreach (['old_value', 'new_value'] as $col) {
            if (isset($row[$col]) && is_scalar($row[$col]) && (string) $row[$col] !== '') {
                $row[$col] = $this->formatAuditFieldValue((string) $row[$col], $fieldKey, $field, $resolvedLabels);
            }
        }
    }

    /** @param array<string, array<int, string>> $resolvedLabels */
    private function formatAuditFieldValue(
        string $rawVal,
        string $fieldKey,
        ?FieldMetadata $field,
        array $resolvedLabels,
    ): string {
        $staticResolved = $this->resolveStaticOrPicklistValue($rawVal, $fieldKey, $field);
        if ($staticResolved !== null) {
            return $staticResolved;
        }
        $targetModule = $this->resolveRelationalTargetModule($fieldKey, $field);
        if ($targetModule !== null && ctype_digit($rawVal) && (int) $rawVal > 0) {
            $id = (int) $rawVal;
            $relLabel = $this->lookupResolvedLabel($resolvedLabels, $targetModule, $id);
            if ($relLabel !== null) {
                return "{$relLabel} (#{$id})";
            }
        }

        return $rawVal;
    }

    private function resolveStaticOrPicklistValue(string $rawVal, string $fieldKey, ?FieldMetadata $field): ?string
    {
        if ($field !== null && isset($field->filterOptions[$rawVal])) {
            return $field->filterOptions[$rawVal];
        }
        if (
            in_array($fieldKey, ['special_access', 'record_status'], true)
            && isset(self::LIFECYCLE_STATUS_LABELS[$rawVal])
        ) {
            return self::LIFECYCLE_STATUS_LABELS[$rawVal];
        }
        $isBool = ($field !== null && in_array($field->uitypeName, self::BOOLEAN_UITYPES, true))
            || str_starts_with($fieldKey, 'is_')
            || str_starts_with($fieldKey, 'has_');
        $boolLabel = $rawVal === '1' ? 'Yes' : 'No';

        return ($isBool && ($rawVal === '0' || $rawVal === '1')) ? $boolLabel : null;
    }

    private function resolveRelationalTargetModule(string $fieldKey, ?FieldMetadata $field): ?string
    {
        if ($field !== null && $field->hasRelation() && !empty($field->relationModule)) {
            return $field->relationModule;
        }

        return in_array($fieldKey, self::USER_FIELD_KEYS, true) ? 'users' : null;
    }

    /** @param array<string, mixed> $row */
    private function extractTrimmedString(array $row, string $key): ?string
    {
        $raw = $row[$key] ?? null;

        return (is_string($raw) && trim($raw) !== '') ? trim($raw) : null;
    }

    private function findModuleField(string $moduleName, string $fieldKey): ?FieldMetadata
    {
        if ($this->metadata === null) {
            return null;
        }
        if (!isset($this->moduleFieldsCache[$moduleName])) {
            $this->moduleFieldsCache[$moduleName] = $this->loadModuleFieldMap($moduleName);
        }

        return $this->moduleFieldsCache[$moduleName][$fieldKey] ?? null;
    }

    /** @return array<string, FieldMetadata> */
    private function loadModuleFieldMap(string $moduleName): array
    {
        $map = [];
        try {
            $mod = $this->metadata?->findModule($moduleName);
            if ($mod !== null) {
                foreach ($this->metadata->findFields($mod->id) as $field) {
                    $map[$field->fieldKey] = $field;
                }
            }
        } catch (Exception $e) {
            error_log('AuditLogRecordEnricher failed to load module fields: ' . $e->getMessage());
        }

        return $map;
    }
}
