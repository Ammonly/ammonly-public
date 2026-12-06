<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Chat\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Chat\Infrastructure\Repository\SqlShopCustomerInquiriesRepository;
use App\Modules\Shop\Chat\Infrastructure\Repository\SqlShopProductChatRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Customer Portal query and reply service for Shop inquiry threads (`s_mod_product_chats_records`).
 * Strictly enforces BOLA ownership via authenticated `customer_id`.
 *
 * @package App\Modules\Shop\Chat\Application\Service
 */
final readonly class ShopCustomerInquiriesService
{
    private const string ENTITY_INQUIRY = 'shop_inquiry';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private SqlShopProductChatRepository $chatRepository;
    private SqlShopCustomerInquiriesRepository $inquiryRepository;

    public function __construct(
        private PDO $pdo,
        private ?ShopSyncOutboxService $outboxService = null,
        ?SqlShopProductChatRepository $chatRepository = null,
        ?SqlShopCustomerInquiriesRepository $inquiryRepository = null
    ) {
        $this->chatRepository = $chatRepository ?? new SqlShopProductChatRepository($this->pdo);
        $this->inquiryRepository = $inquiryRepository ?? new SqlShopCustomerInquiriesRepository($this->pdo);
    }

    /**
     * Counts all active inquiries belonging to `$customerId`.
     */
    public function countCustomerInquiries(int $customerId): int
    {
        return $this->inquiryRepository->countCustomerInquiries($customerId);
    }

    /**
     * Returns summary counters (`total`, `open`, `answered`, `closed`) for Customer Portal UI.
     *
     * @return array{total: int, open: int, answered: int, closed: int}
     */
    public function getCustomerInquiriesSummary(int $customerId): array
    {
        $summary = ['total' => 0, 'open' => 0, 'answered' => 0, 'closed' => 0];
        foreach ($this->inquiryRepository->fetchCustomerStatusCounts($customerId) as $row) {
            $status = strtolower((string) ($row['status'] ?? 'open'));
            $count = (int) ($row['cnt'] ?? 0);
            $summary['total'] += $count;
            if ($status === 'answered') {
                $summary['answered'] += $count;
            } elseif ($status === 'closed') {
                $summary['closed'] += $count;
            } else {
                $summary['open'] += $count;
            }
        }

        return $summary;
    }

    /**
     * Lists BOLA-scoped inquiries for an authenticated customer, enriched with product & message metadata.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerInquiries(int $customerId, int $limit = 50, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);
        $rows = $this->inquiryRepository->fetchCustomerInquiries($customerId, $safeLimit, $safeOffset);

        foreach ($rows as $idx => $row) {
            $id = (int) ($row['id'] ?? 0);
            if (empty($row['inquiry_number']) && $id > 0) {
                $rows[$idx]['inquiry_number'] = $this->formatInquiryNumber($id);
            }
        }

        return $rows;
    }

    /**
     * Loads single inquiry detail + chronological message history strictly scoped to `$customerId`.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerInquiryDetail(int $customerId, int $inquiryId): ?array
    {
        $row = $this->inquiryRepository->fetchCustomerInquiryDetail($customerId, $inquiryId);
        if ($row === null) {
            return null;
        }

        if (empty($row['inquiry_number'])) {
            $row['inquiry_number'] = $this->formatInquiryNumber((int) ($row['id'] ?? 0));
        }

        return $row;
    }

    /**
     * Appends a customer reply inside their owned inquiry thread and queues immediate outbox sync (`0s`).
     *
     * @return array{message_id: int, status: string, last_message_at: string}
     * @throws InvalidArgumentException
     */
    public function replyToCustomerInquiry(
        int $customerId,
        int $inquiryId,
        string $message,
        string $senderName = ''
    ): array {
        $inquiry = $this->getCustomerInquiryDetail($customerId, $inquiryId);
        if ($inquiry === null) {
            throw new InvalidArgumentException('Inquiry thread was not found.');
        }

        if (strtolower((string) ($inquiry['status'] ?? 'open')) === 'closed') {
            throw new InvalidArgumentException('Closed inquiries cannot receive new replies.');
        }

        $cleanMsg = trim($message);
        $len = mb_strlen($cleanMsg);
        if ($len < 2 || $len > 4000) {
            throw new InvalidArgumentException('Reply message must be between 2 and 4000 characters.');
        }

        $resolvedSender = trim($senderName);
        if ($resolvedSender === '') {
            $resolvedSender = trim((string) ($inquiry['customer_name'] ?? 'Customer'));
        }
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $nextStatus = 'open';

        $this->pdo->beginTransaction();
        try {
            $messageId = $this->chatRepository->insertCustomerMessageRow(
                $inquiryId,
                $resolvedSender !== '' ? $resolvedSender : 'Customer',
                $customerId,
                $cleanMsg,
                $now
            );

            $this->inquiryRepository->updateThreadStatusAndActivity($customerId, $inquiryId, $nextStatus, $now);
            $this->enqueueOutboxIfPresent($inquiryId);
            $this->pdo->commit();
        } catch (PDOException | InvalidArgumentException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'message_id'      => $messageId,
            'status'          => $nextStatus,
            'last_message_at' => $now,
        ];
    }

    private function enqueueOutboxIfPresent(int $inquiryId): void
    {
        $shopCoreSyncOutboxTable = AppTier::shop()->coreTable('sync_outbox');
        if ($this->outboxService === null || !$this->inquiryRepository->tableExists($shopCoreSyncOutboxTable)) {
            return;
        }

        $this->outboxService->enqueueImmediateSync(self::ENTITY_INQUIRY, $inquiryId, 'update');
    }

    private function formatInquiryNumber(int $id): string
    {
        $pfx = \App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository
            ::resolveDocumentPrefix($this->pdo, 'inquiries');

        return $pfx . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }
}
