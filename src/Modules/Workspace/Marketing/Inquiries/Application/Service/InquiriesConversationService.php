<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesFaqToggleDto;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesReplyRequestDto;
use App\Modules\Workspace\Marketing\Inquiries\Domain\Repository\InquiriesConversationRepositoryInterface;

/**
 * Coordinates authorized Inquiry thread loading, agent replies, FAQ toggles, and Shop sync.
 */
final readonly class InquiriesConversationService implements InquiriesConversationServiceInterface
{
    public function __construct(
        private InquiriesConversationRepositoryInterface $conversationRepo,
        private UniversalCrudServiceInterface $crudService,
        private ?PermissionGuard $permissionGuard = null,
        private ?InquirySyncNotifierInterface $syncNotifier = null,
    ) {
    }

    public function getConversationViewModel(int $inquiryId, PermissionContext $context): array
    {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired('inquiries');
        }

        $inquiry = $this->crudService->read('inquiries', $inquiryId, $context);
        if ($inquiry === []) {
            throw RecordNotFoundException::forId('inquiries', $inquiryId);
        }

        $header = $this->conversationRepo->findInquiryHeader($inquiryId);
        $mergedInquiry = $header !== null ? array_merge($inquiry, $header) : $inquiry;
        $messages = $this->conversationRepo->getThread($inquiryId);

        return [
            'record_id' => $inquiryId,
            'inquiry' => $mergedInquiry,
            'messages' => $messages,
            'can_reply' => $this->canEditInquiry($mergedInquiry, $context),
        ];
    }

    public function postReply(int $inquiryId, InquiriesReplyRequestDto $dto, PermissionContext $context): array
    {
        $inquiry = $this->assertWritableInquiry($inquiryId, $context);
        $senderName = trim($context->getRealUserName());
        if ($senderName === '') {
            $senderName = 'Agent #' . max(1, $context->actorUserId);
        }

        $messageId = $this->conversationRepo->appendMessage(
            inquiryId: $inquiryId,
            senderType: 'agent',
            senderName: $senderName,
            senderUserId: $context->getAuditActorUserId(),
            message: $dto->message,
            options: [
                'is_internal'     => $dto->isInternal,
                'sync_uuid'       => null,
                'mark_public_faq' => (!$dto->isInternal && $dto->isPublicFaq) ? true : null,
            ]
        );

        if (!$dto->isInternal && $messageId > 0) {
            $this->syncNotifier?->notifyInquiryUpdated($inquiryId, $messageId);
        }

        return $this->buildViewModelFromRecord($inquiryId, $inquiry, $context);
    }

    public function toggleFaq(int $inquiryId, InquiriesFaqToggleDto $dto, PermissionContext $context): array
    {
        $this->assertWritableInquiry($inquiryId, $context);
        $this->conversationRepo->toggleFaq(
            inquiryId: $inquiryId,
            isPublicFaq: $dto->isPublicFaq,
            publicAnswer: $dto->publicAnswer !== '' ? $dto->publicAnswer : null,
            sourceMessageId: $dto->messageId
        );

        $this->syncNotifier?->notifyInquiryUpdated($inquiryId, $dto->messageId);

        return $this->getConversationViewModel($inquiryId, $context);
    }

    /** @return array<string, mixed> */
    private function assertWritableInquiry(int $inquiryId, PermissionContext $context): array
    {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired('inquiries');
        }

        $inquiry = $this->crudService->read('inquiries', $inquiryId, $context);
        if ($inquiry === []) {
            throw RecordNotFoundException::forId('inquiries', $inquiryId);
        }

        if (!$this->canEditInquiry($inquiry, $context)) {
            throw PermissionDeniedException::superuserRequired('inquiries');
        }

        return $inquiry;
    }

    /** @param array<string, mixed> $inquiry */
    private function canEditInquiry(array $inquiry, PermissionContext $context): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($context, 'edit', 'inquiries')
            && $this->permissionGuard->canRecord($context, $inquiry, 'edit');
    }

    /**
     * @param array<string, mixed> $inquiry
     * @return array{
     *     record_id: int,
     *     inquiry: array<string, mixed>,
     *     messages: array<int, array<string, mixed>>,
     *     can_reply: bool
     * }
     */
    private function buildViewModelFromRecord(int $inquiryId, array $inquiry, PermissionContext $context): array
    {
        $header = $this->conversationRepo->findInquiryHeader($inquiryId);
        $mergedInquiry = $header !== null ? array_merge($inquiry, $header) : $inquiry;

        return [
            'record_id' => $inquiryId,
            'inquiry' => $mergedInquiry,
            'messages' => $this->conversationRepo->getThread($inquiryId),
            'can_reply' => $this->canEditInquiry($mergedInquiry, $context),
        ];
    }
}
