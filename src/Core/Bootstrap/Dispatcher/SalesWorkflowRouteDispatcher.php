<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Marketing\Carts\Presentation\Web\CartsConversionWebController;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Htmx\InquiriesHtmxController;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Web\InquiriesConversionWebController;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Htmx\KsefModalsHtmxController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatches CRM Inquiries HTMX thread endpoints and Inquiries/Carts Web conversion actions.
 */
final readonly class SalesWorkflowRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    private const string PATTERN_HTMX_INQUIRY = '#^/htmx/inquiries/(\d+)/(thread|reply|faq-toggle)$#';
    private const string PATTERN_HTMX_KSEF_MODAL = '#^/htmx/ksef/(sync-modal|qr-modal|cost-import-modal)$#';
    private const string PATTERN_WEB_INQUIRY_CONV = '#^/inquiries/(\d+)/convert-to-opportunity$#';
    private const string PATTERN_WEB_CART_CONV =
        '#^/carts/(\d+)/convert/(opportunity|opportunities|quote|quotes|order|orders)$#';

    public function __construct(
        private ?InquiriesHtmxController $inquiriesHtmxController,
        private ?InquiriesConversionWebController $inquiriesConversionController,
        private ?CartsConversionWebController $cartsConversionController,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?CsrfMiddleware $csrfMiddleware = null,
        private ?KsefModalsHtmxController $ksefModalsController = null,
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return (bool) preg_match(self::PATTERN_HTMX_INQUIRY, $path)
            || (bool) preg_match(self::PATTERN_HTMX_KSEF_MODAL, $path)
            || (bool) preg_match(self::PATTERN_WEB_INQUIRY_CONV, $path)
            || (bool) preg_match(self::PATTERN_WEB_CART_CONV, $path);
    }

    public function resolveTierRequirement(string $path): ?TierRouteRequirement
    {
        return $this->canDispatch($path) ? TierRouteRequirement::capability('sales_conversions') : null;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->canDispatch($path)) {
            return null;
        }
        $reqSpec = $this->resolveTierRequirement($path);
        if ($reqSpec !== null && !$reqSpec->isSatisfiedBy($this->resolveActiveTier($request))) {
            return $this->psr17Factory->createResponse(403);
        }

        return $this->dispatchMatchedPath($path, $request);
    }

    private function dispatchMatchedPath(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $response = null;
        if (preg_match(self::PATTERN_HTMX_INQUIRY, $path, $m)) {
            $response = $this->dispatchHtmxInquiry((int) $m[1], $m[2], $method, $request);
        } elseif (preg_match(self::PATTERN_HTMX_KSEF_MODAL, $path, $m)) {
            $response = $this->dispatchHtmxKsefModal($m[1], $method, $request);
        } elseif (preg_match(self::PATTERN_WEB_INQUIRY_CONV, $path, $m)) {
            $response = $this->dispatchInquiryConvert((int) $m[1], $method, $request);
        } elseif (preg_match(self::PATTERN_WEB_CART_CONV, $path, $m)) {
            $response = $this->dispatchCartConvert((int) $m[1], $m[2], $method, $request);
        }

        return $response;
    }

    private function dispatchHtmxInquiry(
        int $inquiryId,
        string $action,
        string $method,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->inquiriesHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }
        $expectedMethod = $action === 'thread' ? 'GET' : 'POST';
        if ($method !== $expectedMethod) {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', $expectedMethod);
        }

        $ctrl = $this->inquiriesHtmxController;
        $handler = new class($ctrl, $inquiryId, $action) implements RequestHandlerInterface {
            public function __construct(
                private InquiriesHtmxController $ctrl,
                private int $inquiryId,
                private string $action,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                $scoped = $req->withAttribute('inquiryId', $this->inquiryId);

                return match ($this->action) {
                    'thread'     => $this->ctrl->thread($scoped),
                    'reply'      => $this->ctrl->reply($scoped),
                    default      => $this->ctrl->toggleFaq($scoped),
                };
            }
        };

        return $this->processSecured($request, $handler, $action !== 'thread');
    }

    private function dispatchInquiryConvert(
        int $inquiryId,
        string $method,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->inquiriesConversionController === null) {
            return $this->psr17Factory->createResponse(404);
        }
        if ($method !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $ctrl = $this->inquiriesConversionController;
        $handler = new class($ctrl, $inquiryId) implements RequestHandlerInterface {
            public function __construct(
                private InquiriesConversionWebController $ctrl,
                private int $inquiryId,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->ctrl->convertToOpportunity($req, $this->inquiryId);
            }
        };

        return $this->processSecured($request, $handler, true);
    }

    private function dispatchHtmxKsefModal(
        string $modalAction,
        string $method,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if ($this->ksefModalsController === null) {
            return $this->psr17Factory->createResponse(404);
        }
        if ($method !== 'GET') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'GET');
        }
        $ctrl = $this->ksefModalsController;
        $handler = new class ($ctrl, $modalAction) implements RequestHandlerInterface {
            public function __construct(
                private KsefModalsHtmxController $ctrl,
                private string $modalAction,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return match ($this->modalAction) {
                    'qr-modal'          => $this->ctrl->qrScannerModal($req),
                    'cost-import-modal' => $this->ctrl->costInvoiceImportModal($req),
                    default             => $this->ctrl->syncModal($req),
                };
            }
        };

        return $this->processSecured($request, $handler, false);
    }

    private function dispatchCartConvert(
        int $cartId,
        string $target,
        string $method,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->cartsConversionController === null) {
            return $this->psr17Factory->createResponse(404);
        }
        if ($method !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $ctrl = $this->cartsConversionController;
        $handler = new class($ctrl, $cartId, $target) implements RequestHandlerInterface {
            public function __construct(
                private CartsConversionWebController $ctrl,
                private int $cartId,
                private string $target,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->ctrl->convert($req, $this->cartId, $this->target);
            }
        };

        return $this->processSecured($request, $handler, true);
    }

    private function processSecured(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        bool $requireCsrf
    ): ResponseInterface {
        if ($requireCsrf && $this->csrfMiddleware === null) {
            return $this->psr17Factory->createResponse(403);
        }

        $authNext = $handler;
        if ($requireCsrf && $this->csrfMiddleware !== null) {
            $csrf = $this->csrfMiddleware;
            $authNext = new class($csrf, $handler) implements RequestHandlerInterface {
                public function __construct(
                    private CsrfMiddleware $csrf,
                    private RequestHandlerInterface $next,
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->csrf->process($req, $this->next);
                }
            };
        }

        return $this->authMiddleware->process($request, $authNext);
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request);
    }
}
