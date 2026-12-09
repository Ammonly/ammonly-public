<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\TagsTransformer;
use App\Core\Engine\Domain\Contract\HierarchyCycleValidatorInterface;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Validation\SqlHierarchyCycleValidator;
use App\Core\Process\Application\Service\StageTransitionOrchestrator;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Checklist\Application\Service\ChecklistDependencyGuard;
use App\Modules\Automation\Checklist\Application\Service\ChecklistStageGuardService;
use App\Modules\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use PDO;

/**
 * Universal Validation Engine.
 *
 * Validates a data payload against all FieldMetadata rules for a module.
 * Supports: mandatory, unique (via DB check), regex, range (min/max),
 * allowed_values list, email/IP format, and self-referencing hierarchy cycle validation.
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class UniversalValidationEngine
{
    private HierarchyCycleValidatorInterface $cycleValidator;
    private StructuralIntegrityValidator $structuralValidator;
    private UiTypeValidator $uiTypeValidator;
    private FieldRulesValidator $fieldRulesValidator;
    private RelationTargetAccessValidator $relationTargetValidator;

    /**
     * UniversalValidationEngine constructor.
     *
     * @param PDO                                   $pdo                 Database connection for constraint checks.
     * @param HierarchyCycleValidatorInterface|null $cycleValidator      Optional cycle validator instance.
     * @param StructuralIntegrityValidator|null     $structuralValidator Optional structural validator instance.
     * @param UiTypeValidator|null                  $uiTypeValidator     Optional UiType validator instance.
     * @param FieldRulesValidator|null              $fieldRulesValidator Optional rules validator instance.
     * @param PermissionGuard|null                  $guard               Optional guard forwarded to UiTypeValidator.
     */
    public function __construct(
        private PDO $pdo,
        ?HierarchyCycleValidatorInterface $cycleValidator = null,
        ?StructuralIntegrityValidator $structuralValidator = null,
        ?UiTypeValidator $uiTypeValidator = null,
        ?FieldRulesValidator $fieldRulesValidator = null,
        ?PermissionGuard $guard = null,
    ) {
        $this->cycleValidator = $cycleValidator ?? new SqlHierarchyCycleValidator($pdo);
        $this->structuralValidator = $structuralValidator ?? new StructuralIntegrityValidator(
            $this->pdo,
            $this->cycleValidator
        );
        $this->uiTypeValidator = $uiTypeValidator ?? new UiTypeValidator(null, $guard);
        $this->fieldRulesValidator = $fieldRulesValidator ?? new FieldRulesValidator();
        $this->relationTargetValidator = new RelationTargetAccessValidator($this->pdo, $guard);
    }

    /**
     * Validates a data payload against all field metadata rules.
     *
     * Validates every writable field in the FieldMetadata list.
     * Collects all errors and throws ValidationException if any are found.
     *
     * @param array<int, FieldMetadata> $fields      All field metadata for the module.
     * @param array<string, mixed>      $data        Input data payload (field_key => value).
     * @param string                    $table       Target database table name.
     * @param int|null                  $recordId    Existing record ID for updates (null for create).
     * @param array<string, mixed>      $contextData Existing record context data for cross-field checks.
     * @param PermissionContext|null    $permContext Security permission context for role and self-demotion checks.
     * @throws ValidationException When one or more field values fail validation.
     */
    public function validate(
        array  $fields,
        array  $data,
        string $table,
        ?int   $recordId,
        array  $contextData = [],
        ?PermissionContext $permContext = null
    ): void {
        $errors = [];
        $payload = $contextData !== [] ? array_merge($contextData, $data) : $data;

        foreach ($fields as $field) {
            if ($field->isSystem || $field->isReadonly) {
                continue;
            }

            if ($recordId !== null && !array_key_exists($field->fieldKey, $data)) {
                continue;
            }

            $value = $data[$field->fieldKey] ?? null;
            $error = $this->validateField($field, $value, $payload, $table, $recordId, $permContext)
                ?? $this->relationTargetValidator->validateField(
                    $field,
                    $value,
                    $table,
                    $recordId,
                    $contextData,
                    $permContext
                );

            if ($error !== null) {
                $errors[$field->fieldKey] = $error;
            }
        }

        if ($errors === []) {
            $errors = $this->validateDeclarativeDependencies($fields, $data, $payload, $table, $recordId);
        }

        if ($errors === []) {
            $errors = $this->validateChecklistConstraints($fields, $data, $payload, $table, $recordId, $contextData);
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /**
     * Validates a single field value against all applicable rules.
     *
     * @param FieldMetadata          $field       Field definition and rules.
     * @param mixed                  $value       The input value to validate.
     * @param array<string, mixed>   $payload     Full input payload for cross-field checks.
     * @param string                 $table       Target table for unique checks.
     * @param int|null               $recordId    Existing record ID for update unique checks.
     * @param PermissionContext|null $permContext Security permission context.
     * @return string|null Error message or null if valid.
     */
    private function validateField(
        FieldMetadata      $field,
        mixed              $value,
        array              $payload,
        string             $table,
        ?int               $recordId,
        ?PermissionContext $permContext = null
    ): ?string {
        if ($value === null || $value === '') {
            return $this->validateEmptyFieldValue($field, $value, $recordId, $permContext);
        }

        $preError = $this->structuralValidator->validateStructuralIntegrity(
            $field,
            $value,
            $payload,
            $table,
            $recordId
        ) ?? ($field->uitypeName === 'tags' ? $this->validateTagsValue($field, $value, $table) : null);
        if ($preError !== null) {
            return $preError;
        }

        return $this->uiTypeValidator->validateUiType(
            $field,
            $value,
            $recordId,
            $permContext
        ) ?? $this->fieldRulesValidator->validateRules($field, $value, $payload);
    }

    /**
     * Validates empty or null field values.
     */
    private function validateEmptyFieldValue(
        FieldMetadata      $field,
        mixed              $value,
        ?int               $recordId,
        ?PermissionContext $permContext
    ): ?string {
        if ($field->uitypeName === 'superuser_toggle' || $field->fieldKey === 'is_superuser') {
            $superuserError = $this->uiTypeValidator->validateUiType(
                $field,
                $value,
                $recordId,
                $permContext
            );
            if ($superuserError !== null) {
                return $superuserError;
            }
        }

        if ($recordId !== null && $this->isPasswordField($field)) {
            return null;
        }

        return $field->isMandatory ? sprintf('Field "%s" is required.', $field->label) : null;
    }

    private function isPasswordField(FieldMetadata $field): bool
    {
        return in_array($field->uitypeName, ['password', 'password_input'], true)
            || in_array($field->fieldKey, ['password', 'password_hash'], true)
            || str_ends_with($field->fieldKey, '_hash');
    }

    private function validateTagsValue(
        FieldMetadata $field,
        mixed $value,
        string $table
    ): ?string {
        if (!is_array($value) && !is_scalar($value)) {
            return sprintf('Field "%s" must be a valid tag list.', $field->label);
        }

        $tags = TagsTransformer::parseList($value);
        if ($tags === [] || $field->moduleId <= 0) {
            return null;
        }

        return $this->findBlockedTagError($field->moduleId, $tags, $table);
    }

    /** @param list<string> $tags */
    private function findBlockedTagError(int $moduleId, array $tags, string $table): ?string
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table)))
            ?? (new TierPrefixResolver())->resolvePrefix();
        $valTable = SqlIdentifierValidator::quote($prefix . 'core_tag_value_records');
        $sql = "SELECT `label` FROM {$valTable} WHERE `module_id` = :mid AND `special_access` != 1 "
            . 'AND (LOWER(`label`) = LOWER(:lbl) OR LOWER(`value`) = LOWER(:val)) LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($tags as $tagLabel) {
                $stmt->execute([':mid' => $moduleId, ':lbl' => $tagLabel, ':val' => $tagLabel]);
                $blockedLabel = $stmt->fetchColumn();
                if (is_string($blockedLabel) && $blockedLabel !== '') {
                    return sprintf('Tag "%s" is blocked and cannot be used.', $blockedLabel);
                }
            }
        } catch (\PDOException $e) {
            error_log('[UniversalValidationEngine] validateTagsValue DB check skipped: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param array<string, mixed>      $payload
     * @return array<string, string>
     */
    private function validateDeclarativeDependencies(
        array $fields,
        array $data,
        array $payload,
        string $table,
        ?int $recordId,
    ): array {
        if (
            $fields === []
            || preg_match('/^([a-z][a-z0-9]{0,6}_)mod_([a-z0-9_]+)_records$/', $table, $m) !== 1
            || !TierRegistry::isValidPrefix($m[1])
        ) {
            return [];
        }
        $firstField = reset($fields);
        $moduleId = $firstField instanceof FieldMetadata ? $firstField->moduleId : 0;

        return \App\Core\Engine\Application\Service\Support\FieldDependencyEvaluator::validatePayload(
            $this->pdo,
            $m[1],
            ['id' => $moduleId, 'name' => $m[2], 'is_update' => $recordId !== null],
            $fields,
            $payload,
            $data,
        );
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>      $contextData
     * @return array<string, string>
     */
    private function validateChecklistConstraints(
        array $fields,
        array $data,
        array $payload,
        string $table,
        ?int $recordId,
        array $contextData
    ): array {
        if (
            preg_match('/^([a-z][a-z0-9]{0,6}_)mod_([a-z0-9_]+)_records$/', $table, $m) !== 1
            || !TierRegistry::isValidPrefix($m[1])
        ) {
            return [];
        }
        if ($m[2] === 'checklist') {
            return $this->runChecklistDependencyValidation($payload, $recordId, $m[1]);
        }

        $shouldCheckStage = $recordId !== null
            && $contextData !== []
            && $this->hasChangedPicklistField($fields, $data, $contextData);

        $chkErrors = $shouldCheckStage
            ? (new ChecklistStageGuardService(new SqlChecklistRepository($this->pdo, $m[1])))
                ->validateStageAdvancement($m[2], $recordId, $data, $contextData, $m[1])
            : [];
        return $chkErrors !== []
            ? $chkErrors
            : (new StageTransitionOrchestrator(new SqlProcessMetadataRepository($this->pdo, $m[1])))
                ->validateTransition($m[2], $data, $contextData, $m[1]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function runChecklistDependencyValidation(array $payload, ?int $recordId, string $prefix): array
    {
        try {
            $repo = new SqlChecklistRepository($this->pdo, $prefix);

            return (new ChecklistDependencyGuard($repo))->validateChecklistPayload($payload, $recordId, $prefix);
        } catch (\PDOException $e) {
            $msg = strtolower($e->getMessage());
            $isMissing = $e->getCode() === '42S02'
                || str_contains($msg, 'no such table')
                || str_contains($msg, "doesn't exist");
            if (!$isMissing) {
                throw $e;
            }
            return [];
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param array<string, mixed>      $contextData
     */
    private function hasChangedPicklistField(array $fields, array $data, array $contextData): bool
    {
        foreach ($fields as $field) {
            $key = $field->fieldKey;
            $isPicklist = $field->uitypeName === 'single_select' || $field->picklistId !== null;
            if (!$isPicklist || $key === 'special_access' || !array_key_exists($key, $data)) {
                continue;
            }
            $newVal = $this->normalizeComparableValue($data[$key]);
            $oldVal = $this->normalizeComparableValue($contextData[$key] ?? null);
            if ($newVal !== $oldVal) {
                return true;
            }
        }

        return false;
    }

    private function normalizeComparableValue(mixed $value): string
    {
        if (is_scalar($value) || $value === null) {
            return trim((string) $value);
        }

        $encoded = json_encode($value);

        return $encoded !== false ? $encoded : '';
    }
}
