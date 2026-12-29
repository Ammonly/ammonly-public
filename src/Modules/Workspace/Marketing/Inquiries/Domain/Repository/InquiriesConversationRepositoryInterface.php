<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for CRM Inquiry conversation messages and FAQ metadata.
 */
interface InquiriesConversationRepositoryInterface
{
    /**
     * Fetches the chronological message thread for an inquiry.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getThread(int $inquiryId): array;

    /**
     * Fetches core header attributes of an inquiry record.
     *
     * @return array<string, mixed>|null
     */
    public function findInquiryHeader(int $inquiryId): ?array;

    /**
     * Appends a message to the inquiry conversation thread and updates header status/timestamps.
     *
     * @param array{is_internal?: bool, sync_uuid?: ?string, mark_public_faq?: ?bool} $options
     */
    public function appendMessage(
        int $inquiryId,
        string $senderType,
        string $senderName,
        ?int $senderUserId,
        string $message,
        array $options = []
    ): int;

    /**
     * Updates the FAQ visibility flag and optional public answer for an inquiry.
     */
    public function toggleFaq(
        int $inquiryId,
        bool $isPublicFaq,
        ?string $publicAnswer = null,
        ?int $sourceMessageId = null
    ): bool;
}
