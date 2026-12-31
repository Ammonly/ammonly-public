<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Settings\Application\Security\CmsCapabilityGateService;
use App\Core\Portal\Account\Application\DTO\CmsCustomerTicketCreateDto;
use App\Core\Portal\Account\Application\DTO\CmsCustomerTicketReplyDto;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Portal\Account\Application\Service\CmsCustomerTicketsService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Versioned REST API controller for unified Storefront Customer Tickets (`/api/v1/cms/account/tickets*`).
 *
 * Enforces customer authentication, strict BOLA ownership, and hydrated DTO validation.
 *
 * @package App\Core\Portal\Account\Presentation\Api
 */
final readonly class CmsCustomerTicketsApiController
{
    use ApiResponseTrait;

    private const string MSG_UNAUTHORIZED = 'Unauthorized. Please login.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerTicketsService $ticketsService,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCustomerAccountService $customerService = null,
        private ?CmsCapabilityGateService $capabilityGate = null,
    ) {
    }

    /**
     * GET /api/v1/cms/account/tickets
     */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $query = $request->getQueryParams();
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 25)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $offset = isset($query['offset']) ? max(0, (int) $query['offset']) : (($page - 1) * $perPage);
        $category = isset($query['category']) && is_string($query['category']) ? trim($query['category']) : null;
        $status = isset($query['status']) && is_string($query['status']) ? trim($query['status']) : null;

        $tickets = $this->ticketsService->listTicketsForCustomer($customerId, $category, $status, $perPage, $offset);
        $summary = $this->ticketsService->summarizeTicketsForCustomer($customerId);

        return $this->jsonSuccess($this->responseFactory, [
            'tickets'  => $tickets,
            'summary'  => $summary,
            'page'     => $page,
            'per_page' => $perPage,
        ], 200);
    }

    /**
     * POST /api/v1/cms/account/tickets
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'create');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, CmsCustomerTicketCreateDto::class);
        if (!$validated->isValid || !$validated->dto instanceof CmsCustomerTicketCreateDto) {
            $err = $validated->getFirstError() ?? 'Validation failed.';
            return $this->jsonError($this->responseFactory, $err, 422);
        }

        try {
            $created = $this->ticketsService->submitTicket($customerId, $validated->dto);
            $response = $this->jsonSuccess($this->responseFactory, $created, 201);
        } catch (InvalidArgumentException $e) {
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        }

        return $response;
    }

    /**
     * GET /api/v1/cms/account/tickets/{id}
     */
    public function detail(ServerRequestInterface $request, int $ticketId): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $detail = $this->ticketsService->getTicketDetailWithThread($customerId, $ticketId);
        if ($detail === null) {
            return $this->jsonError($this->responseFactory, 'Ticket not found.', 404);
        }

        return $this->jsonSuccess($this->responseFactory, $detail, 200);
    }

    /**
     * POST /api/v1/cms/account/tickets/{id}/comments
     */
    public function addComment(ServerRequestInterface $request, int $ticketId): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'edit');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, CmsCustomerTicketReplyDto::class);
        if (!$validated->isValid || !$validated->dto instanceof CmsCustomerTicketReplyDto) {
            $err = $validated->getFirstError() ?? 'Validation failed.';
            return $this->jsonError($this->responseFactory, $err, 422);
        }

        try {
            $commentId = $this->ticketsService->postReply($customerId, $ticketId, $validated->dto->message);
            $response = $this->jsonSuccess($this->responseFactory, ['id' => $commentId, 'ticket_id' => $ticketId], 201);
        } catch (InvalidArgumentException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 422;
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        }

        return $response;
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function requireAuthorizedCustomer(ServerRequestInterface $request, ?string $mutation): array
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return [null, $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401)];
        }
        $denied = null;
        if ($this->customerService !== null) {
            $cust = $this->customerService->getCustomer($customerId);
            if ($cust === null || !$cust->canAccessAuthenticatedAccount()) {
                $denied = $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
            } elseif (!$cust->emailVerified) {
                $denied = $this->jsonError(
                    $this->responseFactory,
                    'Verified email is required to access tickets.',
                    403
                );
            }
        }
        if ($denied === null && !$this->isTicketCapabilityAllowed($request, $customerId, $mutation)) {
            $denied = $this->jsonError($this->responseFactory, 'Profile lacks permission to access tickets.', 403);
        }

        return $denied !== null ? [null, $denied] : [$customerId, null];
    }

    private function isTicketCapabilityAllowed(
        ServerRequestInterface $request, int $customerId, ?string $mutation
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
}
