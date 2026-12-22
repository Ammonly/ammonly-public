<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Shared\Domain\Validation\TaxIdentifierValidator;

/**
 * Validates field values against Axis-1 `input_pattern` (`Regex + <:fn:>`) and `validation_rules` JSON
 * (min, max, allow_negative, regex, allowed values, cross-field rules).
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class FieldRulesValidator
{
    private SmartPatternEngine $patternEngine;

    public function __construct(?SmartPatternEngine $patternEngine = null)
    {
        $this->patternEngine = $patternEngine ?? new SmartPatternEngine();
    }

    /**
     * Validates field value against `inputPattern` and `validation_rules` JSON configuration.
     *
     * @param FieldMetadata        $field Field definition with validation rules.
     * @param mixed                $value Non-empty value to validate.
     * @param array<string, mixed> $data  Full input data payload for cross-field validation.
     * @return string|null Error message or null if valid.
     */
    public function validateRules(FieldMetadata $field, mixed $value, array $data): ?string
    {
        if ($field->inputPattern !== null && $field->inputPattern !== '' && is_scalar($value)) {
            $eval = $this->patternEngine->evaluate($field->inputPattern, (string) $value, $data, $field->label);
            if (!$eval->isValid) {
                return $eval->errorMessage;
            }
        }

        $rules = $field->validationRules;
        if (array_key_exists('allow_negative', $rules) && $rules['allow_negative'] === false) {
            $numVal = $this->resolveComparableSize($value);
            if ($numVal !== null && $numVal < 0.0) {
                return sprintf('Field "%s" cannot be negative.', $field->label);
            }
        }

        $error = $this->validateMin($field, $value, $rules)
            ?? $this->validateMax($field, $value, $rules)
            ?? $this->validateFormatAndAllowed($field, $value, $rules, $data);

        return $error ?? $this->validateCrossFieldRules($field, $value, $data, $rules);
    }

    /**
     * Validates cross-field relational rules (after_or_equal, max_duration_hours).
     *
     * @param FieldMetadata        $field Field definition.
     * @param mixed                $value Current field value.
     * @param array<string, mixed> $data  Full input payload.
     * @param array<string, mixed> $rules Decoded validation rules.
     * @return string|null Error message or null if valid.
     */
    private function validateCrossFieldRules(
        FieldMetadata $field,
        mixed         $value,
        array         $data,
        array         $rules
    ): ?string {
        $afterError = $this->validateAfterOrEqual($field, $value, $data, $rules);
        if ($afterError !== null) {
            return $afterError;
        }

        return $this->validateMaxDurationHours($field, $value, $data, $rules);
    }

    /**
     * Validates that field date is after or equal to target field date.
     *
     * @param FieldMetadata        $field Field definition.
     * @param mixed                $value Current field value.
     * @param array<string, mixed> $data  Full input payload.
     * @param array<string, mixed> $rules Decoded validation rules.
     * @return string|null Error message or null if valid.
     */
    private function validateAfterOrEqual(
        FieldMetadata $field,
        mixed         $value,
        array         $data,
        array         $rules
    ): ?string {
        $targetKey = is_string($rules['after_or_equal'] ?? null) ? $rules['after_or_equal'] : null;
        $targetVal = $targetKey !== null ? ($data[$targetKey] ?? null) : null;
        if ($targetKey === null || !is_scalar($targetVal) || !is_scalar($value) || (string) $targetVal === '') {
            return null;
        }

        $targetTime = strtotime((string) $targetVal);
        $currTime   = strtotime((string) $value);

        if ($targetTime !== false && $currTime !== false && $currTime < $targetTime) {
            return sprintf('Field "%s" cannot be earlier than "%s".', $field->label, $targetKey);
        }

        return null;
    }

    /**
     * Validates that duration between target field and current field does not exceed hours limit.
     *
     * @param FieldMetadata        $field Field definition.
     * @param mixed                $value Current field value.
     * @param array<string, mixed> $data  Full input payload.
     * @param array<string, mixed> $rules Decoded validation rules.
     * @return string|null Error message or null if valid.
     */
    private function validateMaxDurationHours(
        FieldMetadata $field,
        mixed         $value,
        array         $data,
        array         $rules
    ): ?string {
        $refKey = is_string($rules['after_or_equal'] ?? null) ? $rules['after_or_equal'] : 'start_date';
        $refVal = $data[$refKey] ?? null;
        if (
            !isset($rules['max_duration_hours'])
            || !is_numeric($rules['max_duration_hours'])
            || !is_scalar($refVal)
            || !is_scalar($value)
            || (string) $refVal === ''
        ) {
            return null;
        }

        $startTime = strtotime((string) $refVal);
        $endTime   = strtotime((string) $value);
        $maxHours  = (float) $rules['max_duration_hours'];

        if ($startTime !== false && $endTime !== false && ($endTime - $startTime) > ($maxHours * 3600)) {
            return sprintf(
                'Duration between "%s" and "%s" cannot exceed %s hours.',
                $refKey,
                $field->label,
                (string) $maxHours
            );
        }

        return null;
    }

    /**
     * Validates min length / numeric range.
     *
     * @param FieldMetadata        $field Field metadata.
     * @param mixed                $value Input value.
     * @param array<string, mixed> $rules Rule config.
     * @return string|null Error message or null.
     */
    private function validateMin(FieldMetadata $field, mixed $value, array $rules): ?string
    {
        if (
            isset($rules['min_length'])
            && is_scalar($value)
            && mb_strlen((string) $value) < (int) $rules['min_length']
        ) {
            return sprintf(
                'Field "%s" length must be at least %d characters.',
                $field->label,
                (int) $rules['min_length']
            );
        }
        if (isset($rules['min'])) {
            $numValue = $this->resolveComparableSize($value);
            if ($numValue !== null && $numValue < (float) $rules['min']) {
                return sprintf('Field "%s" must be at least %s.', $field->label, (string) $rules['min']);
            }
        }
        return null;
    }

    /**
     * Validates max length / numeric range.
     *
     * @param FieldMetadata        $field Field metadata.
     * @param mixed                $value Input value.
     * @param array<string, mixed> $rules Rule config.
     * @return string|null Error message or null.
     */
    private function validateMax(FieldMetadata $field, mixed $value, array $rules): ?string
    {
        if (
            isset($rules['max_length'])
            && is_scalar($value)
            && mb_strlen((string) $value) > (int) $rules['max_length']
        ) {
            return sprintf(
                'Field "%s" length must not exceed %d characters.',
                $field->label,
                (int) $rules['max_length']
            );
        }
        if (isset($rules['max'])) {
            $numValue = $this->resolveComparableSize($value);
            if ($numValue !== null && $numValue > (float) $rules['max']) {
                return sprintf('Field "%s" must not exceed %s.', $field->label, (string) $rules['max']);
            }
        }
        return null;
    }

    /**
     * Validates regex format, declarative semantic format (`tax_id`), and allowed values enum.
     *
     * @param FieldMetadata        $field Field metadata.
     * @param mixed                $value Input value.
     * @param array<string, mixed> $rules Rule config.
     * @param array<string, mixed> $data  Full input payload for optional country context.
     * @return string|null Error message or null.
     */
    private function validateFormatAndAllowed(
        FieldMetadata $field,
        mixed $value,
        array $rules,
        array $data = []
    ): ?string {
        if (($rules['format'] ?? null) === 'tax_id') {
            $rawCountry = $data['country_code'] ?? ($data['billing_country'] ?? ($data['address_country'] ?? null));
            $country = is_scalar($rawCountry) ? (string) $rawCountry : null;
            if (!is_scalar($value) || !TaxIdentifierValidator::isValidInternationalTaxId((string) $value, $country)) {
                return sprintf('Field "%s" contains an invalid tax identifier.', $field->label);
            }
        }

        if (isset($rules['regex']) && is_string($rules['regex']) && !$this->matchesRegex($value, $rules['regex'])) {
            return sprintf('Field "%s" has an invalid format.', $field->label);
        }

        $invalidAllowed = isset($rules['allowed_values'])
            && is_array($rules['allowed_values'])
            && !$this->matchesAllowedValues($value, $rules['allowed_values']);

        return $invalidAllowed ? sprintf('Field "%s" contains an invalid value.', $field->label) : null;
    }

    private function resolveComparableSize(mixed $value): ?float
    {
        if (is_array($value)) {
            return (float) count($value);
        }
        if (is_numeric($value)) {
            return (float) $value;
        }

        return is_scalar($value) ? (float) mb_strlen((string) $value) : null;
    }

    private function matchesRegex(mixed $value, string $pattern): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_scalar($item) || preg_match($pattern, (string) $item) !== 1) {
                    return false;
                }
            }

            return true;
        }

        return is_scalar($value) && preg_match($pattern, (string) $value) === 1;
    }

    /**
     * @param array<int|string, mixed> $allowedValues
     */
    private function matchesAllowedValues(mixed $value, array $allowedValues): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!in_array($item, $allowedValues, true)) {
                    return false;
                }
            }

            return true;
        }

        return in_array($value, $allowedValues, true);
    }
}
