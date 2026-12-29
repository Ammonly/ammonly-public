<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\FieldPatternEvaluatorInterface;
use App\Core\Engine\Domain\Contract\UiTypeImportValidatorLookupInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Shared\Domain\Validation\PhoneNumberParserService;

/** Strict validator and normalizer enforcing UiType contracts and data integrity during imports. */
final readonly class UiTypeImportValidator
{
    private const int DEFAULT_STRING_MAX_LENGTH = 255;
    private const int DEFAULT_TEXT_MAX_LENGTH = 65535;
    private const int INT32_MAX = 2147483647;
    private const int INT32_MIN = -2147483648;
    private const string INT64_MAX_DIGITS = '9223372036854775807';
    private const string INT64_MIN_DIGITS = '9223372036854775808';
    private const string NBSP = "\xc2\xa0";
    private const string HTTPS_SCHEME = 'https://';

    private ImportDateNormalizer $dateNormalizer;

    public function __construct(
        ?ImportDateNormalizer $dateNormalizer = null,
        private ?UiTypeImportValidatorLookupInterface $registry = null,
        private ?FieldPatternEvaluatorInterface $patternEvaluator = null,
    ) {
        $this->dateNormalizer = $dateNormalizer ?? new ImportDateNormalizer();
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    public function validateAndNormalize(mixed $rawValue, FieldMetadata $field): array
    {
        $stringVal = is_scalar($rawValue) ? trim((string) $rawValue) : '';
        $stringVal = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $stringVal);

        if ($stringVal === '') {
            return $field->isMandatory
                ? ['valid' => false, 'value' => null, 'error' => "Field '{$field->label}' is mandatory."]
                : ['valid' => true, 'value' => null, 'error' => null];
        }

        [$patternError, $stringVal] = $this->applyFieldPattern($stringVal, $field);
        if ($patternError !== null) {
            return ['valid' => false, 'value' => null, 'error' => $patternError];
        }

        $registeredValidator = $this->registry?->getImportValidator($field->uitypeName);

        return $registeredValidator !== null
            ? $registeredValidator->validateAndNormalize($stringVal, $field)
            : $this->dispatchBuiltInValidation($stringVal, $field);
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function dispatchBuiltInValidation(string $stringVal, FieldMetadata $field): array
    {
        return match (UiTypeId::tryFromSlugOrCode($field->uitypeName)) {
            UiTypeId::EmailInput                             => $this->validateEmail($stringVal, $field),
            UiTypeId::PhoneInput                             => $this->validatePhone($stringVal, $field),
            UiTypeId::UrlInput                               => $this->validateUrl($stringVal, $field),
            UiTypeId::IntegerNumber, UiTypeId::UserReference => $this->validateInteger($stringVal, $field),
            UiTypeId::BigIntNumber                           => $this->validateBigInteger($stringVal, $field),
            UiTypeId::CurrencyAmount, UiTypeId::DecimalNumber => $this->validateDecimal($stringVal, $field),
            UiTypeId::DatePicker                             => $this->dateNormalizer->validateDate($stringVal, $field),
            UiTypeId::DateTimePicker                         =>
                $this->dateNormalizer->validateDateTime($stringVal, $field),
            UiTypeId::BooleanToggle                          => $this->validateBoolean($stringVal, $field),
            UiTypeId::SingleSelect                           => $this->validatePicklist($stringVal, $field),
            UiTypeId::MultiSelect                            => $this->validateMultiPicklist($stringVal, $field),
            default                                          => $this->validateString($stringVal, $field),
        };
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateEmail(string $value, FieldMetadata $field): array
    {
        $error = $this->resolveEmailError($value, $field);
        if ($error !== null) {
            return ['valid' => false, 'value' => null, 'error' => $error];
        }

        $sanitized = (string) filter_var($value, FILTER_SANITIZE_EMAIL);

        return ['valid' => true, 'value' => strtolower($sanitized), 'error' => null];
    }

    private function resolveEmailError(string $value, FieldMetadata $field): ?string
    {
        if (str_contains($value, "\r") || str_contains($value, "\n")) {
            return 'Email contains invalid newline characters.';
        }
        if (mb_strlen($value) > self::DEFAULT_STRING_MAX_LENGTH) {
            return "Email address in '{$field->label}' exceeds 255 characters limit.";
        }
        $sanitized = filter_var($value, FILTER_SANITIZE_EMAIL);

        return ($sanitized === false || !filter_var($sanitized, FILTER_VALIDATE_EMAIL))
            ? "Invalid email format in '{$field->label}'."
            : null;
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validatePhone(string $value, FieldMetadata $field): array
    {
        if (preg_match('/[a-zA-Z<>{}]/', $value) === 1) {
            $err = "Phone number in '{$field->label}' contains invalid characters.";

            return ['valid' => false, 'value' => null, 'error' => $err];
        }
        $sanitized = preg_replace('/[^\d+]/', '', $value);
        if ($sanitized === null || strlen($sanitized) < 4 || strlen($sanitized) > 20) {
            $err = "Phone number in '{$field->label}' must contain between 4 and 20 digits.";

            return ['valid' => false, 'value' => null, 'error' => $err];
        }

        $normalized = PhoneNumberParserService::normalizeForStorage($value, null);

        return ['valid' => true, 'value' => $normalized !== '' ? $normalized : $sanitized, 'error' => null];
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateUrl(string $value, FieldMetadata $field): array
    {
        $lower = strtolower($value);
        if (
            str_starts_with($lower, 'javascript:')
            || str_starts_with($lower, 'data:')
            || str_starts_with($lower, 'vbscript:')
            || str_starts_with($lower, 'file:')
        ) {
            $err = "Dangerous URL scheme detected in '{$field->label}'.";

            return ['valid' => false, 'value' => null, 'error' => $err];
        }

        if (preg_match('/^https?:\/\//i', $value) === 1) {
            $schemeSep = (int) strpos($value, '://');
            $url = strtolower(substr($value, 0, $schemeSep)) . substr($value, $schemeSep);
        } else {
            $url = self::HTTPS_SCHEME . $value;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return ['valid' => false, 'value' => null, 'error' => "Invalid URL format in '{$field->label}'."];
        }

        return ['valid' => true, 'value' => $url, 'error' => null];
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateInteger(string $value, FieldMetadata $field): array
    {
        $cleaned = str_replace([' ', self::NBSP, '_'], '', $value);
        if (preg_match('/^-?[1-9]\d{0,2}(?:,\d{3})+$/', $cleaned) === 1) {
            $cleaned = str_replace(',', '', $cleaned);
        }

        $error = $this->resolveIntegerError($cleaned, $field);

        return $error !== null
            ? ['valid' => false, 'value' => null, 'error' => $error]
            : ['valid' => true, 'value' => (int) $cleaned, 'error' => null];
    }

    private function resolveIntegerError(string $cleaned, FieldMetadata $field): ?string
    {
        if (preg_match('/^-?\d+$/', $cleaned) !== 1) {
            return "'{$field->label}' must be an integer number.";
        }

        $intVal = (int) $cleaned;
        if (strlen(ltrim($cleaned, '-')) > 10 || $intVal > self::INT32_MAX || $intVal < self::INT32_MIN) {
            return "Integer in '{$field->label}' exceeds 32-bit numeric limits.";
        }

        return null;
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateBigInteger(string $value, FieldMetadata $field): array
    {
        $cleaned = str_replace([' ', self::NBSP, '_'], '', $value);
        if (preg_match('/^-?[1-9]\d{0,2}(?:,\d{3})+$/', $cleaned) === 1) {
            $cleaned = str_replace(',', '', $cleaned);
        }

        $error = $this->resolveBigIntegerError($cleaned, $field);
        if ($error !== null) {
            return ['valid' => false, 'value' => null, 'error' => $error];
        }

        $digits = ltrim(ltrim($cleaned, '-'), '0');
        $sign = str_starts_with($cleaned, '-') && $digits !== '' ? '-' : '';

        return ['valid' => true, 'value' => $sign . ($digits !== '' ? $digits : '0'), 'error' => null];
    }

    private function resolveBigIntegerError(string $cleaned, FieldMetadata $field): ?string
    {
        if (preg_match('/^-?\d+$/', $cleaned) !== 1) {
            return "'{$field->label}' must be an integer number.";
        }

        $digits = ltrim(ltrim($cleaned, '-'), '0');
        $limit = str_starts_with($cleaned, '-') ? self::INT64_MIN_DIGITS : self::INT64_MAX_DIGITS;
        $exceeds = strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, $limit) > 0);

        return $exceeds ? "Integer in '{$field->label}' exceeds 64-bit numeric limits." : null;
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateDecimal(string $value, FieldMetadata $field): array
    {
        $stripped = (string) preg_replace(
            '/(?:^\s*(?:[A-Z]{3}|\p{Sc})\s*|\s*(?:[A-Z]{3}|\p{Sc}|z\x{0142})\s*$)/u',
            '',
            $value
        );
        $clean = str_replace([' ', self::NBSP, '%'], '', $stripped);

        if (preg_match('/^-?\d{1,3}(\.\d{3})+,\d+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } elseif (preg_match('/^-?\d{1,3}(,\d{3})+\.\d+$/', $clean) === 1) {
            $clean = str_replace(',', '', $clean);
        } else {
            $clean = str_replace(',', '.', $clean);
        }

        if (!is_numeric($clean)) {
            return ['valid' => false, 'value' => null, 'error' => "'{$field->label}' must be a valid number."];
        }

        return ['valid' => true, 'value' => $clean, 'error' => null];
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateBoolean(string $value, FieldMetadata $field): array
    {
        $lower = mb_strtolower(trim($value));
        $truthy = ['1', 'true', 't', 'yes', 'y', 'tak', 'on', 'active', 'prawda', "w\u{0142}\u{0105}czone"];
        if (in_array($lower, $truthy, true)) {
            return ['valid' => true, 'value' => 1, 'error' => null];
        }

        $falsy = ['0', 'false', 'f', 'no', 'n', 'nie', 'off', 'inactive', "fa\u{0142}sz", "wy\u{0142}\u{0105}czone"];
        if (in_array($lower, $falsy, true)) {
            return ['valid' => true, 'value' => 0, 'error' => null];
        }

        return [
            'valid' => false,
            'value' => null,
            'error' => "Invalid boolean value '{$value}' in '{$field->label}'. Expected: yes/no, 1/0, true/false.",
        ];
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validatePicklist(string $value, FieldMetadata $field): array
    {
        $options = $field->filterOptions;
        if (empty($options)) {
            return ['valid' => true, 'value' => $value, 'error' => null];
        }

        $matchedKey = $this->resolvePicklistKey($value, $options);
        if ($matchedKey !== null) {
            return ['valid' => true, 'value' => $matchedKey, 'error' => null];
        }

        return [
            'valid' => false,
            'value' => null,
            'error' => "Value '{$value}' is not a valid picklist option for '{$field->label}'.",
        ];
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateMultiPicklist(string $value, FieldMetadata $field): array
    {
        $tokens = $this->parseMultiPicklistTokens($value);
        if ($tokens === []) {
            return $field->isMandatory
                ? ['valid' => false, 'value' => null, 'error' => "Field '{$field->label}' is mandatory."]
                : ['valid' => true, 'value' => '[]', 'error' => null];
        }

        $resolved = $field->filterOptions === [] ? $tokens : [];
        foreach ($field->filterOptions === [] ? [] : $tokens as $token) {
            $matchedKey = $this->resolvePicklistKey($token, $field->filterOptions);
            if ($matchedKey === null) {
                return [
                    'valid' => false,
                    'value' => null,
                    'error' => "Value '{$token}' is not a valid picklist option for '{$field->label}'.",
                ];
            }
            if (!in_array($matchedKey, $resolved, true)) {
                $resolved[] = $matchedKey;
            }
        }

        return ['valid' => true, 'value' => (string) json_encode($resolved, JSON_UNESCAPED_UNICODE), 'error' => null];
    }

    /** @return list<string> */
    private function parseMultiPicklistTokens(string $value): array
    {
        $trimmed = trim($value);
        $decoded = (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))
            ? json_decode($trimmed, true)
            : null;
        $rawItems = is_array($decoded) ? $decoded : explode(',', str_replace(';', ',', $trimmed));
        $tokens = [];
        foreach ($rawItems as $item) {
            $clean = is_scalar($item) ? trim((string) $item) : '';
            if ($clean !== '' && !in_array($clean, $tokens, true)) {
                $tokens[] = $clean;
            }
        }

        return $tokens;
    }

    /**
     * @param array<int|string, mixed> $options
     */
    private function resolvePicklistKey(string $value, array $options): ?string
    {
        if (array_key_exists($value, $options)) {
            return $value;
        }

        $lowerInput = mb_strtolower($value);
        foreach ($options as $key => $label) {
            if (mb_strtolower((string) $label) === $lowerInput || mb_strtolower((string) $key) === $lowerInput) {
                return (string) $key;
            }
        }

        return null;
    }

    /** @return array{valid: bool, value: mixed, error: string|null} */
    private function validateString(string $value, FieldMetadata $field): array
    {
        $clean = strip_tags($value);
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean);

        $fallbackMax = $field->uitypeName === 'text_area'
            ? self::DEFAULT_TEXT_MAX_LENGTH
            : self::DEFAULT_STRING_MAX_LENGTH;
        $maxLen = (int) ($field->validationRules['max'] ?? ($field->validationRules['max_length'] ?? $fallbackMax));

        $actualLen = mb_strlen($clean);
        if ($actualLen > $maxLen) {
            $err = sprintf(
                "Value in '%s' exceeds maximum length (%d chars, max is %d).",
                $field->label, $actualLen, $maxLen
            );

            return ['valid' => false, 'value' => null, 'error' => $err];
        }

        return ['valid' => true, 'value' => $clean, 'error' => null];
    }

    /** @return array{0: ?string, 1: string} */
    private function applyFieldPattern(string $value, FieldMetadata $field): array
    {
        if ($this->patternEvaluator === null || $field->inputPattern === null || $field->inputPattern === '') {
            return [null, $value];
        }
        $res = $this->patternEvaluator->evaluateToTuple($field->inputPattern, $value, [], $field->label);

        return $res['valid'] ? [null, $res['value']] : [$res['error'] ?? 'Invalid format.', $value];
    }
}
