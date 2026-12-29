<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesFaqToggleDto;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesReplyRequestDto;

/**
 * Application contract for CRM Inquiry conversation thread, replies, and FAQ toggles.
 */
interface InquiriesConversationServiceInterface
{
    /**
     * Loads conversation thread view-model with CBAC/BOLA enforcement.
     *
     * @return array{
     *     record_id: int,
     *     inquiry: array<string, mixed>,
     *     messages: array<int, array<string, mixed>>,
     *     can_reply: bool
     * }
     */
    public function getConversationViewModel(int $inquiryId, PermissionContext $context): array;

    /**
     * Appends an operator reply or internal note and notifies Shop sync when public.
     *
     * @return array{
     *     record_id: int,
     *     inquiry: array<string, mixed>,
     *     messages: array<int, array<string, mixed>>,
     *     can_reply: bool
     * }
     */
    public function postReply(int $inquiryId, InquiriesReplyRequestDto $dto, PermissionContext $context): array;

    /**
     * Toggles public FAQ visibility on an Inquiry and notifies Shop sync.
     *
     * @return array{
     *     record_id: int,
     *     inquiry: array<string, mixed>,
     *     messages: array<int, array<string, mixed>>,
     *     can_reply: bool
     * }
     */
    public function toggleFaq(int $inquiryId, InquiriesFaqToggleDto $dto, PermissionContext $context): array;
}
