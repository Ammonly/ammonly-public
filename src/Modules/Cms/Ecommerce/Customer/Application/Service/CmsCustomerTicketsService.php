<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Modules\Cms\Ecommerce\Customer\Application\DTO\CmsCustomerTicketCreateDto;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerRepositoryInterface;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerTicketsRepositoryInterface;
use App\Shared\Domain\Validation\IbanValidator;
use Closure;
use InvalidArgumentException;

/**
 * Orchestrates unified customer ticket submission (including returns & RMA complaints),
 * BOLA-scoped browsing, conversation replies, and immediate CRM synchronization.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsCustomerTicketsService
{
    /**
     * @param ?Closure(string, int): bool $immediateSyncTrigger
     */
    public function __construct(
        private CmsCustomerTicketsRepositoryInterface $ticketsRepository,
        private CmsCustomerRepositoryInterface $customerRepository,
        private ?CmsSyncOutboxService $outboxService = null,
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
        $companyId = $this->ticketsRepository->resolveVerifiedCompanyId($customerId);

        return $this->ticketsRepository->loadCreationFormRelationOptions($customerId, $companyId);
    }

    /**
     * @return array{id: int, ticket_no: string}
     */
    public function submitTicket(int $customerId, CmsCustomerTicketCreateDto $dto): array
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            throw new InvalidArgumentException('Customer account not found.');
        }
        $companyId = $this->ticketsRepository->resolveVerifiedCompanyId($customerId);
        $relations = $this->validateAndResolveLinkedEntities($customerId, $companyId, $dto);
        $cleanRes = $dto->preferredResolution !== null ? strtolower(trim($dto->preferredResolution)) : '';
        $countryContext = ($dto->countryCode !== null && trim($dto->countryCode) !== '')
            ? trim($dto->countryCode)
            : null;
        $locale = strtolower(substr($customer->locale, 0, 2)) ?: 'en';
        $ibanErr = self::translateShopIbanError($locale);
        $cleanIban = IbanValidator::normalizeOrNull($dto->refundIban, $countryContext, $ibanErr) ?? '';

        $created = $this->ticketsRepository->createTicket([
            'customer_id'          => $customerId,
            'company_id'           => $companyId,
            'requester_name'       => $this->resolveDisplayName($customer),
            'requester_email'      => $customer->email,
            'requester_phone'      => $customer->phone !== '' ? $customer->phone : null,
            'subject'              => trim($dto->subject),
            'description'          => trim($dto->description),
            'category'             => strtolower(trim($dto->category)) ?: 'other',
            'priority'             => strtolower(trim($dto->priority)) ?: 'p3_medium',
            'order_id'             => $relations['order_id'],
            'order_number'         => $relations['order_number'],
            'contract_id'          => $relations['contract_id'],
            'sold_item_id'         => $relations['sold_item_id'],
            'preferred_resolution' => $cleanRes !== '' ? $cleanRes : null,
            'refund_iban'          => $cleanIban !== '' ? $cleanIban : null,
        ]);

        $this->notifySync('cms_ticket', $created['id'], 'create');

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

        $this->notifySync('cms_ticket_comment', $commentId, 'create');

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
        $this->notifySync('cms_ticket', $created['id'], 'create');

        return $created;
    }

    /**
     * @return array{
     *     order_id: ?int, order_number: ?string,
     *     contract_id: ?int,
     *     sold_item_id: ?int
     * }
     */
    private function validateAndResolveLinkedEntities(
        int $customerId,
        ?int $companyId,
        CmsCustomerTicketCreateDto $dto
    ): array {
        $resolved = [
            'order_id' => null, 'order_number' => null,
            'contract_id' => null,
            'sold_item_id' => null,
        ];
        $orderId = ($dto->orderId !== null && $dto->orderId > 0) ? $dto->orderId : null;
        $this->assertAllowedTicketCategory($dto->category, $orderId);
        if ($orderId !== null) {
            $ord = $this->ticketsRepository->findOwnedOrderSummary($customerId, $companyId, $orderId);
            if ($ord === null) {
                throw new InvalidArgumentException('Selected order does not belong to your account.');
            }
            $resolved['order_id'] = $ord['id'];
            $resolved['order_number'] = $ord['order_number'];
        }
        if ($dto->contractId !== null && $dto->contractId > 0) {
            $ctr = $this->ticketsRepository->findOwnedContractSummary($companyId, $dto->contractId);
            if ($ctr === null) {
                throw new InvalidArgumentException('Selected SLA contract does not belong to your company.');
            }
            $resolved['contract_id'] = $ctr['id'];
        }
        if ($dto->soldItemId !== null && $dto->soldItemId > 0) {
            $item = $this->ticketsRepository->findOwnedSoldItemSummary($customerId, $companyId, $dto->soldItemId);
            if ($item === null) {
                throw new InvalidArgumentException('Selected device or license does not belong to your account.');
            }
            $resolved['sold_item_id'] = $item['id'];
        }

        return $resolved;
    }

    private function assertAllowedTicketCategory(string $category, ?int $orderId): void
    {
        if (strtolower(trim($category)) !== 'return') {
            return;
        }
        if (!RuntimeSettingResolver::getBool('cms.ticket_return_category_enabled', default: false)) {
            throw new InvalidArgumentException(
                'Order cancellations and returns are accepted exclusively via e-mail.'
            );
        }
        if ($orderId === null) {
            throw new InvalidArgumentException('Product return requires selecting the related order.');
        }
    }

    /**
     * @return array{customer_id: int, email: string, company_id: ?int}
     */
    private function buildCustomerScope(int $customerId): array
    {
        $customer = $this->customerRepository->findById($customerId);

        return [
            'customer_id' => $customerId,
            'email'       => $customer?->verifiedEmail() ?? '',
            'company_id'  => $this->ticketsRepository->resolveVerifiedCompanyId($customerId),
        ];
    }

    private function resolveDisplayName(CmsCustomer $customer): string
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
                error_log('[CmsCustomerTicketsService] Immediate sync fallback to outbox: ' . $e->getMessage());
            }
        }
        $this->outboxService?->enqueueImmediateSync($entityType, $entityId, $operation);
    }

    private static function translateShopIbanError(string $locale): string
    {
        $translationsDir = dirname(__DIR__, 6) . '/resources/translations';
        if (is_dir($translationsDir)) {
            $lookup = new ExactCatalogMessageLookup(new ModularPhpMessageSource($translationsDir));
            $translated = $lookup->findExactMessage('shop_iban_invalid_msg', 'cms', $locale);
            if ($translated !== null) {
                return $translated;
            }
        }

        return IbanValidator::DEFAULT_INVALID_MESSAGE;
    }
}
