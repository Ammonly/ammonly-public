<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/engine/calendar/{id}/complete-and-followup`.
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class CompleteCalendarFollowupRequestDto
{
    public function __construct(
        #[Trim]
        #[Length(max: 4000)]
        #[Data('outcome_note')]
        public string $outcomeNote = '',
        #[Integer(min: 0, max: 365)]
        #[Data('followup_offset_days')]
        public int $followupOffsetDays = 0,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(
            pattern: '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/',
            skipOnEmpty: true,
            message: 'Invalid followup_start_date format.'
        )]
        #[Data('followup_start_date')]
        public string $followupStartDate = '',
        #[Trim]
        #[Length(max: 255, skipOnEmpty: true)]
        #[Data('followup_subject')]
        public string $followupSubject = '',
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Data('followup_type')]
        public string $followupType = '',
    ) {
    }

    public function requestsFollowup(): bool
    {
        return $this->followupOffsetDays > 0 || $this->followupStartDate !== '';
    }

    public function hasValidFollowupDate(): bool
    {
        if ($this->followupStartDate === '') {
            return true;
        }
        $hasValidParts = preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $this->followupStartDate, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if (!$hasValidParts) {
            return false;
        }

        $isValid = false;
        try {
            $parsed = new DateTimeImmutable($this->followupStartDate, new DateTimeZone('UTC'));
            $isValid = $parsed->format('Y') !== '';
        } catch (Exception $e) {
            error_log('[CompleteCalendarFollowupRequestDto] Invalid followup date: ' . $e->getMessage());
        }

        return $isValid;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'outcome_note'         => $this->outcomeNote,
            'followup_offset_days' => $this->followupOffsetDays,
            'followup_start_date'  => $this->followupStartDate,
            'followup_subject'     => $this->followupSubject,
            'followup_type'        => $this->followupType,
        ];
    }
}
