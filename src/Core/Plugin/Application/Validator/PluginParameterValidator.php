<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Validator\UiTypeValidator;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use Exception;
use Yiisoft\Hydrator\Hydrator;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Validates and normalizes declarative `Config/plugin.php` parameters against canonical system `UITypes`,
 * numeric/string/option bounds, and optional `final readonly` `*ParamsDto` classes.
 */
final readonly class PluginParameterValidator
{
    public function __construct(
        private UiTypeValidator $uiTypeValidator = new UiTypeValidator(),
        private Hydrator $hydrator = new Hydrator(),
        private ValidatorInterface $dtoValidator = new Validator(),
    ) {
    }

    /**
     * Validates `$rawParams` for CRUD persistence (`#1081 layout_widgets`) and throws `ValidationException` on failure.
     *
     * @param array<string, mixed> $rawParams
     * @return array<string, mixed>
     */
    public function validateOrThrow(PluginManifest $manifest, array $rawParams): array
    {
        $result = $this->validate($manifest, $rawParams);
        if ($result['errors'] !== []) {
            throw new ValidationException($result['errors']);
        }

        return $result['values'];
    }

    /**
     * Validates `$rawParams` against `$manifest->parameters` and optional `$manifest->paramsDtoClass`.
     *
     * @param array<string, mixed> $rawParams
     * @return array{values: array<string, mixed>, errors: array<string, string>}
     */
    public function validate(PluginManifest $manifest, array $rawParams): array
    {
        if ($manifest->parameters === [] && $manifest->paramsDtoClass === null) {
            return ['values' => $this->preserveSafePassthrough($manifest, $rawParams), 'errors' => []];
        }

        $normalized = [];
        $errors = [];
        foreach ($manifest->parameters as $paramKey => $spec) {
            [$isValid, $coerced, $error] = $this->validateSingleParameter($paramKey, $spec, $rawParams);
            if (!$isValid && $error !== null) {
                $errors['params_json.' . $paramKey] = $error;
                continue;
            }
            if ($coerced !== null || array_key_exists($paramKey, $rawParams) || array_key_exists('default', $spec)) {
                $normalized[$paramKey] = $coerced;
            }
        }

        if ($manifest->editorArchetype === PluginManifest::ARCHETYPE_HTML && isset($rawParams['html'])) {
            $normalized['html'] = HtmlSanitizerService::sanitizeRichText((string) $rawParams['html']);
        }
        if ($errors === [] && $manifest->paramsDtoClass !== null) {
            $errors = $this->validateDto($manifest->paramsDtoClass, $normalized);
        }

        return ['values' => $normalized, 'errors' => $errors];
    }

    /**
     * Convenience runtime helper: returns `$runtimeOptions` unchanged when `$manifest` has no declared parameters.
     *
     * @param array<string, mixed> $runtimeOptions
     * @return array<string, mixed>
     */
    public static function sanitizeIfDeclared(?PluginManifest $manifest, array $runtimeOptions): array
    {
        return ($manifest !== null && $manifest->parameters !== [])
            ? (new self())->sanitizeForRuntime($manifest, $runtimeOptions)
            : $runtimeOptions;
    }

    /**
     * Sanitizes runtime options (`PositionManager`, `CmsLayoutWidgetService`, `{{ plugin:... }}` shortcodes),
     * falling back to declared parameter defaults whenever an inline or stored parameter violates its UIType/bounds.
     *
     * @param array<string, mixed> $runtimeOptions
     * @return array<string, mixed>
     */
    public function sanitizeForRuntime(PluginManifest $manifest, array $runtimeOptions): array
    {
        if ($manifest->parameters === []) {
            return $runtimeOptions;
        }

        $sanitized = $runtimeOptions;
        foreach ($manifest->parameters as $paramKey => $spec) {
            [$isValid, $coerced] = $this->validateSingleParameter($paramKey, $spec, $runtimeOptions);
            if ($isValid) {
                if ($coerced !== null || array_key_exists($paramKey, $runtimeOptions)) {
                    $sanitized[$paramKey] = $coerced;
                }
                continue;
            }
            if (array_key_exists('default', $spec)) {
                $sanitized[$paramKey] = $spec['default'];
            } else {
                unset($sanitized[$paramKey]);
            }
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $input
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function validateSingleParameter(string $key, array $spec, array $input): array
    {
        $label = is_string($spec['label'] ?? null) && trim($spec['label']) !== '' ? trim($spec['label']) : $key;
        $hasInput = array_key_exists($key, $input) && !$this->isEmptyValue($input[$key]);
        if (!$hasInput) {
            $default = $spec['default'] ?? null;

            return ((bool) ($spec['required'] ?? false) && $this->isEmptyValue($default))
                ? [false, null, sprintf('Parameter "%s" is required.', $label)]
                : [true, $default, null];
        }

        $uiType = $this->resolveUiType($spec['uitype'] ?? 1001);

        return $uiType === null
            ? [false, null, sprintf('Parameter "%s" references an unknown UIType.', $label)]
            : $this->validateNonEmptyValue($key, $label, $uiType, $spec, $input[$key]);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function validateNonEmptyValue(
        string $key,
        string $label,
        UiTypeId $uiType,
        array $spec,
        mixed $rawValue,
    ): array {
        $field = $this->buildSyntheticField($key, $label, $uiType, $spec);
        $uiTypeError = $this->validateViaUiType($field, $uiType, $rawValue);
        if ($uiTypeError !== null) {
            return [false, null, $uiTypeError];
        }

        $coerced = $this->coerceValue($uiType, $rawValue, $spec);
        $boundsError = $this->checkSpecBounds($label, $coerced, $spec);

        return $boundsError !== null ? [false, null, $boundsError] : [true, $coerced, null];
    }

    private function validateViaUiType(FieldMetadata $field, UiTypeId $uiType, mixed $rawValue): ?string
    {
        if ($uiType === UiTypeId::JsonDisplay && is_array($rawValue)) {
            return null;
        }
        if (!is_scalar($rawValue) && !is_array($rawValue)) {
            return sprintf('Parameter "%s" has an unsupported value type.', $field->label);
        }

        return $this->uiTypeValidator->validateUiType($field, $rawValue);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function coerceValue(UiTypeId $uiType, mixed $rawValue, array $spec): mixed
    {
        if ($uiType === UiTypeId::BooleanToggle || $uiType->isBoolean()) {
            return $this->coerceBooleanValue($rawValue, $spec);
        }

        return match ($uiType) {
            UiTypeId::IntegerNumber, UiTypeId::StarRating => (int) $rawValue,
            UiTypeId::DecimalNumber, UiTypeId::CurrencyAmount =>
                (float) str_replace(',', '.', trim((string) $rawValue)),
            UiTypeId::EditorFullscreen => HtmlSanitizerService::sanitizeRichText((string) $rawValue),
            UiTypeId::JsonDisplay      => $this->coerceJsonValue($rawValue),
            default                    => is_string($rawValue) ? trim($rawValue) : $rawValue,
        };
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function coerceBooleanValue(mixed $rawValue, array $spec): int|bool
    {
        $boolVal = in_array($rawValue, [true, 1, '1', 'true'], true);
        if (is_int($spec['default'] ?? null)) {
            return $boolVal ? 1 : 0;
        }

        return $boolVal;
    }

    private function coerceJsonValue(mixed $rawValue): mixed
    {
        if (!is_string($rawValue)) {
            return $rawValue;
        }
        $decoded = json_decode($rawValue, true);

        return is_array($decoded) ? $decoded : $rawValue;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function checkSpecBounds(string $label, mixed $value, array $spec): ?string
    {
        $numErr = (is_int($value) || is_float($value)) ? $this->checkNumericBounds($label, $value, $spec) : null;
        if ($numErr !== null) {
            return $numErr;
        }
        $strErr = is_string($value) ? $this->checkStringBounds($label, $value, $spec) : null;

        return $strErr ?? $this->checkAllowedOptions($label, $value, $spec['options'] ?? null);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function checkNumericBounds(string $label, int|float $value, array $spec): ?string
    {
        if (isset($spec['min']) && is_numeric($spec['min']) && $value < (float) $spec['min']) {
            return sprintf('Parameter "%s" must be at least %s.', $label, (string) $spec['min']);
        }
        if (isset($spec['max']) && is_numeric($spec['max']) && $value > (float) $spec['max']) {
            return sprintf('Parameter "%s" cannot exceed %s.', $label, (string) $spec['max']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function checkStringBounds(string $label, string $value, array $spec): ?string
    {
        if (isset($spec['max_length']) && is_int($spec['max_length']) && mb_strlen($value) > $spec['max_length']) {
            return sprintf('Parameter "%s" cannot exceed %d characters.', $label, $spec['max_length']);
        }
        $pattern = is_string($spec['pattern'] ?? null) ? $spec['pattern'] : '';
        if ($pattern !== '' && @preg_match($pattern, $value) !== 1) {
            return sprintf('Parameter "%s" does not match the required format.', $label);
        }

        return null;
    }

    private function checkAllowedOptions(string $label, mixed $value, mixed $rawOptions): ?string
    {
        if (!is_array($rawOptions) || $rawOptions === []) {
            return null;
        }
        $allowed = array_is_list($rawOptions)
            ? array_map(static fn(mixed $v): string => (string) $v, $rawOptions)
            : array_map(static fn(int|string $k): string => (string) $k, array_keys($rawOptions));
        $candidates = is_array($value) ? $value : [$value];
        foreach ($candidates as $item) {
            if (!is_scalar($item) || !in_array((string) $item, $allowed, true)) {
                return sprintf('Parameter "%s" must be one of: %s.', $label, implode(', ', $allowed));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, string>
     */
    private function validateDto(string $dtoClass, array $normalized): array
    {
        if (!class_exists($dtoClass)) {
            return ['params_json' => sprintf('Configured ParamsDto class "%s" was not found.', $dtoClass)];
        }
        $errors = [];
        try {
            /** @var class-string $dtoClass */
            $dto = $this->hydrator->create($dtoClass, $normalized);
            $result = $this->dtoValidator->validate($dto);
            if (!$result->isValid()) {
                foreach ($result->getErrorMessagesIndexedByPath() as $path => $messages) {
                    $key = $path !== '' ? 'params_json.' . $path : 'params_json';
                    $errors[$key] = implode(' ', $messages);
                }
            }
        } catch (Exception $e) {
            error_log(sprintf(
                '[PluginParameterValidator] DTO hydration failed for %s: %s',
                $dtoClass,
                $e->getMessage(),
            ));
            $errors['params_json'] = 'Plugin parameter payload could not be hydrated into its contract DTO.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function buildSyntheticField(string $key, string $label, UiTypeId $uiType, array $spec): FieldMetadata
    {
        $filterOptions = [];
        if (is_array($spec['options'] ?? null)) {
            foreach ($spec['options'] as $optKey => $optVal) {
                $k = array_is_list($spec['options']) ? (string) $optVal : (string) $optKey;
                $filterOptions[$k] = (string) $optVal;
            }
        }

        return new FieldMetadata(
            id: 0,
            moduleId: 1081,
            fieldKey: $key,
            columnExpression: $key,
            label: $label,
            uitypeName: $uiType->slug(),
            isSortable: false,
            isFilterable: false,
            isMandatory: (bool) ($spec['required'] ?? false),
            isUnique: false,
            isSystem: false,
            isReadonly: false,
            sortOrder: 0,
            filterOptions: $filterOptions,
        );
    }

    private function resolveUiType(mixed $rawUiType): ?UiTypeId
    {
        return (is_int($rawUiType) || is_string($rawUiType))
            ? UiTypeId::tryFromSlugOrCode($rawUiType)
            : null;
    }

    private function isEmptyValue(mixed $val): bool
    {
        return $val === null || (is_string($val) && trim($val) === '') || $val === [];
    }

    /**
     * @param array<string, mixed> $rawParams
     * @return array<string, mixed>
     */
    private function preserveSafePassthrough(PluginManifest $manifest, array $rawParams): array
    {
        if ($manifest->editorArchetype === PluginManifest::ARCHETYPE_HTML && isset($rawParams['html'])) {
            $rawParams['html'] = HtmlSanitizerService::sanitizeRichText((string) $rawParams['html']);
        }

        return $rawParams;
    }
}
