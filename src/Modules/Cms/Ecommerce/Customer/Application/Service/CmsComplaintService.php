<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsComplaintTicketSyncService;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTransactionalMailerService;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use App\Modules\Cms\Ecommerce\Customer\Domain\Exception\CmsAftersalesException;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsComplaintRepository;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Service managing customer warranty and statutory defect complaints (RMA),
 * bridged directly with CRM/Helpdesk Tickets (#50 / #2050).
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsComplaintService
{
    public const array ALLOWED_SOLUTIONS = ['repair', 'replacement', 'price_reduction', 'refund'];

    private CmsComplaintTicketSyncService $ticketSync;
    private SqlCmsComplaintRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?CmsComplaintTicketSyncService $ticketSync = null,
        ?CmsSyncOutboxService $outboxService = null,
        ?string $tablePrefix = null,
        ?SqlCmsComplaintRepository $repository = null
    ) {
        $this->ticketSync = $ticketSync ?? new CmsComplaintTicketSyncService($pdo, null, null, $outboxService);
        $this->repository = $repository ?? new SqlCmsComplaintRepository($pdo, $tablePrefix);
    }

    /**
     * Files a new product defect complaint (RMA) with anti-IDOR verification and syncs to Tickets (#50/#2050).
     *
     * @param list<array{order_item_id: int, quantity: int, serial_number?: string|null}> $items
     * @return array{id: int, rma_number: string, complaint_number: string, ticket_id: ?int}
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
            throw new CmsAftersalesException('Order not found or insufficient permissions to file a complaint.');
        }
        $ordStatus = strtolower(trim((string) ($orderRow['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($orderRow['payment_status'] ?? '')));
        if ($ordStatus === 'cancelled' || ($payStatus !== '' && $payStatus !== 'paid')) {
            throw new CmsAftersalesException('Only paid, non-cancelled orders are eligible for RMA complaints.');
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

        $ticketId = $this->ticketSync->syncComplaintToTickets([
            'complaint_id' => $complaintId, 'rma_number' => $rmaNumber, 'order_id' => $orderId,
            'order_number' => (string) ($orderRow['order_number'] ?? ('#' . $orderId)),
            'customer_id' => $customerId, 'contact_person' => $contact['person'],
            'contact_email' => $contact['email'], 'contact_phone' => $contact['phone'],
            'preferred_solution' => $solution, 'defect_description' => $cleanDesc, 'items' => $persistedItems,
        ]);
        if ($contact['email'] !== '') {
            (new CmsTransactionalMailerService($this->pdo))->sendTemplate(
                'CMS_RMA_SUBMITTED',
                $contact['email'],
                $contact['person'],
                ['complaint_number' => $rmaNumber, 'ticket_no' => (string) ($ticketId ?? $complaintId)]
            );
        }

        return [
            'id' => $complaintId, 'rma_number' => $rmaNumber,
            'complaint_number' => $rmaNumber, 'ticket_id' => $ticketId,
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
        $pfx = SqlCmsCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'complaints');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }
}
