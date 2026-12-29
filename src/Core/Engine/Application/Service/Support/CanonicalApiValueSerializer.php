<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Policy\SecretUiTypePolicy;

/**
 * Request-scoped flag and canonical value serializer aligning REST API read payloads with OpenAPI 3.1 types.
 */
final class CanonicalApiValueSerializer
{
    public const string SECRET_MASK = '••••••••';

    private static bool $active = false;

    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * Executes `$callback` with canonical REST API serialization enabled (restored in `finally`).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        $prev = self::$active;
        self::$active = true;
        try {
            return $callback();
        } finally {
            self::$active = $prev;
        }
    }

    public static function maskSecretValue(mixed $value, ?string $candidateDisplay = null): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return '';
        }

        return ($candidateDisplay !== null && str_starts_with($candidateDisplay, '••••'))
            ? $candidateDisplay
            : self::SECRET_MASK;
    }

    public static function normalize(mixed $value, FieldMetadata $field, ?string $maskedDisplay = null): mixed
    {
        if (SecretUiTypePolicy::isSecretField($field)) {
            return self::maskSecretValue($value, $maskedDisplay);
        }

        $uiType = UiTypeId::tryFromSlugOrCode($field->uitypeName);
        $isStructured = $uiType !== null && $uiType->isStructuredJson();
        $isInt = in_array($uiType, [
            UiTypeId::IntegerNumber,
            UiTypeId::BigIntNumber,
            UiTypeId::SpecialAccess,
            UiTypeId::StarRating,
        ], true);
        $isRelation = !$isStructured && !$isInt
            && ($field->hasRelation() || ($uiType !== null && $uiType->isForeignKeyRelation()));
        $isFloat = $uiType === UiTypeId::DecimalNumber || $uiType === UiTypeId::CurrencyAmount;
        $isBool = $uiType !== null && $uiType->isBoolean();
        $isDate = $uiType === UiTypeId::DatePicker;
        $isDateTime = $uiType === UiTypeId::DateTimePicker || $uiType === UiTypeId::SlaCountdownBadge;
        $isTyped = $isStructured || $isInt || $isRelation || $isFloat || $isBool || $isDate || $isDateTime;

        if ($value === null || ($isTyped && is_string($value) && trim($value) === '')) {
            return null;
        }

        return match (true) {
            $isStructured => self::toStructured($value),
            $isInt        => is_numeric($value) ? (int) $value : null,
            $isRelation   => self::toRelationKey($value),
            $isFloat      => self::toFloat($value),
            $isBool       => self::toBool($value),
            $isDate       => self::toIsoDate($value),
            $isDateTime   => self::toIsoDateTime($value),
            default       => $value,
        };
    }

    private static function toRelationKey(mixed $value): int|string|null
    {
        if (is_int($value) || is_float($value)) {
            return (int) $value;
        }
        $trimmed = is_scalar($value) ? trim((string) $value) : '';
        if ($trimmed === '') {
            return null;
        }

        return preg_match('/^-?\d+$/', $trimmed) === 1 ? (int) $trimmed : $trimmed;
    }

    private static function toFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $clean = rtrim(str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], trim((string) $value)), '%');
        $clean = trim($clean);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    private static function toIsoDate(mixed $value): ?string
    {
        $raw = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[0] : null;
        }
        $ts = strtotime($raw);

        return $ts !== false ? gmdate('Y-m-d', $ts) : null;
    }

    public static function toIsoDateTime(mixed $value): ?string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?)?$/', $raw, $m) === 1) {
            return self::formatNaiveSqlDateTime($m);
        }
        $ts = strtotime($raw);

        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    /** @param array<int, string> $m */
    private static function formatNaiveSqlDateTime(array $m): ?string
    {
        $validDate = checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        [$h, $i, $s] = [(int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];

        return ($validDate && $h <= 23 && $i <= 59 && $s <= 59)
            ? sprintf('%s-%s-%sT%02d:%02d:%02dZ', $m[1], $m[2], $m[3], $h, $i, $s)
            : null;
    }

    private static function toStructured(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        $trimmed = trim($value);
        if ($trimmed !== '' && json_validate($trimmed)) {
            return json_decode($trimmed, true);
        }

        return array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn(string $s) => $s !== ''));
    }
}
