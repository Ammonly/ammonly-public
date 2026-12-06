<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopComplaintTicketSyncService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\ShopTransactionalMailerService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Customer\Domain\Exception\ShopAftersalesException;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopComplaintRepository;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Service managing customer warranty and statutory defect complaints (RMA),
 * bridged directly with CRM/Helpdesk Tickets (#50 / #2050).
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopComplaintService
{
    public const array ALLOWED_SOLUTIONS = ['repair', 'replacement', 'price_reduction', 'refund'];

    private ShopComplaintTicketSyncService $ticketSync;
    private SqlShopComplaintRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?ShopComplaintTicketSyncService $ticketSync = null,
        ?ShopSyncOutboxService $outboxService = null,
        ?string $tablePrefix = null,
        ?SqlShopComplaintRepository $repository = null
    ) {
        $this->ticketSync = $ticketSync ?? new ShopComplaintTicketSyncService($pdo, null, null, $outboxService);
        $this->repository = $repository ?? new SqlShopComplaintRepository($pdo, $tablePrefix);
    }

    /**
     * Files a new product defect complaint (RMA) with anti-IDOR verification and syncs to Tickets (#50/#2050).
     *
     * @param list<array{order_item_id: int, quantity: int, serial_number?: string|null}> $items
     * @return array{id: int, rma_number: string, complaint_number: string, crm_ticket_id: ?int}
     */
    public function createComplaint(
        int $orderId, int $customerId, array $items, string $defectDescription, string $preferredSolution = 'repair'
    ): array {
        $cleanDesc = trim($defectDescription);
        if ($cleanDesc === '' || mb_strlen($cleanDesc) < 10) {
            throw new InvalidArgumentException('Defect description must be at least 10 characters long.');
        }
        $solution = in_array($preferredSolution, self::ALLOWED_SOLUTIONS, true) ? $preferredSolution : 'repair';
        if ($items === []) {
            throw new InvalidArgumentException('Please select the product for complaint.');
        }

        $orderRow = $this->repository->findCustomerOrder($orderId, $customerId);
        if ($orderRow === null) {
            throw new ShopAftersalesException('Order not found or insufficient permissions to file a complaint.');
        }
        $ordStatus = strtolower(trim((string) ($orderRow['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($orderRow['payment_status'] ?? '')));
        if ($ordStatus === 'cancelled' || ($payStatus !== '' && $payStatus !== 'paid')) {
            throw new ShopAftersalesException('Only paid, non-cancelled orders are eligible for RMA complaints.');
        }

        $contact = $this->repository->resolveCustomerContact($customerId);
        $rmaNumber = $this->generateRmaNumber();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $complaintId = $this->repository->insertComplaintHeader(
                $rmaNumber, $orderId, $customerId, $cleanDesc, $solution, $contact, $now
            );
            $persistedItems = $this->repository->insertComplaintItems($complaintId, $orderId, $items);
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $crmTicketId = $this->ticketSync->syncComplaintToTickets([
            'complaint_id' => $complaintId, 'rma_number' => $rmaNumber, 'order_id' => $orderId,
            'order_number' => (string) ($orderRow['order_number'] ?? ('#' . $orderId)),
            'customer_id' => $customerId, 'contact_person' => $contact['person'],
            'contact_email' => $contact['email'], 'contact_phone' => $contact['phone'],
            'preferred_solution' => $solution, 'defect_description' => $cleanDesc, 'items' => $persistedItems,
        ]);
        if ($contact['email'] !== '') {
            (new ShopTransactionalMailerService($this->pdo))->sendTemplate(
                'SHOP_RMA_SUBMITTED',
                $contact['email'],
                $contact['person'],
                ['complaint_number' => $rmaNumber, 'ticket_no' => (string) ($crmTicketId ?? $complaintId)]
            );
        }

        return [
            'id' => $complaintId, 'rma_number' => $rmaNumber,
            'complaint_number' => $rmaNumber, 'crm_ticket_id' => $crmTicketId,
        ];
    }

    /**
     * Lists all complaints filed by a specific customer, enriched with live Ticket status.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerComplaints(int $customerId): array
    {
        return $this->ticketSync->enrichComplaintRowsBatch(
            $this->repository->fetchCustomerComplaintRows($customerId)
        );
    }

    /**
     * Resolves complaint details with items and live Ticket status (anti-IDOR guarded).
     *
     * @return array<string, mixed>|null
     */
    public function getComplaintDetails(int $complaintId, int $customerId): ?array
    {
        $header = $this->repository->fetchCustomerComplaintHeader($complaintId, $customerId);
        if ($header === null) {
            return null;
        }

        $normalized = $this->ticketSync->enrichComplaintRowFromTickets($header);
        $normalized['items'] = $this->repository->fetchComplaintItems($complaintId);

        return $normalized;
    }

    private function generateRmaNumber(): string
    {
        $pfx = SqlShopCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'complaints');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }
}
