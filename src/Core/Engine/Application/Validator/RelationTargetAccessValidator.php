<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Validates relation target existence (`special_access = 1`), Helpdesk `company_id` tenant isolation,
 * and `PermissionGuard::canRecord(..., 'read')` authorization on create and changed relation values.
 */
final readonly class RelationTargetAccessValidator
{
    private const string ERR_INACCESSIBLE = 'Selected related record does not exist or you do not have access to it.';
    private const array EXCLUDED_UITYPES = ['user_reference', 'module_reference', 'relation_1m_picklist'];
    private const array EXCLUDED_FIELDS = ['owner', 'created_by', 'co_owners', 'structures'];

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /**
     * @param array<string, mixed> $contextData
     */
    public function validateField(
        FieldMetadata $field,
        mixed $value,
        string $table,
        ?int $recordId,
        array $contextData,
        ?PermissionContext $permContext,
    ): ?string {
        if (
            $this->shouldSkipValidation($field->fieldKey, $value, $recordId, $contextData, $permContext)
            || $permContext === null
        ) {
            return null;
        }
        $target = $this->resolveRelationTarget($field, $value, $table);
        if ($target === null || !SqlTableSchemaHelper::tableExists($this->pdo, $target['table'])) {
            return ($target !== null && ($target['ids'] === [] || !$target['allowed_module']))
                ? self::ERR_INACCESSIBLE
                : null;
        }

        return ($target['ids'] === [] || !$target['allowed_module'])
            ? self::ERR_INACCESSIBLE
            : $this->verifyTargetRows($target, $permContext);
    }

    /** @param array<string, mixed> $contextData */
    private function shouldSkipValidation(
        string $fieldKey,
        mixed $value,
        ?int $recordId,
        array $contextData,
        ?PermissionContext $permContext,
    ): bool {
        if (
            $permContext === null
            || $this->guard === null
            || $value === null
            || $value === ''
            || $value === []
            || !SqlModuleCatalogReader::isRealDriver($this->pdo)
        ) {
            return true;
        }

        return $this->isUnchangedExistingRelation($fieldKey, $value, $recordId, $contextData);
    }

    /** @param array<string, mixed> $contextData */
    private function isUnchangedExistingRelation(
        string $fieldKey,
        mixed $value,
        ?int $recordId,
        array $contextData,
    ): bool {
        if ($recordId === null || !array_key_exists($fieldKey, $contextData)) {
            return false;
        }

        return self::normalizeComparable($value) === self::normalizeComparable($contextData[$fieldKey]);
    }

    /**
     * @return array{table: string, pk: string, module: string, ids: list<int>, allowed_module: bool}|null
     */
    private function resolveRelationTarget(FieldMetadata $field, mixed $value, string $table): ?array
    {
        if ($field->uitypeName === 'relation_polymorphic') {
            return $this->resolvePolymorphicTarget($field, $value, $table);
        }
        $relTable = $field->relationTable !== null ? trim($field->relationTable) : '';
        $pk = ($field->relationKey !== null && trim($field->relationKey) !== '') ? trim($field->relationKey) : 'id';
        if (!$this->isStandardEntityRelation($field, $relTable, $pk)) {
            return null;
        }
        $module = trim((string) ($field->relationModule ?? ''));
        if ($module === '' && preg_match('/^[a-z0-9]+_mod_([a-z0-9_]+)_records$/i', $relTable, $m) === 1) {
            $module = strtolower($m[1]);
        }

        return [
            'table' => $relTable,
            'pk' => $pk,
            'module' => $module,
            'ids' => self::extractPositiveIds($value),
            'allowed_module' => true,
        ];
    }

    private function isStandardEntityRelation(FieldMetadata $field, string $relTable, string $pk): bool
    {
        return $field->hasRelation()
            && $relTable !== ''
            && !in_array($field->fieldKey, self::EXCLUDED_FIELDS, true)
            && !in_array($field->uitypeName, self::EXCLUDED_UITYPES, true)
            && SqlIdentifierValidator::isValid($relTable)
            && ($pk === 'id' || SqlIdentifierValidator::isValid($pk))
            && !str_contains($relTable, '_core_')
            && !str_ends_with($relTable, 'mod_users_records')
            && !str_ends_with($relTable, 'mod_structure_records');
    }

    /**
     * @return array{table: string, pk: string, module: string, ids: list<int>, allowed_module: bool}|null
     */
    private function resolvePolymorphicTarget(FieldMetadata $field, mixed $value, string $table): ?array
    {
        $parsed = PolymorphicRelationTransformer::parse($value);
        if ($parsed === null || $parsed['module'] === '' || $parsed['id'] <= 0) {
            return null;
        }
        $modName = strtolower($parsed['module']);
        $allowedList = $field->validationRules['allowed_modules'] ?? null;
        $normalizedAllowed = is_array($allowedList)
            ? array_map(static fn(mixed $m): string => strtolower(trim((string) $m)), $allowedList)
            : [];
        $allowedOk = $normalizedAllowed === [] || in_array($modName, $normalizedAllowed, true);

        $prefix = TierRegistry::extractTablePrefix(strtolower($table))
            ?? (new TierPrefixResolver())->resolvePrefix();
        [$targetTable, $pk] = $this->lookupModuleTableAndPk($prefix, $modName);

        return [
            'table' => $targetTable,
            'pk' => $pk,
            'module' => $modName,
            'ids' => [$parsed['id']],
            'allowed_module' => $allowedOk && SqlIdentifierValidator::isValid($targetTable),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function lookupModuleTableAndPk(string $prefix, string $moduleName): array
    {
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::tableExists($this->pdo, $modTable)) {
            $quoted = SqlIdentifierValidator::quote($modTable);
            $stmt = $this->pdo->prepare(
                "SELECT `table_name`, `primary_key` FROM {$quoted} WHERE `name` = :n LIMIT 1"
            );
            $stmt->execute([':n' => $moduleName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && !empty($row['table_name'])) {
                $pk = !empty($row['primary_key']) ? trim((string) $row['primary_key']) : 'id';
                return [trim((string) $row['table_name']), $pk];
            }
        }

        return [$prefix . 'mod_' . $moduleName . '_records', 'id'];
    }

    /**
     * @param array{table: string, pk: string, module: string, ids: list<int>, allowed_module: bool} $target
     */
    private function verifyTargetRows(array $target, PermissionContext $permContext): ?string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $target['table']);
        $rows = (new RecordSecurityRowReader())->fetchBatch(
            $this->pdo,
            $target['table'],
            $target['ids'],
            [],
            $target['pk']
        );
        $hasOwnerCols = isset($cols['owner']) || isset($cols['owner_id']) || isset($cols['user_id']);

        foreach ($target['ids'] as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null || !$this->isRowAccessible($row, $cols, $target, $hasOwnerCols, $permContext)) {
                return self::ERR_INACCESSIBLE;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>                                                                   $row
     * @param array<string, mixed>                                                                   $cols
     * @param array{table: string, pk: string, module: string, ids: list<int>, allowed_module: bool} $target
     */
    private function isRowAccessible(
        array $row,
        array $cols,
        array $target,
        bool $hasOwnerCols,
        PermissionContext $ctx,
    ): bool {
        $isActive = !isset($cols['special_access']) || (int) ($row['special_access'] ?? 1) === 1;
        if (!$isActive || !$this->passesHelpdeskIsolation($row, $cols, $target, $ctx)) {
            return false;
        }
        $mod = $target['module'];
        if ($mod === '' || !$hasOwnerCols) {
            return $mod === '' || ($this->guard?->canView($ctx, 'module', $mod) ?? false);
        }

        return $this->guard?->canRecord($ctx, $row + ['module_name' => $mod], 'read') ?? false;
    }

    /**
     * @param array<string, mixed>                                                                   $row
     * @param array<string, mixed>                                                                   $cols
     * @param array{table: string, pk: string, module: string, ids: list<int>, allowed_module: bool} $target
     */
    private function passesHelpdeskIsolation(array $row, array $cols, array $target, PermissionContext $ctx): bool
    {
        $hdScope = $target['module'] !== '' ? $target['module'] : 'helpdesk';
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($ctx)
            || ($this->guard?->canView($ctx, 'all_companies', $hdScope) ?? false)
        ) {
            return true;
        }
        $coId = (int) ($ctx->actorCompanyId ?? 0);
        if ($coId <= 0) {
            return false;
        }
        $matchesCompanyCol = !isset($cols['company_id']) || (int) ($row['company_id'] ?? 0) === $coId;
        $matchesCompaniesPk = !str_ends_with($target['table'], 'mod_companies_records')
            || (int) ($row[$target['pk']] ?? 0) === $coId;

        return $matchesCompanyCol && $matchesCompaniesPk;
    }

    /** @return list<int> */
    private static function extractPositiveIds(mixed $value): array
    {
        $items = is_array($value) ? array_values($value) : [$value];
        $ids = [];
        foreach ($items as $item) {
            if (!is_int($item) && !(is_string($item) && preg_match('/^[1-9]\d*$/D', trim($item)) === 1)) {
                return [];
            }
            $intId = (int) $item;
            if ($intId <= 0) {
                return [];
            }
            $ids[$intId] = $intId;
        }

        return array_values($ids);
    }

    private static function normalizeComparable(mixed $val): string
    {
        if (is_array($val)) {
            $norm = array_map(static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $val);
            sort($norm);
            return implode(',', $norm);
        }

        return is_scalar($val) ? trim((string) $val) : '';
    }
}
