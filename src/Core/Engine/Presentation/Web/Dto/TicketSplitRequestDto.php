<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /htmx/engine/{module}/{id}/split`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class TicketSplitRequestDto
{
    private const array BOOLEAN_FLAG_VALUES = [0, 1, '0', '1', true, false, ''];

    public function __construct(
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $subject = null,
        #[Length(max: 65535, skipOnEmpty: true)]
        public ?string $description = null,
        #[Data('ticket_type')]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $ticketType = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $priority = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $category = null,
        #[Data('email_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $emailId = null,
        #[Data('comment_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $commentId = null,
        #[Data('move_source')]
        #[In(self::BOOLEAN_FLAG_VALUES, strict: true, skipOnEmpty: new WhenNull())]
        public int|string|bool|null $moveSource = null,
        #[Data('is_sync_enabled')]
        #[In(self::BOOLEAN_FLAG_VALUES, strict: true, skipOnEmpty: new WhenNull())]
        public int|string|bool|null $isSyncEnabled = null,
    ) {
    }

    /**
     * Converts validated DTO fields into the payload array expected by `TicketSplitApplicationService`.
     *
     * @return array<string, mixed>
     */
    public function toPayloadArray(): array
    {
        $strings = [
            'subject'     => $this->subject,
            'description' => $this->description,
            'ticket_type' => $this->ticketType,
            'priority'    => $this->priority,
            'category'    => $this->category,
        ];
        $payload = array_filter($strings, static fn(?string $val): bool => $val !== null && $val !== '');

        if ($this->emailId !== null && $this->emailId !== '') {
            $payload['email_id'] = (int) $this->emailId;
        }
        if ($this->commentId !== null && $this->commentId !== '') {
            $payload['comment_id'] = (int) $this->commentId;
        }
        if ($this->moveSource !== null && $this->moveSource !== '') {
            $payload['move_source'] = self::toBoolFlag($this->moveSource);
        }
        if ($this->isSyncEnabled !== null && $this->isSyncEnabled !== '') {
            $payload['is_sync_enabled'] = self::toBoolFlag($this->isSyncEnabled) ? 1 : 0;
        }

        return $payload;
    }

    private static function toBoolFlag(int|string|bool $val): bool
    {
        return is_bool($val) ? $val : (int) $val === 1;
    }
}
