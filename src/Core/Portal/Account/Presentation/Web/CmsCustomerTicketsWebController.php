<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Content\Settings\Application\Security\CmsCapabilityGateService;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Account\Application\DTO\CmsCustomerTicketCreateDto;
use App\Core\Portal\Account\Application\DTO\CmsCustomerTicketReplyDto;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Portal\Account\Application\Service\CmsCustomerTicketsService;
use App\Core\Content\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Customer Portal Web controller for unified support tickets, returns, and RMA complaints
 * (`/cms/account/tickets`, `/cms/account/tickets/create`, `/cms/account/tickets/{id}`).
 *
 * @package App\Core\Portal\Account\Presentation\Web
 */
final readonly class CmsCustomerTicketsWebController
{
    private const string ROUTE_LOGIN = '/cms/login';
    private const string ROUTE_TICKETS = '/cms/account/tickets';

    public function __construct(
        private CmsCustomerTicketsService $ticketsService,
        private CmsCustomerAccountService $customerService,
        private CmsCatalogService $catalogService,
        private CmsCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
    }

    public function ticketsList(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $query = $request->getQueryParams();
        $category = $this->sanitizeFilterParam($query['category'] ?? null);
        $status = $this->sanitizeFilterParam($query['status'] ?? null);
        $allTickets = $this->ticketsService->listTicketsForCustomer($customerId, $category, $status, 200, 0);
        $perPage = 15;
        $totalPages = max(1, (int) ceil(count($allTickets) / $perPage));
        $page = min(max(1, (int) ($query['page'] ?? 1)), $totalPages);
        $tickets = array_slice($allTickets, ($page - 1) * $perPage, $perPage);
        $summary = $this->ticketsService->summarizeTicketsForCustomer($customerId);
        $common = $this->loadCommonViewData($request, $customerId, $summary['open']);

        $html = $this->twig->render('cms/account/tickets.twig', array_merge($common, [
            'tickets'         => $tickets,
            'tickets_summary' => $summary,
            'filter_category' => $category ?? 'all',
            'filter_status'   => $status ?? 'all',
            'current_page'    => $page,
            'total_pages'     => $totalPages,
            'created_ok'      => ($query['created'] ?? '') === '1',
        ]));

        return $this->htmlResponse($html);
    }

    /**
     * @param array<string, mixed> $formDefaults
     */
    public function createForm(
        ServerRequestInterface $request,
        ?string $errorMsg = null,
        array $formDefaults = [],
        int $statusCode = 200
    ): ResponseInterface {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'create');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $query = $request->getQueryParams();
        $prefill = array_merge([
            'category'             => $this->sanitizeFilterParam($query['category'] ?? null) ?? 'other',
            'priority'             => 'p3_medium',
            'subject'              => trim((string) ($query['subject'] ?? '')),
            'description'          => '',
            'order_id'             => isset($query['order_id']) ? (int) $query['order_id'] : 0,
            'contract_id'          => isset($query['contract_id']) ? (int) $query['contract_id'] : 0,
            'sold_item_id'         => isset($query['sold_item_id']) ? (int) $query['sold_item_id'] : 0,
            'preferred_resolution' => 'refund',
            'refund_iban'          => '',
        ], $formDefaults);

        $summary = $this->ticketsService->summarizeTicketsForCustomer($customerId);
        $relations = $this->ticketsService->getCreationFormRelationOptions($customerId);
        $common = $this->loadCommonViewData($request, $customerId, $summary['open']);

        $html = $this->twig->render('cms/account/ticket_create.twig', array_merge($common, [
            'form_data'        => $prefill,
            'relation_options' => $relations,
            'error_msg'        => $errorMsg,
        ]));

        return $this->htmlResponse($html, $statusCode);
    }

    public function submitTicket(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'create');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $validated = $this->validationService->validateRequest($request, CmsCustomerTicketCreateDto::class);
        $dto = $validated->dto instanceof CmsCustomerTicketCreateDto
            ? $validated->dto
            : new CmsCustomerTicketCreateDto();
        $repopulate = [
            'category'             => $dto->category,
            'priority'             => $dto->priority,
            'subject'              => $dto->subject,
            'description'          => $dto->description,
            'order_id'             => $dto->orderId ?? 0,
            'contract_id'          => $dto->contractId ?? 0,
            'sold_item_id'         => $dto->soldItemId ?? 0,
            'preferred_resolution' => $dto->preferredResolution ?? 'refund',
            'refund_iban'          => $dto->refundIban ?? '',
        ];
        if (!$validated->isValid || !$validated->dto instanceof CmsCustomerTicketCreateDto) {
            $err = $validated->getFirstError() ?? 'Please complete all required ticket fields.';
            return $this->createForm($request, $err, $repopulate, 422);
        }

        try {
            $created = $this->ticketsService->submitTicket($customerId, $validated->dto);
            $response = $this->redirect(self::ROUTE_TICKETS . '/' . $created['id'] . '?created=1', 303);
        } catch (InvalidArgumentException $e) {
            $response = $this->createForm($request, $e->getMessage(), $repopulate, 422);
        }

        return $response;
    }

    public function ticketDetail(
        ServerRequestInterface $request,
        int $ticketId,
        ?string $errorMsg = null,
        int $statusCode = 200
    ): ResponseInterface {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $detail = $this->ticketsService->getTicketDetailWithThread($customerId, $ticketId);
        if ($detail === null) {
            return $this->redirect(self::ROUTE_TICKETS);
        }

        $summary = $this->ticketsService->summarizeTicketsForCustomer($customerId);
        $common = $this->loadCommonViewData($request, $customerId, $summary['open']);
        $query = $request->getQueryParams();

        $html = $this->twig->render('cms/account/ticket_detail.twig', array_merge($common, [
            'ticket'     => $detail['ticket'],
            'comments'   => $detail['comments'],
            'created_ok' => ($query['created'] ?? '') === '1',
            'replied_ok' => ($query['replied'] ?? '') === '1',
            'error_msg'  => $errorMsg,
        ]));

        return $this->htmlResponse($html, $statusCode);
    }

    public function replyTicket(ServerRequestInterface $request, int $ticketId): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'edit');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $validated = $this->validationService->validateRequest($request, CmsCustomerTicketReplyDto::class);
        if (!$validated->isValid || !$validated->dto instanceof CmsCustomerTicketReplyDto) {
            $err = $validated->getFirstError() ?? 'Reply message must be between 2 and 6000 characters.';
            return $this->ticketDetail($request, $ticketId, $err, 422);
        }

        try {
            $this->ticketsService->postReply($customerId, $ticketId, $validated->dto->message);
            $response = $this->redirect(self::ROUTE_TICKETS . '/' . $ticketId . '?replied=1', 303);
        } catch (InvalidArgumentException $e) {
            $response = $this->ticketDetail($request, $ticketId, $e->getMessage(), 422);
        }

        return $response;
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function requireAuthorizedCustomer(ServerRequestInterface $request, ?string $mutation): array
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return [null, $this->redirect(self::ROUTE_LOGIN)];
        }
        if ($this->capabilityGate === null) {
            return [$customerId, null];
        }
        $cust = $this->customerService->getCustomer($customerId);
        $denied = match (true) {
            $cust === null || !$cust->canAccessAuthenticatedAccount() => $this->redirect(self::ROUTE_LOGIN),
            !$cust->emailVerified => $this->redirect('/cms/account/profile?notice=verify_email_required'),
            !$this->isTicketCapabilityAllowed($request, $customerId, $mutation)
                => $this->htmlResponse('Forbidden: profile lacks ticket permissions.', 403),
            default => null,
        };

        return $denied !== null ? [null, $denied] : [$customerId, null];
    }

    private function isTicketCapabilityAllowed(
        ServerRequestInterface $request,
        int $customerId,
        ?string $mutation
    ): bool {
        if ($this->capabilityGate === null) {
            return true;
        }

        return $mutation === null
            ? ($this->capabilityGate->isViewPermitted($request, $customerId, 'cms_tickets')
                || $this->capabilityGate->isViewPermitted($request, $customerId, 'tickets'))
            : ($this->capabilityGate->isRecordMutationPermitted($request, $customerId, $mutation, 'cms_tickets')
                || $this->capabilityGate->isRecordMutationPermitted($request, $customerId, $mutation, 'tickets'));
    }

    private function sanitizeFilterParam(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = strtolower(trim($raw));

        return ($clean !== '' && preg_match('/^[a-z0-9_]+$/', $clean) === 1) ? $clean : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCommonViewData(ServerRequestInterface $request, int $customerId, int $openTickets): array
    {
        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $customer = $this->customerService->getCustomer($customerId);
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new TierVisibilityAccessPolicy(),
            CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session, $customer)
        );

        return [
            'customer'               => $customer,
            'active_nav'             => 'tickets',
            'active_tab'             => 'tickets',
            'cart_items_count'       => $cartCount,
            'cart_count'             => $cartCount,
            'customer_tickets_count' => $openTickets,
            'categories'             => $categories,
            'shop_theme_mode'        => CmsThemeModeResolver::resolveThemeMode($request),
            'current_path'           => $request->getUri()->getPath(),
        ];
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function redirect(string $url, int $status = 302): ResponseInterface
    {
        return $this->responseFactory->createResponse($status)->withHeader('Location', $url);
    }
}
