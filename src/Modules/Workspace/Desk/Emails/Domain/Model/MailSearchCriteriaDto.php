<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Search and Filtering Criteria Data Transfer Object.
 *
 * Encapsulates multi-criteria RFC 3501 search tokens, flag filters, date/size bounds,
 * sorting preferences, and list vs conversation thread display mode.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailSearchCriteriaDto
{
    public function __construct(
        public string $folder = 'INBOX',
        public ?string $query = null,
        public ?string $from = null,
        public ?string $subject = null,
        public bool $isUnreadOnly = false,
        public bool $isFlaggedOnly = false,
        public bool $hasAttachmentsOnly = false,
        public string $sortField = 'date',
        public string $sortDirection = 'desc',
        public ?string $sinceDate = null,
        public ?string $to = null,
        public ?string $cc = null,
        public ?string $body = null,
        public ?string $beforeDate = null,
        public ?int $minSizeKb = null,
        public ?int $maxSizeKb = null,
        public bool $isAnsweredOnly = false,
        public string $listMode = 'list',
    ) {
    }

    /**
     * Indicates whether any advanced search criterion is active.
     */
    public function hasAdvancedFilters(): bool
    {
        $textCriteria = [
            $this->from,
            $this->to,
            $this->cc,
            $this->subject,
            $this->body,
            $this->sinceDate,
            $this->beforeDate,
        ];
        foreach ($textCriteria as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return ($this->minSizeKb ?? 0) > 0
            || ($this->maxSizeKb ?? 0) > 0
            || $this->isAnsweredOnly;
    }
}
