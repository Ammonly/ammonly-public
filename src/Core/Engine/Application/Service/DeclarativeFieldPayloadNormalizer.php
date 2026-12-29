<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Dto\DeclarativeFieldPayloadResult;
use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Application\Registry\FieldMechanismRegistry;
use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Validator\FieldRulesValidator;
use App\Core\Engine\Application\Validator\UiTypeValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Central `UIType` + Axis-1 `SmartPatternEngine` payload normalizer and validator for standalone
 * forms and storefront/portal plugins (`Newsletter`, `B2B Lead`, `Checkout`, `Inquiries`) (`#622`).
 *
 * Guarantees that non-CRUD intake surfaces use the exact same parsing, phone E.164 normalization,
 * regex `<:fn:>` evaluation, and `UiTypeValidator` contracts as `UniversalCrudService`, while operating
 * strictly inside the active tier (`{prefix}core_field_records` + `{prefix}core_settings_records`).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class DeclarativeFieldPayloadNormalizer
{
    private const string SETTING_DEFAULT_COUNTRY = 'regional.default_country_code';

    private ?PDO $pdo;
    private string $prefix;
    private SmartPatternEngine $patternEngine;
    private UniversalInputTransformer $inputTransformer;
    private UiTypeValidator $uiTypeValidator;
    private FieldRulesValidator $rulesValidator;
    private SqlRecordDuplicateRepository $metadataRepo;

    public function __construct(
        ?PDO $pdo = null,
        ?string $tierPrefix = null,
        ?FieldMechanismRegistry $registry = null,
        ?UiTypeValidator $uiTypeValidator = null,
        bool $autoResolvePdo = false,
    ) {
        $this->pdo = $pdo ?? ($autoResolvePdo ? FallbackPdoResolver::resolveDefaultConnection() : null);
        $cand = $tierPrefix !== null ? trim($tierPrefix) : (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = TierRegistry::isValidPrefix($cand) ? $cand : AppTier::panel()->prefix();
        $mechRegistry = $registry ?? FieldMechanismRegistryFactory::createDefault();
        $this->patternEngine = new SmartPatternEngine($mechRegistry);
        $this->inputTransformer = new UniversalInputTransformer(
            DefaultTransformersFactory::createPipeline(),
            $this->patternEngine
        );
        $this->uiTypeValidator = $uiTypeValidator ?? new UiTypeValidator();
        $this->rulesValidator = new FieldRulesValidator($this->patternEngine);
        $this->metadataRepo = new SqlRecordDuplicateRepository($this->pdo, $this->prefix);
    }

    /**
     * Normalizes and validates `$payload` against tier-local module `FieldMetadata` merged with
     * canonical UIType fallback specifications.
     *
     * @param array<string, mixed> $payload
     * @param array<string, array{
     *     uitype_id: int,
     *     uitype_name: string,
     *     label?: string,
     *     required?: bool,
     *     max_length?: int,
     *     input_pattern?: ?string,
     *     ui_widget?: ?string
     * }> $fieldSpecs
     */
    public function normalizeAndValidate(
        string $moduleName,
        array $payload,
        array $fieldSpecs,
    ): DeclarativeFieldPayloadResult {
        $fields = $this->resolveEffectiveFields($moduleName, $fieldSpecs);
        $enrichedInput = $this->withTierLocalCountry($payload);
        $transformed = $this->inputTransformer->transformInput(array_values($fields), $enrichedInput);

        $errors = [];
        $normalized = [];
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $payload) && !$field->isMandatory) {
                continue;
            }
            $val = $transformed[$key] ?? null;
            $normalized[$key] = $val;
            $err = $this->validateSingleValue($field, $val, $enrichedInput);
            if ($err !== null) {
                $errors[$key] = $err;
            }
        }

        return new DeclarativeFieldPayloadResult($errors === [], $normalized, $errors);
    }

    /**
     * Builds the client-side Axis-1/Axis-2 descriptor (`patternRule`, `widget`, `bounds`) for a plugin field,
     * stripping duplicate-probe flags (`dupMode`) on public storefront surfaces.
     *
     * @param array<string, mixed> $fieldSpec
     * @return array<string, mixed>
     */
    public function buildPublicPluginMechanismSpec(array $fieldSpec, ?string $moduleName = null): array
    {
        $fieldKey = strtolower(trim((string) ($fieldSpec['field_key'] ?? '')));
        if ($fieldKey === '') {
            return [];
        }

        $specEntry = [
            'uitype_id'     => (int) ($fieldSpec['uitype_id'] ?? UiTypeId::StringInput->value),
            'uitype_name'   => (string) ($fieldSpec['uitype_name'] ?? UiTypeId::StringInput->slug()),
            'label'         => (string) ($fieldSpec['label'] ?? $fieldKey),
            'required'      => (bool) ($fieldSpec['required'] ?? false),
            'max_length'    => isset($fieldSpec['max_length']) ? (int) $fieldSpec['max_length'] : null,
            'input_pattern' => isset($fieldSpec['input_pattern']) ? (string) $fieldSpec['input_pattern'] : null,
            'ui_widget'     => isset($fieldSpec['ui_widget']) ? (string) $fieldSpec['ui_widget'] : null,
        ];
        $resolved = $this->resolveEffectiveFields((string) ($moduleName ?? ''), [$fieldKey => $specEntry]);
        $field = $resolved[$fieldKey] ?? null;
        if (!$field instanceof FieldMetadata) {
            return [];
        }

        $descriptor = $this->patternEngine->buildClientDescriptor($field);
        unset($descriptor['dupMode'], $descriptor['dupMatcher']);

        return $descriptor;
    }

    /**
     * @param array<string, array<string, mixed>> $fieldSpecs
     * @return array<string, FieldMetadata>
     */
    private function resolveEffectiveFields(string $moduleName, array $fieldSpecs): array
    {
        $modRow = ($this->pdo !== null && trim($moduleName) !== '')
            ? $this->metadataRepo->resolveModuleRow($this->prefix, strtolower(trim($moduleName)))
            : null;
        $moduleId = is_array($modRow) ? (int) ($modRow['id'] ?? 0) : 0;

        $resolved = [];
        $sort = 10;
        foreach ($fieldSpecs as $key => $spec) {
            $dbField = $moduleId > 0 ? $this->metadataRepo->loadFieldMetadata($this->prefix, $moduleId, $key) : null;
            $resolved[$key] = $this->mergeSpecWithDbMetadata($key, $spec, $dbField, $moduleId, $sort);
            $sort += 10;
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function mergeSpecWithDbMetadata(
        string $key,
        array $spec,
        ?FieldMetadata $dbField,
        int $moduleId,
        int $sortOrder,
    ): FieldMetadata {
        $base = self::extractDbFieldDefaults($dbField, $key, $sortOrder);
        $rules = $base['rules'];
        if (isset($spec['max_length']) && is_numeric($spec['max_length']) && !isset($rules['max_length'])) {
            $rules['max_length'] = (int) $spec['max_length'];
        }
        $pattern = $base['pattern'] ?? ($spec['input_pattern'] ?? null);
        $widget = $base['widget'] ?? ($spec['ui_widget'] ?? null);
        $required = array_key_exists('required', $spec) ? (bool) $spec['required'] : $base['mandatory'];

        return FieldMetadata::fromRow([
            'id'                => $base['id'],
            'module_id'         => $moduleId,
            'field_key'         => $key,
            'column_expression' => $key,
            'label'             => (string) ($spec['label'] ?? $base['label']),
            'uitype_id'         => (int) ($spec['uitype_id'] ?? UiTypeId::StringInput->value),
            'uitype_name'       => (string) ($spec['uitype_name'] ?? $base['uitype_name']),
            'is_mandatory'      => $required ? 1 : 0,
            'is_readonly'       => 0,
            'is_system'         => 0,
            'sort_order'        => $sortOrder,
            'validation_rules'  => $rules,
            'input_pattern'     => is_string($pattern) && trim($pattern) !== '' ? trim($pattern) : null,
            'ui_widget'         => is_string($widget) && trim($widget) !== '' ? trim($widget) : null,
            'duplicate_mode'    => 'none',
        ]);
    }

    /**
     * @return array{
     *     id: int,
     *     label: string,
     *     uitype_name: string,
     *     mandatory: bool,
     *     pattern: ?string,
     *     widget: ?string,
     *     rules: array<string, mixed>
     * }
     */
    private static function extractDbFieldDefaults(?FieldMetadata $dbField, string $key, int $sortOrder): array
    {
        if ($dbField === null) {
            return [
                'id' => $sortOrder, 'label' => $key, 'uitype_name' => 'string_input',
                'mandatory' => false, 'pattern' => null, 'widget' => null, 'rules' => [],
            ];
        }

        return [
            'id'          => $dbField->id,
            'label'       => $dbField->label,
            'uitype_name' => $dbField->uitypeName,
            'mandatory'   => $dbField->isMandatory,
            'pattern'     => $dbField->inputPattern,
            'widget'      => $dbField->uiWidget,
            'rules'       => $dbField->validationRules,
        ];
    }

    /**
     * @param array<string, mixed> $contextPayload
     */
    private function validateSingleValue(FieldMetadata $field, mixed $val, array $contextPayload): ?string
    {
        if ($val === null || $val === '') {
            return $field->isMandatory ? sprintf('Field "%s" is required.', $field->label) : null;
        }

        return $this->uiTypeValidator->validateUiType($field, $val)
            ?? $this->rulesValidator->validateRules($field, $val, $contextPayload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withTierLocalCountry(array $payload): array
    {
        if (isset($payload['_tier_country']) || $this->pdo === null) {
            return $payload;
        }
        $val = $this->metadataRepo->fetchTierSetting($this->prefix, self::SETTING_DEFAULT_COUNTRY);
        if ($val !== null) {
            $payload['_tier_country'] = $val;
        }

        return $payload;
    }
}
