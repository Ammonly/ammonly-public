<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Ecommerce\Customer\Application\DTO\CmsCustomerProfileUpdateDto;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated REST API controller for customer profile and orders.
 *
 * Enforces strict least-privilege scoping and anti-IDOR checks.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Presentation\Api
 */
final readonly class CmsCustomerAccountApiController
{
    use ApiResponseTrait;

    private const string MSG_UNAUTHORIZED = 'Unauthorized. Please login.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerAccountService $customerService,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
    }

    /**
     * GET /api/v1/cms/account/profile
     */
    public function getProfile(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $customer = $this->customerService->getCustomer($customerId);
        if ($customer === null) {
            return $this->jsonError($this->responseFactory, 'Customer account not found.', 404);
        }

        return $this->jsonSuccess($this->responseFactory, [
            'id'           => $customer->id,
            'email'        => $customer->email,
            'first_name'   => $customer->firstName,
            'last_name'    => $customer->lastName,
            'phone'        => $customer->phone,
            'company_name' => $customer->companyName,
            'vat_id'       => $customer->vatId,
            'account_type' => $customer->accountType,
            'locale'       => $customer->locale,
        ], 200);
    }

    /**
     * PUT /api/v1/cms/account/profile
     */
    public function updateProfile(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $valResult = $this->validationService->validateRequest($request, CmsCustomerProfileUpdateDto::class);
        if (!$valResult->isValid) {
            $msg = $valResult->getFirstError() ?? 'Invalid profile data.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var CmsCustomerProfileUpdateDto $dto */
        $dto = $valResult->dto;

        return $this->performProfileUpdate($customerId, $dto);
    }

    private function performProfileUpdate(int $customerId, CmsCustomerProfileUpdateDto $dto): ResponseInterface
    {
        try {
            $keepToken = ($this->session !== null && $this->session->isActive()) ? $this->session->getId() : null;
            $updated = $this->customerService->updateProfile($customerId, $dto, $keepToken);
            return $this->jsonSuccess($this->responseFactory, [
                'message'    => 'Profile updated successfully.',
                'first_name' => $updated->firstName,
                'last_name'  => $updated->lastName,
                'phone'      => $updated->phone,
            ], 200);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 400);
        }
    }

    /**
     * GET /api/v1/cms/account/orders
     */
    public function getOrders(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->assertVerifiedOrderReadAccess($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $params = $request->getQueryParams();
        $limit = max(1, min(100, (int) ($params['per_page'] ?? $params['limit'] ?? 20)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $offset = isset($params['offset']) && !isset($params['page'])
            ? max(0, (int) $params['offset'])
            : ($page - 1) * $limit;

        $orders = $this->customerService->getCustomerOrders($customerId, $limit, $offset);

        return $this->jsonSuccess($this->responseFactory, [
            'orders' => $orders,
            'count'  => count($orders),
            'offset' => $offset,
            'limit'  => $limit,
            'meta'   => ['page' => $page, 'per_page' => $limit, 'limit' => $limit, 'offset' => $offset],
        ], 200);
    }

    /**
     * GET /api/v1/cms/account/orders/{id}
     */
    public function getOrderDetail(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $denied] = $this->assertVerifiedOrderReadAccess($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->jsonError($this->responseFactory, 'Order not found.', 404);
        }

        return $this->jsonSuccess($this->responseFactory, $order, 200);
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function assertVerifiedOrderReadAccess(ServerRequestInterface $request): array
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return [null, $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401)];
        }
        $forbiddenMsg = null;
        if (!$customer->emailVerified) {
            $forbiddenMsg = 'Verified email is required to access orders.';
        } elseif (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $customer)
        ) {
            $forbiddenMsg = 'Profile lacks permission to access orders.';
        }

        return $forbiddenMsg !== null
            ? [null, $this->jsonError($this->responseFactory, $forbiddenMsg, 403)]
            : [$customer->id, null];
    }
}
