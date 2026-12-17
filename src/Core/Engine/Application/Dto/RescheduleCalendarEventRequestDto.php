<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/calendar/{id}/reschedule`.
 */
final readonly class RescheduleCalendarEventRequestDto
{
    public const string DATETIME_PATTERN =
        '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 10, max: 64)]
        #[Regex(pattern: self::DATETIME_PATTERN, message: 'Invalid start_date format.')]
        #[Data('start_date')]
        public string $startDate = '',
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: self::DATETIME_PATTERN, message: 'Invalid end_date format.', skipOnEmpty: true)]
        #[Data('end_date')]
        public string $endDate = '',
        #[Trim]
        #[Length(max: 2000, skipOnEmpty: true)]
        #[Data('reason_note')]
        public string $reasonNote = '',
    ) {
    }

    public function hasValidDateBounds(): bool
    {
        $utc = new DateTimeZone('UTC');
        $start = $this->parseStrictDate($this->startDate, $utc);
        if ($start === null) {
            return false;
        }
        if ($this->endDate === '') {
            return true;
        }
        $end = $this->parseStrictDate($this->endDate, $utc);

        return $end !== null && $end >= $start;
    }

    private function parseStrictDate(string $raw, DateTimeZone $utc): ?DateTimeImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $ts = strtotime($raw);

        return $ts !== false ? (new DateTimeImmutable('@' . $ts))->setTimezone($utc) : null;
    }
}
