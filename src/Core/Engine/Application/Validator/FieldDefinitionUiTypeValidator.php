<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Application\Registry\FieldMechanismRegistry;
use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Repository\EngineIdentityAndValidationRepositoryInterface;
use App\Core\Engine\Domain\Service\FieldDefinitionUiTypeValidatorInterface;
use App\Core\Engine\Domain\Service\InlinePicklistCreationServiceInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineIdentityAndValidationRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Validates and normalizes field definitions based on their specific UiType requirements.
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class FieldDefinitionUiTypeValidator implements FieldDefinitionUiTypeValidatorInterface
{
    private string $tablePrefix;
    private FieldMechanismRegistry $mechanismRegistry;
    private SmartPatternEngine $patternEngine;
    private SqlRecordDuplicateRepository $metadataLookupRepo;
    private EngineIdentityAndValidationRepositoryInterface $validationRepo;

    /**
     * FieldDefinitionUiTypeValidator constructor.
     *
     * @param PDO $pdo Database connection.
     * @param InlinePicklistCreationServiceInterface $inlinePicklistService Inline picklist generator.
     * @param string|null $tablePrefix Optional database table prefix.
     * @param FieldMechanismRegistry|null $mechanismRegistry Optional 3-axis field mechanism registry.
     */
    public function __construct(
        private PDO $pdo,
        private InlinePicklistCreationServiceInterface $inlinePicklistService,
        ?string $tablePrefix = null,
        ?FieldMechanismRegistry $mechanismRegistry = null,
        ?EngineIdentityAndValidationRepositoryInterface $validationRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->mechanismRegistry = $mechanismRegistry ?? FieldMechanismRegistryFactory::createDefault();
        $this->patternEngine = new SmartPatternEngine($this->mechanismRegistry);
        $this->metadataLookupRepo = new SqlRecordDuplicateRepository($this->pdo, $this->tablePrefix);
        $this->validationRepo = $validationRepo ?? new SqlEngineIdentityAndValidationRepository($this->pdo);
    }

    /**
     * Validates field payload against its UiType requirements and enriches relational/picklist data.
     *
     * @param array<string, mixed> $data Field data being prepared for persistence (modified in-place).
     * @param-out array<string, mixed> $data
     * @param array<string, mixed> $input Raw input data from request.
     * @param PermissionContext|null $context Actor security context.
     * @return string|null Error message or null if valid.
     */
    public function validateAndEnrich(array &$data, array $input, ?PermissionContext $context = null): ?string
    {
        $uitypeId = (int) ($data['uitype_id'] ?? $input['uitype_id'] ?? 0);
        if ($uitypeId <= 0) {
            return 'Valid UiType is required.';
        }

        if ($this->isSpecialUiType($uitypeId)) {
            $specialError = $this->dispatchTypeValidation($uitypeId, $data, $input, $context);
            if ($specialError !== null) {
                return $specialError;
            }
        } else {
            $this->cleanIrrelevantRelationalData($data);
        }

        return $this->validateThreeAxisMechanisms($uitypeId, $data, $input);
    }

    /**
     * Enforces 3-Axis (`input_pattern`, `ui_widget`, `duplicate_matcher`, `duplicate_mode`) compatibility
     * with the target `UIType`.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function validateThreeAxisMechanisms(int $uitypeId, array &$data, array $input): ?string
    {
        $pattern = trim((string) ($data['input_pattern'] ?? $input['input_pattern'] ?? ''));
        $widget = trim((string) ($data['ui_widget'] ?? $input['ui_widget'] ?? ''));
        $dupMatcher = trim((string) ($data['duplicate_matcher'] ?? $input['duplicate_matcher'] ?? ''));
        $dupMode = strtolower(trim((string) ($data['duplicate_mode'] ?? $input['duplicate_mode'] ?? 'none')));
        if (!in_array($dupMode, ['', 'none', 'warn', 'require_reason', 'block'], true)) {
            return sprintf('Invalid duplicate_mode "%s". Allowed: none, warn, require_reason, block.', $dupMode);
        }

        $hasAxisConfig = $pattern !== ''
            || ($widget !== '' && $widget !== 'default')
            || ($dupMode !== '' && $dupMode !== 'none');
        $uitypeName = $hasAxisConfig
            ? $this->metadataLookupRepo->resolveUiTypeName($this->tablePrefix, $uitypeId)
            : null;
        if ($uitypeName === null) {
            return null;
        }

        $error = $this->checkAxisCompatibility($uitypeName, $pattern, $widget, $dupMode, $dupMatcher);
        if ($error === null && $pattern !== '') {
            $data['input_pattern'] = $pattern;
        }

        return $error;
    }

    private function checkAxisCompatibility(
        string $uitypeName,
        string $pattern,
        string $widget,
        string $dupMode,
        string $dupMatcher,
    ): ?string {
        if ($pattern !== '') {
            $patternErr = $this->patternEngine->validateDefinition($pattern, $uitypeName);
            if ($patternErr !== null) {
                return $patternErr;
            }
        }
        if ($widget !== '' && !$this->mechanismRegistry->isUiWidgetCompatible($widget, $uitypeName)) {
            return sprintf('UI/UX widget "%s" is not compatible with UiType "%s".', $widget, $uitypeName);
        }
        $badDup = $dupMode !== '' && $dupMode !== 'none' && $dupMatcher !== ''
            && !$this->mechanismRegistry->isDuplicateMatcherCompatible($dupMatcher, $uitypeName);

        return $badDup
            ? sprintf('Duplicate matcher "%s" is not compatible with UiType "%s".', $dupMatcher, $uitypeName)
            : null;
    }

    private function isSpecialUiType(int $uitypeId): bool
    {
        return $this->isPicklistUiType($uitypeId)
            || $this->isRelationalUiType($uitypeId)
            || $uitypeId === UiTypeId::VirtualComposite->value;
    }

    /**
     * @param array<string, mixed> $data
     * @param-out array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function dispatchTypeValidation(
        int $uitypeId,
        array &$data,
        array $input,
        ?PermissionContext $context
    ): ?string {
        return match (true) {
            $this->isPicklistUiType($uitypeId) => $this->validateAndEnrichPicklistField($data, $input, $context),
            $this->isRelationalUiType($uitypeId) => $this->validateAndEnrichRelationalField($data, $input),
            $uitypeId === UiTypeId::VirtualComposite->value => $this->validateCompositeField($data, $input),
            default => null,
        };
    }

    /**
     * Checks if given UiType ID represents a dictionary picklist.
     */
    public function isPicklistUiType(int $uitypeId): bool
    {
        return in_array($uitypeId, [
            UiTypeId::SingleSelect->value,
            UiTypeId::Relation1mPicklist->value,
            UiTypeId::TreeSelect->value,
        ], true);
    }

    /**
     * Checks if given UiType ID represents a module entity relation.
     */
    public function isRelationalUiType(int $uitypeId): bool
    {
        return in_array($uitypeId, [
            UiTypeId::EntityReference->value,
            UiTypeId::Autocomplete->value,
            UiTypeId::ModuleReference->value,
            UiTypeId::UserReference->value,
            UiTypeId::Relation1m->value,
            UiTypeId::RelationPolymorphic->value,
        ], true);
    }

    /**
     * Validates and enriches picklist-type fields, creating picklist in-line if values are provided.
     *
     * @param array<string, mixed> $data
     * @param-out array<string, mixed> $data
     * @param array<string, mixed> $input
     * @param PermissionContext|null $context
     */
    private function validateAndEnrichPicklistField(
        array &$data,
        array $input,
        ?PermissionContext $context = null
    ): ?string {
        $rawNewValues = $input['new_picklist_values'] ?? $data['new_picklist_values'] ?? null;
        if (!empty($rawNewValues)) {
            return $this->handleInlinePicklistCreation($data, $input, $context, $rawNewValues);
        }

        $picklistId = (int) ($data['picklist_id'] ?? $input['picklist_id'] ?? 0);
        $validationError = $this->validateExistingPicklistId($picklistId);
        if ($validationError !== null) {
            return $validationError;
        }

        $data['picklist_id'] = $picklistId;
        $data['relation_module'] = null;
        $data['relation_table'] = null;
        $data['relation_key'] = null;

        return null;
    }

    private function validateExistingPicklistId(int $picklistId): ?string
    {
        if ($picklistId <= 0) {
            return 'Choosing an existing picklist or providing new picklist values is required for picklist field.';
        }

        return !$this->picklistExists($picklistId)
            ? sprintf('Selected picklist ID "%d" does not exist.', $picklistId)
            : null;
    }

    /**
     * @param array<string, mixed> $data
     * @param-out array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function handleInlinePicklistCreation(
        array &$data,
        array $input,
        ?PermissionContext $context,
        mixed $rawNewValues
    ): ?string {
        $moduleId = (int) ($data['module_id'] ?? $input['module_id'] ?? 0);
        $fieldLabel = (string) ($data['label'] ?? $input['label'] ?? 'Field');
        $fieldKey = (string) ($data['field_key'] ?? $input['field_key'] ?? 'field');
        $customName = (string) ($input['new_picklist_name'] ?? $data['new_picklist_name'] ?? '');
        $userId = $context !== null ? $context->actorUserId : 1;

        try {
            $newPicklistId = $this->inlinePicklistService->createInlinePicklist(
                $moduleId,
                $fieldLabel,
                $fieldKey,
                $customName !== '' ? $customName : null,
                $rawNewValues,
                $userId
            );
            $data['picklist_id'] = $newPicklistId;
            unset($data['new_picklist_values'], $data['new_picklist_name']);

            return null;
        } catch (\Exception $e) {
            error_log('[FieldDefinitionUiTypeValidator] Inline picklist creation failed: ' . $e->getMessage());

            return 'Failed to create inline picklist. Please verify the provided values and try again.';
        }
    }

    /**
     * Validates relational field requirements and resolves relation table and key.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function validateAndEnrichRelationalField(array &$data, array $input): ?string
    {
        $relModule = trim((string) ($data['relation_module'] ?? $input['relation_module'] ?? ''));
        if ($relModule === '') {
            return 'Target related module (relation_module) is required for relational field.';
        }

        $row = $this->validationRepo->findModuleTableMetadata($this->tablePrefix . 'core_module_records', $relModule);
        if ($row === null) {
            return sprintf('Target relation module "%s" does not exist.', $relModule);
        }

        $data['relation_module'] = $relModule;
        $data['relation_table'] = $row['table_name'];
        $data['relation_key'] = $row['primary_key'];
        $data['picklist_id'] = null;

        return null;
    }

    /**
     * Validates virtual composite field components.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function validateCompositeField(array &$data, array $input): ?string
    {
        $comp = $input['composite_fields'] ?? $data['composite_fields'] ?? null;
        if (!is_array($comp) || count(array_filter($comp)) < 2) {
            return 'At least two source fields are required for virtual composite field.';
        }

        $data['picklist_id'] = null;
        $data['relation_module'] = null;

        return null;
    }

    /**
     * Cleans up picklist and relation attributes for standalone scalar fields.
     *
     * @param array<string, mixed> $data
     */
    private function cleanIrrelevantRelationalData(array &$data): void
    {
        $data['picklist_id'] = null;
        $data['relation_module'] = null;
        $data['relation_table'] = null;
        $data['relation_key'] = null;
    }

    /**
     * Checks if picklist exists in database.
     */
    public function picklistExists(int $picklistId): bool
    {
        return $this->validationRepo->picklistExists($this->tablePrefix . 'core_picklist_records', $picklistId);
    }
}
