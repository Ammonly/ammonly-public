<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Customer\Application\Service\ShopOrderPdfService;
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
 * @package App\Modules\Shop\Customer\Presentation\Api
 */
final readonly class ShopOrderPdfApiController
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ShopOrderPdfService $pdfService,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null
    ) {
    }

    /**
     * Streams PDF document for the specified customer order.
     *
     * GET /api/v1/shop/account/orders/{id}/pdf
     */
    public function downloadPdf(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, 'Unauthorized. Please login.', 401);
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
            error_log('[ShopOrderPdfApiController] downloadPdf failed: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Order PDF could not be generated.', 404);
        }
    }
}
