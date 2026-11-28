<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Customer\Application\DTO\ShopCustomerTicketCreateDto;
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerTicketReplyDto;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerTicketsService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Versioned REST API controller for unified Storefront Customer Tickets (`/api/v1/shop/account/tickets*`).
 *
 * Enforces customer authentication, strict BOLA ownership, and hydrated DTO validation.
 *
 * @package App\Modules\Shop\Customer\Presentation\Api
 */
final readonly class ShopCustomerTicketsApiController
{
    use ApiResponseTrait;

    private const string MSG_UNAUTHORIZED = 'Unauthorized. Please login.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerTicketsService $ticketsService,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    /**
     * GET /api/v1/shop/account/tickets
     */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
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
     * POST /api/v1/shop/account/tickets
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, ShopCustomerTicketCreateDto::class);
        if (!$validated->isValid || !$validated->dto instanceof ShopCustomerTicketCreateDto) {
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
     * GET /api/v1/shop/account/tickets/{id}
     */
    public function detail(ServerRequestInterface $request, int $ticketId): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $detail = $this->ticketsService->getTicketDetailWithThread($customerId, $ticketId);
        if ($detail === null) {
            return $this->jsonError($this->responseFactory, 'Ticket not found.', 404);
        }

        return $this->jsonSuccess($this->responseFactory, $detail, 200);
    }

    /**
     * POST /api/v1/shop/account/tickets/{id}/comments
     */
    public function addComment(ServerRequestInterface $request, int $ticketId): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, ShopCustomerTicketReplyDto::class);
        if (!$validated->isValid || !$validated->dto instanceof ShopCustomerTicketReplyDto) {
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
}
