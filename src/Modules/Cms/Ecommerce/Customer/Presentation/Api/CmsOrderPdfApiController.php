<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsOrderPdfService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated REST API controller for generating and downloading order PDF documents.
 *
 * Implements strict Anti-IDOR ownership validation.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Presentation\Api
 */
final readonly class CmsOrderPdfApiController
{
    use ApiResponseTrait;

    private const string MSG_UNAUTHORIZED = 'Unauthorized. Please login.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CmsOrderPdfService $pdfService,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null,
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
    }

    /**
     * Streams PDF document for the specified customer order.
     *
     * GET /api/v1/cms/account/orders/{id}/pdf
     */
    public function downloadPdf(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $denied] = $this->assertPdfAccess($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        try {
            $result = $this->pdfService->generateOrderPdf($orderId, $customerId);
            $response = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', ContentDispositionHeader::attachment((string) $result['filename']))
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
            $response->getBody()->write($result['content']);

            return $response;
        } catch (Exception $e) {
            error_log('[CmsOrderPdfApiController] downloadPdf failed: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Order PDF could not be generated.', 404);
        }
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function assertPdfAccess(ServerRequestInterface $request): array
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return [null, $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401)];
        }
        $denial = $this->customerService === null
            ? $this->resolveStatelessPdfDenial($request, $customerId)
            : $this->resolveLoadedCustomerPdfDenial($request, $customerId);

        return $denial !== null ? [null, $denial] : [$customerId, null];
    }

    private function resolveStatelessPdfDenial(ServerRequestInterface $request, int $customerId): ?ResponseInterface
    {
        $ok = $this->capabilityGate === null
            || $this->capabilityGate->isViewPermitted($request, $customerId, 'cms_orders');

        return $ok ? null : $this->jsonError(
            $this->responseFactory, 'Profile lacks permission to access orders.', 403
        );
    }

    private function resolveLoadedCustomerPdfDenial(
        ServerRequestInterface $request, int $customerId
    ): ?ResponseInterface {
        $customer = $this->customerService?->getCustomer($customerId);
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        return $this->resolveVerifiedCustomerPdfDenial($request, $customer);
    }

    private function resolveVerifiedCustomerPdfDenial(
        ServerRequestInterface $request,
        \App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer $customer
    ): ?ResponseInterface {
        if (!$customer->emailVerified) {
            return $this->jsonError(
                $this->responseFactory, 'Verified email is required to download order documents.', 403
            );
        }
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $customer)
        ) {
            return $this->jsonError($this->responseFactory, 'Profile lacks permission to access orders.', 403);
        }

        return null;
    }
}
