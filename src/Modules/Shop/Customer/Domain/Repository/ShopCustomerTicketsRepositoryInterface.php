<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for Tier 4 (`s_*`) unified customer tickets, returns, RMA claims, and comments.
 *
 * @package App\Modules\Shop\Customer\Domain\Repository
 */
interface ShopCustomerTicketsRepositoryInterface
{
    /**
     * @param array{
     *     customer_id: int,
     *     email: string,
     *     shop_company_id: ?int,
     *     crm_company_id: ?int,
     *     category?: ?string,
     *     status?: ?string
     * } $scope
     * @return list<array<string, mixed>>
     */
    public function listCustomerTickets(array $scope, int $limit = 50, int $offset = 0): array;

    /**
     * @param array{customer_id: int, email: string, shop_company_id: ?int, crm_company_id: ?int} $scope
     * @return array{total: int, open: int, returns: int, complaints: int}
     */
    public function summarizeCustomerTickets(array $scope): array;

    /**
     * @param array{customer_id: int, email: string, shop_company_id: ?int, crm_company_id: ?int} $scope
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
     * Resolves verified B2B `[shop_company_id, crm_company_id]` pair for the customer.
     *
     * @return array{0: ?int, 1: ?int}
     */
    public function resolveVerifiedCompanyPair(int $customerId): array;

    /**
     * Verifies and returns minimal order metadata when owned by the customer, or null on BOLA mismatch.
     *
     * @return array{id: int, crm_order_id: ?int, order_number: string}|null
     */
    public function findOwnedOrderSummary(int $customerId, ?int $shopCompanyId, int $orderId): ?array;

    /**
     * Verifies and returns minimal SLA contract metadata when owned by the verified B2B company.
     *
     * @return array{id: int, crm_contract_id: ?int, contract_no: string}|null
     */
    public function findOwnedContractSummary(?int $shopCompanyId, ?int $crmCompanyId, int $contractId): ?array;

    /**
     * Verifies and returns minimal sold item metadata when owned by the customer/company.
     *
     * @return array{id: int, crm_sold_item_id: ?int, sold_item_name: string}|null
     */
    public function findOwnedSoldItemSummary(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId,
        int $soldItemId
    ): ?array;

    /**
     * Returns lightweight owned orders, contracts, and sold items for the ticket creation dropdowns.
     *
     * @return array{
     *     orders: list<array<string, mixed>>,
     *     contracts: list<array<string, mixed>>,
     *     sold_items: list<array<string, mixed>>
     * }
     */
    public function loadCreationFormRelationOptions(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId
    ): array;
}
