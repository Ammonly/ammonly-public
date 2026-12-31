<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStructureRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStructureRepository;
use App\Core\RecordView\Application\Service\RecordViewBlockCustomizationService;
use PDO;

/**
 * Loads and evaluates declarative `{prefix}core_field_dependencies` and
 * `{prefix}core_picklist_dependencies` rules on server-side validation and UI context.
 */
final class FieldDependencyEvaluator
{
    /**
     * @return array{
     *     field_dependencies: list<array<string, mixed>>,
     *     picklist_dependencies: list<array<string, mixed>>
     * }
     */
    public static function loadForModule(
        PDO|EngineRecordCompanionStructureRepositoryInterface|null $pdo,
        string $tablePrefix,
        int $moduleId,
        string $moduleName,
    ): array {
        $repo = self::resolveRepository($pdo);
        if ($repo === null || $tablePrefix === '' || !SqlIdentifierValidator::isValid($tablePrefix)) {
            return ['field_dependencies' => [], 'picklist_dependencies' => []];
        }
        $fTbl = $tablePrefix . 'core_field_dependencies';
        $pTbl = $tablePrefix . 'core_picklist_dependencies';

        return [
            'field_dependencies'    => $repo->fetchModuleDependencyRules($fTbl, $moduleId, $moduleName),
            'picklist_dependencies' => $repo->fetchModuleDependencyRules($pTbl, $moduleId, $moduleName),
        ];
    }

    /**
     * @return array{
     *     field_dependencies: list<array<string, mixed>>,
     *     picklist_dependencies: list<array<string, mixed>>,
     *     has_pdf_templates: bool,
     *     create_view_prefs: array<string, mixed>,
     *     edit_view_prefs: array<string, mixed>,
     *     record_field_prefs: array<string, mixed>,
     *     studio_show_fields_column: bool
     * }
     */
    public static function buildModuleTemplateExtras(
        ?object $connection,
        string $tablePrefix,
        int $moduleId,
        string $moduleName,
        ?PermissionContext $context = null,
        ?string $level = null,
        string $detailViewSlug = 'default',
    ): array {
        $pdo = $connection instanceof PDO ? $connection : null;
        $repo = $connection instanceof EngineRecordCompanionStructureRepositoryInterface
            ? $connection
            : self::resolveRepository($pdo);
        $deps = self::loadForModule($repo, $tablePrefix, $moduleId, $moduleName);
        $custService = new RecordViewBlockCustomizationService($pdo, null, $tablePrefix);
        $createPrefs = $custService->resolveCreateFormPreferences($moduleName, $context, $level);
        $editPrefs = $custService->resolveSurfaceFieldPreferences($moduleName, 'edit_form', $context, $level);
        $detailPrefs = $custService->resolveSurfaceFieldPreferences($moduleName, $detailViewSlug, $context, $level);

        return [
            'field_dependencies'        => $deps['field_dependencies'],
            'picklist_dependencies'     => $deps['picklist_dependencies'],
            'has_pdf_templates'         => $repo !== null
                && $repo->hasActiveModulePdfTemplates($tablePrefix, $moduleName),
            'create_view_prefs'         => $createPrefs,
            'edit_view_prefs'           => $editPrefs,
            'record_field_prefs'        => $detailPrefs,
            'studio_show_fields_column' => (bool) ($detailPrefs['show_fields_column'] ?? false),
        ];
    }

    /**
     * @param array{id?: int, name?: string, is_update?: bool} $moduleScope
     * @param array<int, FieldMetadata>                        $fields
     * @param array<string, mixed>                             $payload
     * @param array<string, mixed>                             $submittedData
     * @return array<string, string>
     */
    public static function validatePayload(
        PDO|EngineRecordCompanionStructureRepositoryInterface $pdo,
        string $tablePrefix,
        array $moduleScope,
        array $fields,
        array $payload,
        array $submittedData,
    ): array {
        $moduleId = (int) ($moduleScope['id'] ?? 0);
        $moduleName = (string) ($moduleScope['name'] ?? '');
        $isUpdate = (bool) ($moduleScope['is_update'] ?? false);
        $loaded = self::loadForModule($pdo, $tablePrefix, $moduleId, $moduleName);
        if ($loaded['field_dependencies'] === [] && $loaded['picklist_dependencies'] === []) {
            return [];
        }

        $fieldByKey = [];
        foreach ($fields as $f) {
            $fieldByKey[$f->fieldKey] = $f;
        }

        $errors = self::collectMandatoryErrors(
            $loaded['field_dependencies'], $payload, $submittedData, $fieldByKey, $isUpdate
        );
        foreach ($loaded['picklist_dependencies'] as $pRule) {
            $err = self::evaluatePicklistRule($pRule, $payload, $submittedData, $fieldByKey, $isUpdate);
            if ($err !== null) {
                $errors[$err[0]] = $err[1];
            }
        }

        return $errors;
    }

