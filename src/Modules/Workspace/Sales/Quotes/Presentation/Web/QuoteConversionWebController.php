<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Sales\Quotes\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Modules\Workspace\Sales\Quotes\Application\Service\QuoteConversionApplicationServiceInterface;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Web controller handling conversion of approved Quotes into Sales Orders.
 */
final readonly class QuoteConversionWebController
{
    public function __construct(
        private QuoteConversionApplicationServiceInterface $conversionService,
        private PermissionContextFactory $contextFactory,
        private Psr17Factory $psr17Factory,
    ) {
    }

    /**
     * Converts a quote into a new sales order with field mapping and line items duplication.
     */
    public function convert(ServerRequestInterface $request, int $quoteId): ResponseInterface
    {
        try {
            $context = $this->contextFactory->createFromRequest($request);
            if (!$context->isAuthenticated()) {
                return $this->renderAlertResponse(401, 'Authentication required.');
            }
            $newOrderId = $this->conversionService->convertQuoteToOrder($quoteId, $context);
            $targetUrl = "/orders/{$newOrderId}";

            return $request->hasHeader('HX-Request')
                ? $this->psr17Factory->createResponse(200)->withHeader('HX-Redirect', $targetUrl)
                : $this->psr17Factory->createResponse(303)->withHeader('Location', $targetUrl);
        } catch (Exception $e) {
            return $this->handleConversionError($e);
        }
    }

    private function handleConversionError(Exception $e): ResponseInterface
    {
        if ($e instanceof PermissionDeniedException) {
            return $this->renderAlertResponse(403, 'Access denied.');
        }
        if ($e instanceof RecordNotFoundException) {
            return $this->renderAlertResponse(404, 'Quote not found.');
        }

        error_log('[QuoteConversionWebController] Quote conversion failed: ' . $e->getMessage());

        return $this->renderAlertResponse(
            400,
            'Quote conversion failed. Please verify quote data and permissions.'
        );
    }

    private function renderAlertResponse(int $status, string $message): ResponseInterface
    {
        $escaped = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write("<div class='alert alert-danger mb-3'>{$escaped}</div>");
        return $response;
    }
}
