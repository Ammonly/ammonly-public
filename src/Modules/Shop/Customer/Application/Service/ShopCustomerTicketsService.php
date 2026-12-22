<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerTicketCreateDto;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerRepositoryInterface;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerTicketsRepositoryInterface;
use App\Shared\Domain\Validation\IbanValidator;
use Closure;
use InvalidArgumentException;

/**
 * Orchestrates unified customer ticket submission (including returns & RMA complaints),
 * BOLA-scoped browsing, conversation replies, and immediate CRM synchronization.
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopCustomerTicketsService
{
    /**
     * @param ?Closure(string, int): bool $immediateSyncTrigger
     */
    public function __construct(
        private ShopCustomerTicketsRepositoryInterface $ticketsRepository,
        private ShopCustomerRepositoryInterface $customerRepository,
        private ?ShopSyncOutboxService $outboxService = null,
        private ?Closure $immediateSyncTrigger = null
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTicketsForCustomer(
        int $customerId,
        ?string $category = null,
        ?string $status = null,
        int $limit = 50,
        int $offset = 0
    ): array {
        $scope = $this->buildCustomerScope($customerId);
        $scope['category'] = $category;
        $scope['status'] = $status;

        return $this->ticketsRepository->listCustomerTickets($scope, $limit, $offset);
    }

    /**
     * @return array{total: int, open: int, returns: int, complaints: int}
     */
    public function summarizeTicketsForCustomer(int $customerId): array
    {
        return $this->ticketsRepository->summarizeCustomerTickets($this->buildCustomerScope($customerId));
    }

    public function countOpenTicketsForCustomer(int $customerId): int
    {
        return $this->summarizeTicketsForCustomer($customerId)['open'];
    }

    /**
     * @return array{ticket: array<string, mixed>, comments: list<array<string, mixed>>}|null
     */
    public function getTicketDetailWithThread(int $customerId, int $ticketId): ?array
    {
        $ticket = $this->ticketsRepository->findCustomerTicketById($this->buildCustomerScope($customerId), $ticketId);
        if ($ticket === null) {
            return null;
        }

        return [
            'ticket'   => $ticket,
            'comments' => $this->ticketsRepository->findTicketComments($ticketId),
        ];
    }

    /**
     * @return array{
     *     orders: list<array<string, mixed>>,
     *     contracts: list<array<string, mixed>>,
     *     sold_items: list<array<string, mixed>>
     * }
     */
    public function getCreationFormRelationOptions(int $customerId): array
    {
        [$shopCompanyId, $crmCompanyId] = $this->ticketsRepository->resolveVerifiedCompanyPair($customerId);

        return $this->ticketsRepository->loadCreationFormRelationOptions($customerId, $shopCompanyId, $crmCompanyId);
    }

    /**
     * @return array{id: int, ticket_no: string}
     */
    public function submitTicket(int $customerId, ShopCustomerTicketCreateDto $dto): array
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            throw new InvalidArgumentException('Customer account not found.');
        }
        [$shopCompanyId, $crmCompanyId] = $this->ticketsRepository->resolveVerifiedCompanyPair($customerId);
        $relations = $this->validateAndResolveLinkedEntities($customerId, $shopCompanyId, $crmCompanyId, $dto);
        $cleanRes = $dto->preferredResolution !== null ? strtolower(trim($dto->preferredResolution)) : '';
        $countryContext = ($dto->countryCode !== null && trim($dto->countryCode) !== '')
            ? trim($dto->countryCode)
            : null;
        $locale = strtolower(substr($customer->locale, 0, 2)) ?: 'en';
        $ibanErr = self::translateShopIbanError($locale);
        $cleanIban = IbanValidator::normalizeOrNull($dto->refundIban, $countryContext, $ibanErr) ?? '';

        $created = $this->ticketsRepository->createTicket([
            'customer_id'          => $customerId,
            'company_id'           => $shopCompanyId,
            'crm_company_id'       => $crmCompanyId,
            'requester_name'       => $this->resolveDisplayName($customer),
            'requester_email'      => $customer->email,
            'requester_phone'      => $customer->phone !== '' ? $customer->phone : null,
            'subject'              => trim($dto->subject),
            'description'          => trim($dto->description),
            'category'             => strtolower(trim($dto->category)) ?: 'other',
            'priority'             => strtolower(trim($dto->priority)) ?: 'p3_medium',
            'order_id'             => $relations['order_id'],
            'crm_order_id'         => $relations['crm_order_id'],
            'order_number'         => $relations['order_number'],
            'contract_id'          => $relations['contract_id'],
            'crm_contract_id'      => $relations['crm_contract_id'],
            'sold_item_id'         => $relations['sold_item_id'],
            'crm_sold_item_id'     => $relations['crm_sold_item_id'],
            'preferred_resolution' => $cleanRes !== '' ? $cleanRes : null,
            'refund_iban'          => $cleanIban !== '' ? $cleanIban : null,
        ]);

        $this->notifySync('shop_ticket', $created['id'], 'create');

        return $created;
    }

    public function postReply(int $customerId, int $ticketId, string $message): int
    {
        $clean = trim($message);
        if (mb_strlen($clean) < 2) {
            throw new InvalidArgumentException('Reply message must be at least 2 characters long.');
        }
        $scope = $this->buildCustomerScope($customerId);
        $ticket = $this->ticketsRepository->findCustomerTicketById($scope, $ticketId);
        if ($ticket === null) {
            throw new InvalidArgumentException('Ticket not found or access denied.');
        }

        $customer = $this->customerRepository->findById($customerId);
        $authorName = $customer !== null ? $this->resolveDisplayName($customer) : 'Customer';
        $commentId = $this->ticketsRepository->addCustomerComment($ticketId, [
            'content'             => $clean,
            'author_display_name' => $authorName,
        ]);

        $this->notifySync('shop_ticket_comment', $commentId, 'create');

        return $commentId;
    }

    /**
     * Bridges legacy or guest return / withdrawal submissions into unified `s_mod_tickets_records` + CRM sync.
     *
     * @param array<string, mixed> $payload
     * @return array{id: int, ticket_no: string}
     */
    public function mirrorReturnOrWithdrawalAsTicket(array $payload): array
    {
        $created = $this->ticketsRepository->createTicket($payload);
        $this->notifySync('shop_ticket', $created['id'], 'create');

        return $created;
    }

    /**
     * @return array{
     *     order_id: ?int, crm_order_id: ?int, order_number: ?string,
     *     contract_id: ?int, crm_contract_id: ?int,
     *     sold_item_id: ?int, crm_sold_item_id: ?int
     * }
     */
    private function validateAndResolveLinkedEntities(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId,
        ShopCustomerTicketCreateDto $dto
    ): array {
        $resolved = [
            'order_id' => null, 'crm_order_id' => null, 'order_number' => null,
            'contract_id' => null, 'crm_contract_id' => null,
            'sold_item_id' => null, 'crm_sold_item_id' => null,
        ];
        $orderId = ($dto->orderId !== null && $dto->orderId > 0) ? $dto->orderId : null;
        $this->assertAllowedTicketCategory($dto->category, $orderId);
        if ($orderId !== null) {
            $ord = $this->ticketsRepository->findOwnedOrderSummary($customerId, $shopCompanyId, $orderId);
            if ($ord === null) {
                throw new InvalidArgumentException('Selected order does not belong to your account.');
            }
            $resolved['order_id'] = $ord['id'];
            $resolved['crm_order_id'] = $ord['crm_order_id'];
            $resolved['order_number'] = $ord['order_number'];
        }
        if ($dto->contractId !== null && $dto->contractId > 0) {
            $ctr = $this->ticketsRepository->findOwnedContractSummary($shopCompanyId, $crmCompanyId, $dto->contractId);
            if ($ctr === null) {
                throw new InvalidArgumentException('Selected SLA contract does not belong to your company.');
            }
            $resolved['contract_id'] = $ctr['id'];
            $resolved['crm_contract_id'] = $ctr['crm_contract_id'];
        }
        if ($dto->soldItemId !== null && $dto->soldItemId > 0) {
            $item = $this->ticketsRepository->findOwnedSoldItemSummary(
                $customerId,
                $shopCompanyId,
                $crmCompanyId,
                $dto->soldItemId
            );
            if ($item === null) {
                throw new InvalidArgumentException('Selected device or license does not belong to your account.');
            }
            $resolved['sold_item_id'] = $item['id'];
            $resolved['crm_sold_item_id'] = $item['crm_sold_item_id'];
        }

        return $resolved;
    }

    private function assertAllowedTicketCategory(string $category, ?int $orderId): void
    {
        if (strtolower(trim($category)) !== 'return') {
            return;
        }
        if (!RuntimeSettingResolver::getBool('shop.ticket_return_category_enabled', default: false)) {
            throw new InvalidArgumentException(
                'Order cancellations and returns are accepted exclusively via e-mail.'
            );
        }
        if ($orderId === null) {
            throw new InvalidArgumentException('Product return requires selecting the related order.');
        }
    }

    /**
     * @return array{customer_id: int, email: string, shop_company_id: ?int, crm_company_id: ?int}
     */
    private function buildCustomerScope(int $customerId): array
    {
        $customer = $this->customerRepository->findById($customerId);
        [$shopCompanyId, $crmCompanyId] = $this->ticketsRepository->resolveVerifiedCompanyPair($customerId);

        return [
            'customer_id'     => $customerId,
            'email'           => $customer?->verifiedEmail() ?? '',
            'shop_company_id' => $shopCompanyId,
            'crm_company_id'  => $crmCompanyId,
        ];
    }

    private function resolveDisplayName(ShopCustomer $customer): string
    {
        $full = trim($customer->firstName . ' ' . $customer->lastName);
        if ($full !== '') {
            return $full;
        }

        return $customer->username !== '' ? $customer->username : $customer->email;
    }

    private function notifySync(string $entityType, int $entityId, string $operation): void
    {
        if ($this->immediateSyncTrigger !== null) {
            try {
                if (($this->immediateSyncTrigger)($entityType, $entityId) === true) {
                    return;
                }
            } catch (\Exception $e) {
                error_log('[ShopCustomerTicketsService] Immediate sync fallback to outbox: ' . $e->getMessage());
            }
        }
        $this->outboxService?->enqueueImmediateSync($entityType, $entityId, $operation);
    }

    private static function translateShopIbanError(string $locale): string
    {
        $translationsDir = dirname(__DIR__, 5) . '/resources/translations';
        if (is_dir($translationsDir)) {
            $lookup = new ExactCatalogMessageLookup(new ModularPhpMessageSource($translationsDir));
            $translated = $lookup->findExactMessage('shop_iban_invalid_msg', 'shop', $locale);
            if ($translated !== null) {
                return $translated;
            }
        }

        return IbanValidator::DEFAULT_INVALID_MESSAGE;
    }
}