    /**
     * @param list<array<string, mixed>>  $rules
     * @param array<string, mixed>        $payload
     * @param array<string, mixed>        $submittedData
     * @param array<string, FieldMetadata> $fieldByKey
     * @return array<string, string>
     */
    private static function collectMandatoryErrors(
        array $rules, array $payload, array $submittedData, array $fieldByKey, bool $isUpdate,
    ): array {
        $errors = [];
        foreach ($rules as $rule) {
            if (!self::matchesCondition($rule, $payload)) {
                continue;
            }
            foreach (self::extractTargetMandatoryFields($rule) as $targetKey) {
                $skipUpdate = $isUpdate
                    && !array_key_exists($targetKey, $submittedData)
                    && !array_key_exists($targetKey, $payload);
                if (!$skipUpdate && self::isBlankValue($payload[$targetKey] ?? null)) {
                    $label = isset($fieldByKey[$targetKey]) ? $fieldByKey[$targetKey]->label : $targetKey;
                    $errors[$targetKey] = sprintf('Field "%s" is required.', $label);
                }
            }
        }

        return $errors;
    }

    private static function isBlankValue(mixed $val): bool { return $val === null || $val === '' || $val === []; }

    /** @param array<string, mixed> $rule @param array<string, mixed> $payload */
    public static function matchesCondition(array $rule, array $payload): bool
    {
        $rawConditions = $rule['conditions_json'] ?? $rule['conditions'] ?? null;
        if ($rawConditions !== null) {
            $decoded = is_string($rawConditions) ? json_decode($rawConditions, true) : $rawConditions;
            if (is_array($decoded) && $decoded !== []) {
                return self::matchesConditionGroup($decoded, $payload);
            }
        }

        $sourceField = trim((string) ($rule['source_field'] ?? $rule['controlling_field'] ?? ''));
        if ($sourceField === '') {
            return false;
        }
        $operator = strtolower(trim((string) ($rule['operator'] ?? 'eq')));
        $expected = $rule['source_value'] ?? $rule['expected_value'] ?? $rule['value'] ?? null;

        return self::compareValues($payload[$sourceField] ?? null, $operator, $expected);
    }

