<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Event Recurrence UiType Transformer.
 *
 * Handles UiType: event_recurrence.
 * Strictly validates RFC 5545 iCalendar RRULE allowlisted parameters and rejects CR/LF injection.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class EventRecurrenceTransformer implements UiTypeTransformerInterface
{
    /** Supported frequencies in RFC 5545. */
    public const array VALID_FREQUENCIES = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    private const int MAX_RULE_LENGTH = 512;
    private const string BYDAY_PATTERN = '/^(?:(?:-?[1-5])?(?:MO|TU|WE|TH|FR|SA|SU))'
        . '(?:,(?:-?[1-5])?(?:MO|TU|WE|TH|FR|SA|SU))*$/D';
    private const string BYMONTHDAY_PATTERN = '/^-?(?:[12]\d|3[01]|[1-9])(?:,-?(?:[12]\d|3[01]|[1-9]))*$/D';
    private const string BYMONTH_PATTERN = '/^(?:1[0-2]|[1-9])(?:,(?:1[0-2]|[1-9]))*$/D';
    private const string WKST_PATTERN = '/^(?:MO|TU|WE|TH|FR|SA|SU)$/D';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'event_recurrence';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        return trim((string) $rawValue);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        $rule = ($inputValue === null || $inputValue === '') ? '' : trim((string) $inputValue);
        if (
            $rule === ''
            || strlen($rule) > self::MAX_RULE_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $rule) === 1
        ) {
            return null;
        }

        $upper = strtoupper($rule);

        return ($upper !== 'NONE' && $this->isValidRrule($upper)) ? $upper : null;
    }

    private function isValidRrule(string $upperRule): bool
    {
        $seenKeys = [];
        foreach (explode(';', $upperRule) as $segment) {
            $pair = explode('=', $segment, 2);
            if (count($pair) !== 2) {
                return false;
            }
            [$key, $val] = $pair;
            if ($key === '' || $val === '' || isset($seenKeys[$key]) || !$this->isValidPart($key, $val)) {
                return false;
            }
            $seenKeys[$key] = true;
        }

        return isset($seenKeys['FREQ']);
    }

    private function isValidPart(string $key, string $val): bool
    {
        return match ($key) {
            'FREQ'       => in_array($val, self::VALID_FREQUENCIES, true),
            'INTERVAL'   => preg_match('/^[1-9]\d{0,3}$/D', $val) === 1,
            'COUNT'      => preg_match('/^[1-9]\d{0,4}$/D', $val) === 1,
            'UNTIL'      => preg_match('/^\d{8}(?:T\d{6}Z?)?$/D', $val) === 1,
            'BYDAY'      => preg_match(self::BYDAY_PATTERN, $val) === 1,
            'BYMONTHDAY' => preg_match(self::BYMONTHDAY_PATTERN, $val) === 1,
            'BYMONTH'    => preg_match(self::BYMONTH_PATTERN, $val) === 1,
            'BYSETPOS'   => $this->isValidSignedRangeList($val, 1, 366),
            'BYYEARDAY'  => $this->isValidSignedRangeList($val, 1, 366),
            'BYWEEKNO'   => $this->isValidSignedRangeList($val, 1, 53),
            'BYHOUR'     => $this->isValidUnsignedRangeList($val, 0, 23),
            'BYMINUTE'   => $this->isValidUnsignedRangeList($val, 0, 59),
            'BYSECOND'   => $this->isValidUnsignedRangeList($val, 0, 59),
            'WKST'       => preg_match(self::WKST_PATTERN, $val) === 1,
            default      => false,
        };
    }

    private function isValidSignedRangeList(string $val, int $minAbs, int $maxAbs): bool
    {
        foreach (explode(',', $val) as $item) {
            if (preg_match('/^-?[1-9]\d{0,2}$/D', $item) !== 1) {
                return false;
            }
            $abs = abs((int) $item);
            if ($abs < $minAbs || $abs > $maxAbs) {
                return false;
            }
        }

        return true;
    }

    private function isValidUnsignedRangeList(string $val, int $min, int $max): bool
    {
        foreach (explode(',', $val) as $item) {
            if (preg_match('/^\d{1,2}$/D', $item) !== 1) {
                return false;
            }
            $num = (int) $item;
            if ($num < $min || $num > $max) {
                return false;
            }
        }

        return true;
    }
}
