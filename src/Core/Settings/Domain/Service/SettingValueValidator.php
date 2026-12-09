<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Domain\Model\SettingValidationOutcome;
use App\Core\Settings\Domain\Model\SettingValidationRule;
use DateTimeZone;

/**
 * Domain service enforcing strict type, bound, enum, and security constraints on system settings.
 *
 * @package App\Core\Settings\Domain\Service
 */
final readonly class SettingValueValidator
{
    /** @var list<string> Immutable security and cryptographic settings blocked from REST/CRUD mutation. */
    public const array PROTECTED_SECURITY_KEYS = [
        'system_api_token',
        'system_api_token_hash',
        'system_serial_number',
    ];

    private SettingConstraintCatalog $catalog;

    public function __construct(?SettingConstraintCatalog $catalog = null)
    {
        $this->catalog = $catalog ?? new SettingConstraintCatalog();
    }

    public static function isProtectedSecurityKey(string $key): bool
    {
        return in_array(strtolower(trim($key)), self::PROTECTED_SECURITY_KEYS, true);
    }

    /**
     * Validates and normalizes a proposed parameter value against its domain rule and persistence flags.
     */
    public function validate(
        string $key,
        string $rawValue,
        string $valueType = SettingConstraintCatalog::TYPE_STRING,
        bool   $isReadonly = false
    ): SettingValidationOutcome {
        if ($isReadonly || self::isProtectedSecurityKey($key)) {
            return SettingValidationOutcome::invalid(
                'SETTING_READONLY',
                'This parameter is read-only and cannot be modified.'
            );
        }

        $rule = $this->catalog->resolveRule($key, $valueType);
        if ($this->hasForbiddenControlChars($rawValue, $rule->inputType)) {
            return SettingValidationOutcome::invalid(
                'INVALID_CHARACTERS',
                'Value contains disallowed control characters.'
            );
        }

        return match ($rule->inputType) {
            SettingConstraintCatalog::TYPE_BOOLEAN => $this->validateBoolean($rawValue),
            SettingConstraintCatalog::TYPE_INTEGER => $this->validateInteger($rawValue, $rule),
            SettingConstraintCatalog::TYPE_DECIMAL => $this->validateDecimal($rawValue, $rule),
            SettingConstraintCatalog::TYPE_SELECT  => $this->validateSelect($rawValue, $rule),
            SettingConstraintCatalog::TYPE_JSON    => $this->validateJson($rawValue, $rule),
            default                                => $this->validateString($rawValue, $rule),
        };
    }

    private function hasForbiddenControlChars(string $value, string $inputType): bool
    {
        if ($inputType === SettingConstraintCatalog::TYPE_JSON) {
            return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1;
        }

        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    private function validateBoolean(string $rawValue): SettingValidationOutcome
    {
        $norm = strtolower(trim($rawValue));
        if ($norm === '1' || $norm === 'true') {
            return SettingValidationOutcome::valid('1');
        }
        if ($norm === '0' || $norm === 'false') {
            return SettingValidationOutcome::valid('0');
        }

        return SettingValidationOutcome::invalid(
            'INVALID_BOOLEAN',
            'Boolean parameter accepts only 0 (off) or 1 (on).'
        );
    }

    private function validateInteger(string $rawValue, SettingValidationRule $rule): SettingValidationOutcome
    {
        $trimmed = trim($rawValue);
        if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
            return SettingValidationOutcome::invalid(
                'INVALID_INTEGER',
                'Value must be a valid whole integer.'
            );
        }

        $intVal = (int) $trimmed;
        if (($rule->min !== null && $intVal < $rule->min) || ($rule->max !== null && $intVal > $rule->max)) {
            return SettingValidationOutcome::invalid(
                'OUT_OF_RANGE',
                sprintf('Value must be between %d and %d.', $rule->min ?? 0, $rule->max ?? PHP_INT_MAX)
            );
        }

        return SettingValidationOutcome::valid((string) $intVal);
    }

    private function validateDecimal(string $rawValue, SettingValidationRule $rule): SettingValidationOutcome
    {
        $normalized = str_replace(',', '.', trim($rawValue));
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized) !== 1) {
            return SettingValidationOutcome::invalid(
                'INVALID_DECIMAL',
                'Value must be a non-negative amount with up to 2 decimal places (e.g. 19.99).'
            );
        }

        $floatVal = (float) $normalized;
        if (($rule->min !== null && $floatVal < $rule->min) || ($rule->max !== null && $floatVal > $rule->max)) {
            return SettingValidationOutcome::invalid(
                'OUT_OF_RANGE',
                sprintf('Amount must be between %d and %d.', $rule->min ?? 0, $rule->max ?? 999999)
            );
        }

        return SettingValidationOutcome::valid(number_format($floatVal, 2, '.', ''));
    }

    private function validateSelect(string $rawValue, SettingValidationRule $rule): SettingValidationOutcome
    {
        $trimmed = trim($rawValue);
        if ($rule->format === 'timezone') {
            return in_array($trimmed, DateTimeZone::listIdentifiers(), true)
                ? SettingValidationOutcome::valid($trimmed)
                : SettingValidationOutcome::invalid('INVALID_TIMEZONE', 'Selected timezone identifier is invalid.');
        }

        $allowed = array_map(static fn(array $opt): string => $opt['value'], $rule->options);
        $matchesCodePattern = $rule->pattern !== null
            && in_array($rule->format, ['currency_code', 'language_code'], true)
            && preg_match('#' . $rule->pattern . '#', $trimmed) === 1;

        return (in_array($trimmed, $allowed, true) || $matchesCodePattern)
            ? SettingValidationOutcome::valid($trimmed)
            : SettingValidationOutcome::invalid(
                'INVALID_OPTION',
                sprintf('Allowed values: %s.', implode(', ', $allowed))
            );
    }

    private function validateJson(string $rawValue, SettingValidationRule $rule): SettingValidationOutcome
    {
        $trimmed = trim($rawValue);
        if ($trimmed === '' || mb_strlen($trimmed) > $rule->maxLength || !json_validate($trimmed)) {
            return SettingValidationOutcome::invalid(
                'INVALID_JSON',
                'Value must be a valid JSON document.'
            );
        }

        return SettingValidationOutcome::valid($trimmed);
    }

    private function validateString(string $rawValue, SettingValidationRule $rule): SettingValidationOutcome
    {
        $trimmed = trim($rawValue);
        if ($trimmed === '') {
            return $rule->required
                ? SettingValidationOutcome::invalid('VALUE_REQUIRED', 'This parameter cannot be empty.')
                : SettingValidationOutcome::valid('');
        }

        if (mb_strlen($trimmed) > $rule->maxLength) {
            return SettingValidationOutcome::invalid(
                'VALUE_TOO_LONG',
                sprintf('Value must not exceed %d characters.', $rule->maxLength)
            );
        }

        return $this->validateStringFormat($trimmed, $rule);
    }

    private function validateStringFormat(string $trimmed, SettingValidationRule $rule): SettingValidationOutcome
    {
        if ($rule->format === 'email') {
            return filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false
                ? SettingValidationOutcome::valid($trimmed)
                : SettingValidationOutcome::invalid('INVALID_EMAIL', 'Please enter a valid email address.');
        }

        if ($rule->format === 'iban') {
            $compact = strtoupper((string) preg_replace('/\s+/', '', $trimmed));
            return preg_match('/^[A-Z]{2}[0-9A-Z]{13,32}$/', $compact) === 1
                ? SettingValidationOutcome::valid($compact)
                : SettingValidationOutcome::invalid('INVALID_IBAN', 'Please enter a valid IBAN bank account number.');
        }

        return $this->validatePatternFormat($trimmed, $rule);
    }

    private function validatePatternFormat(string $trimmed, SettingValidationRule $rule): SettingValidationOutcome
    {
        if ($rule->pattern !== null && preg_match('#' . $rule->pattern . '#', $trimmed) !== 1) {
            $msg = match ($rule->format) {
                'route'    => 'Route must start with "/" and contain only safe relative path characters.',
                'log_path' => 'Log directory must be a safe relative path inside "storage/logs".',
                'slug'     => 'Slug may contain only lowercase letters, digits, and single hyphens.',
                default    => 'Value does not match the required format.',
            };
            return SettingValidationOutcome::invalid('INVALID_FORMAT', $msg);
        }

        return SettingValidationOutcome::valid($trimmed);
    }
}
