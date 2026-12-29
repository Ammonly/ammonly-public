<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for Tier 3 (`t3_*`) unified customer tickets, returns, RMA claims, and comments.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Domain\Repository
 */
interface CmsCustomerTicketsRepositoryInterface
{
    /**
     * @param array{
     *     customer_id: int,
     *     email: string,
     *     company_id: ?int,
     *     category?: ?string,
     *     status?: ?string
     * } $scope
     * @return list<array<string, mixed>>
     */
    public function listCustomerTickets(array $scope, int $limit = 50, int $offset = 0): array;

    /**
     * @param array{customer_id: int, email: string, company_id: ?int} $scope
     * @return array{total: int, open: int, returns: int, complaints: int}
     */
    public function summarizeCustomerTickets(array $scope): array;

    /**
     * @param array{customer_id: int, email: string, company_id: ?int} $scope
     * @return array<string, mixed>|null
     */
    public function findCustomerTicketById(array $scope, int $ticketId): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function findTicketComments(int $ticketId): array;

    /**
     * @param array<string, mixed> $payload
     * @return array{id: int, ticket_no: string}
     */
    public function createTicket(array $payload): array;

    /**
     * @param array<string, mixed> $payload
     */
    public function addCustomerComment(int $ticketId, array $payload): int;

    /**
     * Resolves verified B2B `company_id` for the customer.
     */
    public function resolveVerifiedCompanyId(int $customerId): ?int;

    /**
     * Verifies and returns minimal order metadata when owned by the customer, or null on BOLA mismatch.
     *
     * @return array{id: int, order_number: string}|null
     */
    public function findOwnedOrderSummary(int $customerId, ?int $companyId, int $orderId): ?array;

    /**
     * Verifies and returns minimal SLA contract metadata when owned by the verified B2B company.
     *
     * @return array{id: int, contract_no: string}|null
     */
    public function findOwnedContractSummary(?int $companyId, int $contractId): ?array;

    /**
     * Verifies and returns minimal sold item metadata when owned by the customer/company.
     *
     * @return array{id: int, sold_item_name: string}|null
     */
    public function findOwnedSoldItemSummary(int $customerId, ?int $companyId, int $soldItemId): ?array;

    /**
     * Returns lightweight owned orders, contracts, and sold items for the ticket creation dropdowns.
     *
     * @return array{
     *     orders: list<array<string, mixed>>,
     *     contracts: list<array<string, mixed>>,
     *     sold_items: list<array<string, mixed>>
     * }
     */
    public function loadCreationFormRelationOptions(int $customerId, ?int $companyId): array;
}
