<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Inquiries\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Portal\Inquiries\Application\DTO\CmsContactInquiryDto;
use App\Core\Portal\Inquiries\Application\DTO\CmsProductQuestionDto;
use App\Core\Portal\Inquiries\Domain\Exception\CmsChatException;
use App\Core\Portal\Inquiries\Domain\Repository\CmsProductChatRepositoryInterface;
use App\Core\Portal\Inquiries\Infrastructure\Repository\SqlTierProductChatRepository;
use App\Core\Portal\Account\Application\Service\CmsGuestCustomerProvisioner;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Service managing product inquiry threads, guest identity provisioning, outbox sync queuing, and public Q&A.
 *
 * @package App\Core\Portal\Inquiries\Application\Service
 */
final readonly class CmsProductChatService
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string ENTITY_INQUIRY = 'cms_inquiry';
    private CmsProductChatRepositoryInterface $repository;
    private SqlTierProductChatRepository $sqlRepository;

    public function __construct(
        private PDO $pdo,
        ?CmsProductChatRepositoryInterface $repository = null,
        private ?CmsGuestCustomerProvisioner $guestProvisioner = null,
        private ?CmsSyncOutboxService $outboxService = null,
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
        $sqlRepo = $repository instanceof SqlTierProductChatRepository
            ? $repository
            : new SqlTierProductChatRepository($this->pdo);
        $this->sqlRepository = $sqlRepo;
        $this->repository = $repository ?? $sqlRepo;
    }

    /**
     * Creates a structured product inquiry from PDP or plugin blocks, provisions unverified guest accounts,
     * sends activation instructions, and queues immediate transactional outbox synchronization (`0s`).
     *
     * @return array{chat_id: int, inquiry_number: string, thread_token: string, message_id: int}
     * @throws InvalidArgumentException
     */
    public function createProductInquiry(
        int $productId,
        CmsProductQuestionDto $dto,
        ?int $customerId = null,
        string $locale = 'pl',
        string $ipAddress = '',
        string $userAgent = '',
        ?string $requestHost = null
    ): array {
        if ($dto->isHoneypotTriggered()) {
            throw new InvalidArgumentException('Invalid submission detected.');
        }

        $productName = $this->resolveActiveProductName($productId);
        $resolvedSubject = $dto->subject !== ''
            ? mb_substr($dto->subject, 0, 255)
            : 'Product inquiry: ' . mb_substr($productName, 0, 200);

        return $this->persistProductThread($productId, $dto, $resolvedSubject, $customerId, [
            'locale' => $locale,
            'ip'     => $ipAddress,
            'ua'     => $userAgent,
            'host'   => $requestHost,
        ]);
    }

    /**
     * Starts a product inquiry chat thread using legacy positional parameters.
     *
     * @return array{chat_id: int, thread_token: string, message_id: int, inquiry_number: string}
     * @throws InvalidArgumentException
     */
    public function startThread(
        int $productId,
        string $email,
        string $name,
        string $message,
        ?int $customerId = null,
        ?string $subject = null
    ): array {
        $dto = CmsProductQuestionDto::fromArray([
            'email' => $email, 'name' => $name, 'message' => $message,
            'subject' => (string) ($subject ?? ''), 'privacy_accepted' => true,
        ]);
        if ($dto->email === '' || !filter_var($dto->email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please provide a valid contact email address.');
        }
        if ($dto->fullName() === '' || mb_strlen($dto->fullName()) < 2) {
            throw new InvalidArgumentException('First name must be at least 2 characters long.');
        }
        if ($dto->message === '' || mb_strlen($dto->message) < 5) {
            throw new InvalidArgumentException('Message must be at least 5 characters long.');
        }
        $resolvedSubject = $dto->subject !== ''
            ? mb_substr($dto->subject, 0, 255)
            : 'Product inquiry: ' . mb_substr($this->resolveActiveProductName($productId), 0, 200);

        return $this->persistProductThread($productId, $dto, $resolvedSubject, $customerId);
    }

    /**
     * @param array{locale?: string, ip?: string, ua?: string, host?: ?string} $ctx
     * @return array{chat_id: int, inquiry_number: string, thread_token: string, message_id: int}
     */
    private function persistProductThread(
        int $productId,
        CmsProductQuestionDto $dto,
        string $subject,
        ?int $customerId,
        array $ctx = []
    ): array {
        $locale = (string) ($ctx['locale'] ?? 'pl');
        $isOnDemand = ($this->residencyPolicy ?? new TierResidencyPolicy($this->pdo))
            ->isOnDemandTier(ActiveTierContext::tier(), $this->pdo);
        $skipGuestAccount = $customerId === null && $isOnDemand;
        $provisioned = $skipGuestAccount ? null : $this->guestProvisioner?->resolveOrProvisionForInquiry(
            $dto->email,
            $dto->firstName,
            $dto->lastName,
            $dto->phone,
            $customerId,
            $locale
        );
        $identity = $provisioned ?? [
            'customer_id'            => $customerId,
            'email'                  => $dto->email,
            'first_name'             => $dto->firstName,
            'last_name'              => $dto->lastName,
            'full_name'              => $dto->fullName() !== '' ? $dto->fullName() : $dto->email,
            'phone'                  => $dto->phone !== '' ? $dto->phone : null,
            'should_send_activation' => false,
            'guest_customer'         => null,
        ];
        $persisted = $this->repository->createThreadWithInitialMessage(
            bin2hex(random_bytes(24)),
            $productId,
            array_merge($identity, [
                'name'                 => $identity['full_name'],
                'variant_id'           => $dto->variantId,
                'source'               => $dto->source,
                'is_ephemeral'         => $skipGuestAccount ? 1 : 0,
                'ephemeral_expires_at' => $skipGuestAccount ? gmdate(self::DATETIME_FORMAT, time() + 900) : null,
            ]),
            $subject,
            $dto->message,
            (new DateTimeImmutable())->format(self::DATETIME_FORMAT)
        );
        $inqNo = (string) ($persisted['inquiry_number'] ?? $this->formatInquiryNumber($persisted['chat_id']));
        $this->guestProvisioner?->notifyGuestActivationIfNeeded(
            $identity['guest_customer'],
            (bool) ($identity['should_send_activation'] ?? false),
            $inqNo,
            (string) ($ctx['ip'] ?? ''),
            (string) ($ctx['ua'] ?? ''),
            $locale,
            $ctx['host'] ?? null
        );
        $this->outboxService?->enqueueImmediateSync(self::ENTITY_INQUIRY, $persisted['chat_id'], 'create');

        return [
            'chat_id'        => $persisted['chat_id'],
            'inquiry_number' => $inqNo,
            'thread_token'   => $persisted['thread_token'],
            'message_id'     => $persisted['message_id'],
        ];
    }

    /**
     * Appends a customer message to an existing inquiry thread guarded by thread token and product scope.
     *
     * @return array{message_id: int, created_at: string}
     * @throws InvalidArgumentException|CmsChatException
     */
    public function addCustomerMessage(string $threadToken, string $message, int $productId = 0): array
    {
        $cleanMessage = trim($message);
        if ($cleanMessage === '' || mb_strlen($cleanMessage) < 2) {
            throw new InvalidArgumentException('Message content cannot be empty.');
        }
        if (mb_strlen($cleanMessage) > 4000) {
            throw new InvalidArgumentException('Message content must not exceed 4000 characters.');
        }

        $chatRow = $this->sqlRepository->findActiveChatByToken($threadToken, $productId);
        if ($chatRow === null) {
            throw new CmsChatException('Conversation thread not found or invalid token.');
        }
        if (strtolower((string) ($chatRow['status'] ?? '')) === 'closed') {
            throw new CmsChatException('Conversation thread is closed.');
        }

        $chatId = (int) $chatRow['id'];
        $senderName = (string) $chatRow['customer_name'];
        $senderUserId = $chatRow['customer_id'] !== null ? (int) $chatRow['customer_id'] : null;
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $messageId = $this->sqlRepository->appendCustomerMessageTransactionally(
            $chatId,
            $senderName,
            $senderUserId,
            $cleanMessage,
            $now
        );

        $this->outboxService?->enqueueImmediateSync(self::ENTITY_INQUIRY, $chatId, 'update');

        return [
            'message_id' => $messageId,
            'created_at' => $now,
        ];
    }

    /**
     * Submits a general storefront contact inquiry (not tied to a single product, `product_id = NULL`).
     *
     * @return array{chat_id: int, thread_token: string, message_id: int, ticket_ref: string}
     * @throws InvalidArgumentException
     */
    public function submitGeneralInquiry(CmsContactInquiryDto $dto, ?int $customerId = null): array
    {
        $cleanEmail = strtolower(trim($dto->email));
        if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please provide a valid email address.');
        }
        $cleanName = trim($dto->name);
        if (mb_strlen($cleanName) < 2) {
            throw new InvalidArgumentException('Name must contain at least 2 characters.');
        }
        $cleanMessage = trim($dto->message);
        if (mb_strlen($cleanMessage) < 10) {
            throw new InvalidArgumentException('Message must contain at least 10 characters.');
        }
        if (!$dto->privacyAccepted) {
            throw new InvalidArgumentException('You must accept the Privacy Policy to submit an inquiry.');
        }

        $baseSubject = trim($dto->subject) !== '' ? trim($dto->subject) : 'General Storefront Inquiry';
        if ($dto->orderNumber !== null && $dto->orderNumber !== '') {
            $baseSubject = '[' . $dto->orderNumber . '] ' . $baseSubject;
        }
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $isGuestOnDemand = $customerId === null
            && ($this->residencyPolicy ?? new TierResidencyPolicy($this->pdo))
                ->isOnDemandTier(ActiveTierContext::tier(), $this->pdo);
        $parts = explode(' ', preg_replace('/\s+/', ' ', $cleanName) ?? $cleanName, 2);
        $persisted = $this->repository->createThreadWithInitialMessage(
            threadToken: bin2hex(random_bytes(24)),
            productId: null,
            sender: [
                'customer_id'          => $customerId,
                'email'                => $cleanEmail,
                'name'                 => $cleanName,
                'first_name'           => $parts[0],
                'last_name'            => trim($parts[1] ?? ''),
                'source'               => 'shop_contact',
                'is_ephemeral'         => $isGuestOnDemand ? 1 : 0,
                'ephemeral_expires_at' => $isGuestOnDemand ? gmdate(self::DATETIME_FORMAT, time() + 900) : null,
            ],
            subject: mb_substr($baseSubject, 0, 255),
            message: $cleanMessage,
            timestamp: $now
        );

        $this->outboxService?->enqueueImmediateSync(self::ENTITY_INQUIRY, $persisted['chat_id'], 'create');

        return [
            'chat_id'      => $persisted['chat_id'],
            'thread_token' => $persisted['thread_token'],
            'message_id'   => $persisted['message_id'],
            'ticket_ref'   => (string) ($persisted['inquiry_number']
                ?? $this->formatInquiryNumber($persisted['chat_id'])),
        ];
    }

    private function formatInquiryNumber(int $chatId): string
    {
        return \App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierCheckoutLogisticsRepository
            ::formatExistingDocumentNumber($this->pdo, 'inquiries', $chatId);
    }

    /**
     * Resolves all messages in a specific inquiry thread.
     *
     * @return array{chat: array<string, mixed>, messages: list<array<string, mixed>>}|null
     */
    public function getThreadMessages(string $threadToken, int $productId = 0): ?array
    {
        return $this->sqlRepository->findThreadWithMessages($threadToken, $productId);
    }

    /**
     * Resolves public Q&A knowledge base entries for a product (threads marked as public FAQ).
     *
     * @return list<array{question: string, answer: string, author_name: string, answered_at: string}>
     */
    public function getPublicProductFaq(int $productId, int $limit = 10): array
    {
        return $this->sqlRepository->fetchPublicProductFaq($productId, $limit);
    }

    private function resolveActiveProductName(int $productId): string
    {
        $name = $this->sqlRepository->resolveActiveProductName($productId);
        if ($name === null) {
            throw new InvalidArgumentException('The selected product does not exist.');
        }

        return $name;
    }
}