    /** @param array<int|string, mixed> $conditions @param array<string, mixed> $payload */
    private static function matchesConditionGroup(array $conditions, array $payload): bool
    {
        $rules = isset($conditions['rules']) && is_array($conditions['rules']) ? $conditions['rules'] : $conditions;
        $logic = strtoupper(trim((string) ($conditions['logic'] ?? 'AND')));
        $results = [];
        foreach ($rules as $item) {
            if (is_array($item)) {
                $field = trim((string) ($item['field'] ?? $item['source_field'] ?? ''));
                if ($field !== '') {
                    $op = strtolower(trim((string) ($item['operator'] ?? 'eq')));
                    $results[] = self::compareValues($payload[$field] ?? null, $op, $item['value'] ?? null);
                }
            }
        }
        if ($results === []) {
            return false;
        }

        return $logic === 'OR' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    private static function compareValues(mixed $actual, string $operator, mixed $expected): bool
    {
        $actualStr = is_scalar($actual) || $actual === null ? trim((string) $actual) : '';
        $expectedList = self::parseExpectedList($expected);
        $expectedStr = is_scalar($expected) || $expected === null ? trim((string) $expected) : '';

        return match ($operator) {
            'empty', 'is_empty'         => $actualStr === '',
            'not_empty', 'is_not_empty' => $actualStr !== '',
            'neq', 'not_equals', '!='   => $actualStr !== $expectedStr,
            'in', 'any_of'              => in_array($actualStr, $expectedList, true),
            'not_in', 'none_of'         => !in_array($actualStr, $expectedList, true),
            'contains'                  => $expectedStr !== '' && str_contains($actualStr, $expectedStr),
            default                     => count($expectedList) > 1
                ? in_array($actualStr, $expectedList, true)
                : $actualStr === $expectedStr,
        };
    }

    /** @return list<string> */
    private static function parseExpectedList(mixed $expected): array
    {
        if (is_array($expected)) {
            return array_values(array_map(static fn(mixed $v): string => trim((string) $v), $expected));
        }
        if (is_string($expected) && str_starts_with(trim($expected), '[')) {
            $decoded = json_decode($expected, true);
            if (is_array($decoded)) {
                return array_values(array_map(static fn(mixed $v): string => trim((string) $v), $decoded));
            }
        }

        return is_scalar($expected) ? [trim((string) $expected)] : [];
    }

    /** @param array<string, mixed> $rule @return list<string> */
    private static function extractTargetMandatoryFields(array $rule): array
    {
        $targets = [];
        $action = strtolower(trim((string) ($rule['action'] ?? $rule['effect'] ?? '')));
        $targetField = trim((string) ($rule['target_field'] ?? ''));
        $isMandatoryRule = in_array($action, ['mandatory', 'require'], true) || !empty($rule['is_mandatory']);
        if ($targetField !== '' && $isMandatoryRule) {
            $targets[] = $targetField;
        }
        $rawActions = $rule['actions_json'] ?? $rule['actions'] ?? $rule['mandatory_fields'] ?? null;
        $decoded = is_string($rawActions) ? json_decode($rawActions, true) : $rawActions;
        if (is_array($decoded)) {
            self::appendDecodedMandatoryTargets($decoded, $action === 'mandatory', $targets);
        }

        return array_values(array_unique(array_filter($targets)));
    }

    /** @param array<int|string, mixed> $decoded @param list<string> &$targets */
    private static function appendDecodedMandatoryTargets(array $decoded, bool $isMandatory, array &$targets): void
    {
        foreach ($decoded as $k => $entry) {
            if (is_string($entry) && $isMandatory) {
                $targets[] = trim($entry);
            } elseif (is_array($entry) && !empty($entry['mandatory']) && !empty($entry['field'])) {
                $targets[] = trim((string) $entry['field']);
            } elseif ($k === 'mandatory' && is_array($entry)) {
                $targets = [...$targets, ...array_map(static fn(mixed $v): string => trim((string) $v), $entry)];
            }
        }
    }

    /**
     * @param array<string, mixed>        $pRule
     * @param array<string, mixed>        $payload
     * @param array<string, mixed>        $submittedData
     * @param array<string, FieldMetadata> $fieldByKey
     * @return array{0: string, 1: string}|null
     */
    private static function evaluatePicklistRule(
        array $pRule, array $payload, array $submittedData, array $fieldByKey, bool $isUpdate,
    ): ?array {
        $srcKey = trim((string) ($pRule['source_field'] ?? ''));
        $tgtKey = trim((string) ($pRule['target_field'] ?? ''));
        $srcVal = $srcKey !== '' ? trim((string) ($payload[$srcKey] ?? '')) : '';
        $tgtVal = $tgtKey !== '' ? trim((string) ($payload[$tgtKey] ?? '')) : '';
        if ($srcVal === '' || $tgtVal === '' || ($isUpdate && !array_key_exists($tgtKey, $submittedData))) {
            return null;
        }
        $allowed = self::resolveAllowedPicklistTargets($pRule, $srcVal);
        if ($allowed === null || $allowed === [] || in_array($tgtVal, $allowed, true)) {
            return null;
        }
        $label = isset($fieldByKey[$tgtKey]) ? $fieldByKey[$tgtKey]->label : $tgtKey;

        return [$tgtKey, sprintf('Selected value for "%s" is not allowed for "%s".', $label, $srcVal)];
    }

    /** @param array<string, mixed> $pRule @return list<string>|null */
    private static function resolveAllowedPicklistTargets(array $pRule, string $srcVal): ?array
    {
        $rawMap = $pRule['mapping_json'] ?? $pRule['allowed_values_json'] ?? $pRule['target_values'] ?? null;
        $decoded = is_string($rawMap) ? json_decode($rawMap, true) : $rawMap;
        $ruleSrcVal = isset($pRule['source_value']) ? trim((string) $pRule['source_value']) : '';
        if ($ruleSrcVal !== '') {
            return ($ruleSrcVal === $srcVal && is_array($decoded)) ? array_map('strval', $decoded) : null;
        }

        return (is_array($decoded) && isset($decoded[$srcVal]) && is_array($decoded[$srcVal]))
            ? array_map('strval', $decoded[$srcVal])
            : null;
    }

    private static function resolveRepository(
        PDO|EngineRecordCompanionStructureRepositoryInterface|null $pdo,
    ): ?EngineRecordCompanionStructureRepositoryInterface {
        if ($pdo instanceof EngineRecordCompanionStructureRepositoryInterface) {
            return $pdo;
        }

        return $pdo instanceof PDO ? new SqlEngineRecordCompanionStructureRepository($pdo) : null;
    }
}
