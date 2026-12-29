<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use DateTimeImmutable;

/**
 * Validates temporal Date and DateTime UiType field values.
 *
 * Handles: date_picker (4001), datetime_picker (4002).
 * Enforces ISO 8601 calendar correctness (leap years, month ranges) and valid time syntax.
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class DateTimeUiTypeValidator
{
    /** @var list<string> Supported ISO/SQL date-time formats. */
    private const array SUPPORTED_DATETIME_FORMATS = [
        'Y-m-d H:i:s',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i',
        'Y-m-d H:i',
    ];

    /**
     * Validates temporal field value.
     *
     * @param FieldMetadata $field Field definition.
     * @param mixed         $value Value to validate.
     * @return string|null Error message or null if valid.
     */
    public function validate(FieldMetadata $field, mixed $value): ?string
    {
        return match (UiTypeId::tryFromSlugOrCode($field->uitypeName)) {
            UiTypeId::DatePicker     => $this->validateDate($field, $value),
            UiTypeId::DateTimePicker => $this->validateDateTime($field, $value),
            default => null,
        };
    }

    private function validateDate(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = is_scalar($value) ? trim((string) $value) : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $stringVal, $matches)) {
            return sprintf('Field "%s" must be a valid date formatted as YYYY-MM-DD.', $field->label);
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (!checkdate($month, $day, $year)) {
            return sprintf('Field "%s" contains a nonexistent calendar date.', $field->label);
        }

        return null;
    }

    private function validateDateTime(FieldMetadata $field, mixed $value): ?string
    {
        $trimmed = is_scalar($value) ? trim((string) $value) : '';

        foreach (self::SUPPORTED_DATETIME_FORMATS as $format) {
            if ($this->matchesExactDateTimeFormat($trimmed, $format)) {
                return null;
            }
        }

        return sprintf('Field "%s" must be a valid date & time (YYYY-MM-DD HH:MM:SS).', $field->label);
    }

    private function matchesExactDateTimeFormat(string $trimmed, string $format): bool
    {
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $trimmed);
        if ($dt === false) {
            return false;
        }

        $errors = DateTimeImmutable::getLastErrors();
        $noErrors = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);

        return $noErrors && $dt->format($format) === $trimmed;
    }
}
