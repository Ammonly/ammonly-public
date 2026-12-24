<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Chat\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Chat\Infrastructure\Repository\SqlShopCustomerInquiriesRepository;
use App\Modules\Shop\Chat\Infrastructure\Repository\SqlShopProductChatRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use Yiisoft\Session\SessionInterface;

/**
 * Customer Portal query and reply service for Shop inquiry threads (`s_mod_product_chats_records`).
 *
 * Strictly enforces BOLA ownership via authenticated `customer_id` and `OnDemandVaultReadService`
 * session lease membership when operating on an `On-Demand` tier.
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
        ?SqlShopCustomerInquiriesRepository $inquiryRepository = null,
        private ?OnDemandVaultReadService $vaultReadService = null,
        private ?SessionInterface $session = null,
    ) {
        $this->chatRepository = $chatRepository ?? new SqlShopProductChatRepository($this->pdo);
        $this->inquiryRepository = $inquiryRepository ?? new SqlShopCustomerInquiriesRepository($this->pdo);
    }

    public function countCustomerInquiries(int $customerId): int
    {
        if ($this->isOnDemandActive()) {
            return count($this->getCustomerInquiries($customerId, 100, 0));
        }

        return $this->inquiryRepository->countCustomerInquiries($customerId);
    }

    /**
     * @return array{total: int, open: int, answered: int, closed: int}
     */
    public function getCustomerInquiriesSummary(int $customerId): array
    {
        $summary = ['total' => 0, 'open' => 0, 'answered' => 0, 'closed' => 0];
        if ($this->isOnDemandActive()) {
            foreach ($this->getCustomerInquiries($customerId, 100, 0) as $row) {
                $st = strtolower((string) ($row['status'] ?? 'open'));
                $summary['total']++;
                if ($st === 'answered') {
                    $summary['answered']++;
                } elseif ($st === 'closed') {
                    $summary['closed']++;
                } else {
                    $summary['open']++;
                }
            }

            return $summary;
        }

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
     * @return list<array<string, mixed>>
     */
    public function getCustomerInquiries(int $customerId, int $limit = 50, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);
        $lease = $this->isOnDemandActive() ? $this->resolveReadyCustomerLease($customerId) : null;
        if ($this->isOnDemandActive() && $lease === null) {
            return [];
        }

        $rows = $this->inquiryRepository->fetchCustomerInquiries($customerId, $safeLimit, $safeOffset);
        if ($lease !== null && $this->vaultReadService !== null) {
            $rows = $this->vaultReadService->filterLeasedRecords($lease, 'product_chats', $rows);
        }

        foreach ($rows as $idx => $row) {
            $id = (int) ($row['id'] ?? 0);
            if (empty($row['inquiry_number']) && $id > 0) {
                $rows[$idx]['inquiry_number'] = $this->formatInquiryNumber($id);
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCustomerInquiryDetail(int $customerId, int $inquiryId): ?array
    {
        if ($this->isOnDemandActive()) {
            $lease = $this->resolveReadyCustomerLease($customerId);
            if (
                $lease === null
                || $this->vaultReadService === null
                || !$this->vaultReadService->isRecordLeased($lease, 'product_chats', $inquiryId)
            ) {
                return null;
            }
        }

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

        $resolvedSender = trim($senderName) ?: (trim((string) ($inquiry['customer_name'] ?? 'Customer')) ?: 'Customer');
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $messageId = $this->chatRepository->insertCustomerMessageRow(
                $inquiryId,
                $resolvedSender,
                $customerId,
                $cleanMsg,
                $now
            );
            $this->inquiryRepository->updateThreadStatusAndActivity($customerId, $inquiryId, 'open', $now);
            $this->enqueueOutboxReply($inquiryId, $inquiry, $resolvedSender, $cleanMsg);
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (PDOException | InvalidArgumentException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'message_id'      => $messageId,
            'status'          => 'open',
            'last_message_at' => $now,
        ];
    }

    /** @param array<string, mixed> $inquiry */
    private function enqueueOutboxReply(
        int $inquiryId,
        array $inquiry,
        string $senderName,
        string $message,
    ): void {
        $outboxTable = AppTier::shop()->coreTable('sync_outbox');
        if (!$this->inquiryRepository->tableExists($outboxTable)) {
            return;
        }
        if ($this->isOnDemandActive()) {
            (new SqlCoreSyncOutboxRepository($this->pdo, AppTier::shop()))->enqueue(
                'inquiry_reply_submission',
                $inquiryId,
                'create',
                [
                    'crm_inquiry_id'  => (int) ($inquiry['crm_inquiry_id'] ?? 0),
                    'shop_inquiry_id' => $inquiryId,
                    'sender_name'     => $senderName,
                    'message'         => $message,
                ]
            );

            return;
        }
        $this->outboxService?->enqueueImmediateSync(self::ENTITY_INQUIRY, $inquiryId, 'update');
    }

    private function isOnDemandActive(): bool
    {
        return $this->vaultReadService !== null && $this->vaultReadService->isOnDemandActive(AppTier::shop());
    }

    private function resolveReadyCustomerLease(int $customerId): ?OnDemandLeaseContext
    {
        if ($this->vaultReadService === null || $customerId <= 0) {
            return null;
        }
        $state = $this->vaultReadService->inspectSessionHydration(AppTier::shop(), $this->session, $customerId);

        return ($state['allowed'] && $state['lease'] instanceof OnDemandLeaseContext) ? $state['lease'] : null;
    }

    private function formatInquiryNumber(int $id): string
    {
        $pfx = \App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository
            ::resolveDocumentPrefix($this->pdo, 'inquiries');

        return $pfx . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }
}
