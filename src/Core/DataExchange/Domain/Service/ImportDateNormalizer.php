<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use DateTimeImmutable;
use Exception;

/**
 * Strict calendar date and datetime normalizer preventing silent PHP date rollover (e.g. 2026-02-31).
 *
 * @package App\Core\DataExchange\Domain\Service
 */
final readonly class ImportDateNormalizer
{
    private const string DEFAULT_DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var list<string> */
    private const array DATE_FORMATS = ['Y-m-d', 'd.m.Y', 'd/m/Y', 'Y/m/d', 'd-m-Y', 'm/d/Y'];

    /** @var list<string> */
    private const array DATETIME_FORMATS = [
        self::DEFAULT_DATETIME_FORMAT,
        'Y-m-d H:i',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i',
        'd.m.Y H:i',
        'd.m.Y H:i:s',
        'd/m/Y H:i',
        'd/m/Y H:i:s',
    ];

    /**
     * Validates a date string or Excel serial date and normalizes to ISO-8601 `Y-m-d`.
     *
     * @return array{valid: bool, value: string|null, error: string|null}
     */
    public function validateDate(string $value, FieldMetadata $field): array
    {
        $normalized = $this->parseNormalizedDate($value);
        if ($normalized !== null) {
            return ['valid' => true, 'value' => $normalized, 'error' => null];
        }

        return ['valid' => false, 'value' => null, 'error' => "Invalid date format in '{$field->label}'."];
    }

    /**
     * Validates a datetime string with strict calendar verification and normalizes to `Y-m-d H:i:s`.
     *
     * @return array{valid: bool, value: string|null, error: string|null}
     */
    public function validateDateTime(string $value, FieldMetadata $field): array
    {
        $parsed = $this->parseStrictFormats($value, self::DATETIME_FORMATS)
            ?? $this->parseStrictFallback($value);
        if ($parsed !== null) {
            return ['valid' => true, 'value' => $parsed->format(self::DEFAULT_DATETIME_FORMAT), 'error' => null];
        }

        return ['valid' => false, 'value' => null, 'error' => "Invalid datetime format in '{$field->label}'."];
    }

    private function parseNormalizedDate(string $value): ?string
    {
        $excelDate = $this->parseExcelSerialDate($value);
        if ($excelDate !== null) {
            return $excelDate;
        }

        $parsed = $this->parseStrictFormats($value, self::DATE_FORMATS)
            ?? $this->parseStrictFallback($value);

        return $parsed?->format('Y-m-d');
    }

    private function parseExcelSerialDate(string $value): ?string
    {
        if (is_numeric($value) && (float) $value > 1000 && (float) $value < 100000) {
            $days = (int) floor((float) $value);

            return (new DateTimeImmutable('1899-12-30'))->modify("+{$days} days")->format('Y-m-d');
        }

        return null;
    }

    /**
     * @param list<string> $formats
     */
    private function parseStrictFormats(string $value, array $formats): ?DateTimeImmutable
    {
        foreach ($formats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $value);
            if ($dt !== false && !$this->hasDateTimeLastErrors() && $dt->format($fmt) === $value) {
                return $dt;
            }
        }

        return null;
    }

    private function parseStrictFallback(string $value): ?DateTimeImmutable
    {
        $parsed = date_parse($value);
        $isValidParts = $parsed['error_count'] === 0
            && $parsed['warning_count'] === 0
            && is_int($parsed['year'])
            && is_int($parsed['month'])
            && is_int($parsed['day'])
            && checkdate($parsed['month'], $parsed['day'], $parsed['year']);
        if (!$isValidParts) {
            return null;
        }

        try {
            $dt = new DateTimeImmutable($value);

            return $this->hasDateTimeLastErrors() ? null : $dt;
        } catch (Exception $e) {
            error_log('[ImportDateNormalizer] Fallback date parse failed: ' . $e->getMessage());

            return null;
        }
    }

    private function hasDateTimeLastErrors(): bool
    {
        $errors = DateTimeImmutable::getLastErrors();

        return is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
    }
}
