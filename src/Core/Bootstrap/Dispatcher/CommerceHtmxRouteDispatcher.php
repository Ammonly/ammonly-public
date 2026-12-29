<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dedicated route dispatcher for Commerce HTMX endpoints:
 * Taxes, Discounts, Inventory Fields & Items, and Data Mapping.
 */
final readonly class CommerceHtmxRouteDispatcher implements ModuleRouteDispatcherInterface
{
    public const string ALLOW_POST_DELETE = 'POST, DELETE';

    public function __construct(
        private ?TaxHtmxController $taxHtmxController,
        private ?DiscountHtmxController $discountHtmxController,
        private ?LineItemsSettingsHtmxController $inventoryFieldsHtmxController,
        private ?LineItemsHtmxController $inventoryItemsHtmxController,
        private ?DataMappingHtmxController $dataMappingHtmxController,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?CsrfMiddleware $csrfMiddleware = null
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, '/htmx/tax/')
            || str_starts_with($path, '/htmx/discount/')
            || str_starts_with($path, '/htmx/line-item-fields/')
            || str_starts_with($path, '/htmx/line-items/')
            || str_starts_with($path, '/htmx/data-mapping/');
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (str_starts_with($path, '/htmx/line-items/')) {
            return $this->dispatchHtmxInventoryItemRoutes($path, $request);
        }

        $tier = ActiveTierRequestResolver::resolve($request);
        if (!TierAccessPolicy::canManageSystemMetadata($tier)) {
            return $this->psr17Factory->createResponse(403);
        }

        return match (true) {
            str_starts_with($path, '/htmx/tax/') => $this->dispatchHtmxTaxRoutes($path, $request),
            str_starts_with($path, '/htmx/discount/') => $this->dispatchHtmxDiscountRoutes($path, $request),
            str_starts_with($path, '/htmx/line-item-fields/') =>
                $this->dispatchHtmxInventoryFieldRoutes($path, $request),
            str_starts_with($path, '/htmx/data-mapping/') =>
                $this->dispatchHtmxDataMappingRoutes($path, $request),
            default => null,
        };
    }

    private function dispatchHtmxTaxRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->taxHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->taxHtmxController;
        $psr17 = $this->psr17Factory;

        return $this->processWithCsrfAndAuth(
            $request,
            new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private TaxHtmxController $ctrl,
                    private string $path,
                    private Psr17Factory $psr17
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $method = strtoupper($req->getMethod());
                    $isPost = $method === 'POST';
                    $isDelete = in_array($method, ['POST', 'DELETE'], true);

                    return match (true) {
                        $this->path === '/htmx/tax/tab-rates' => $this->ctrl->tabRates($req),
                        $this->path === '/htmx/tax/tab-groups' => $this->ctrl->tabGroups($req),
                        $this->path === '/htmx/tax/tab-rules' => $this->ctrl->tabRules($req),
                        $this->path === '/htmx/tax/tab-settings' => $this->ctrl->tabSettings($req),
                        $this->path === '/htmx/tax/tab-simulator' => $this->ctrl->tabSimulator($req),
                        $this->path === '/htmx/tax/rate-modal' => $this->ctrl->rateModal($req),
                        (bool) preg_match('#^/htmx/tax/rate-modal/(\d+)$#', $this->path, $m) =>
                            $this->ctrl->rateModal($req->withAttribute('id', (int) $m[1])),
                        $this->path === '/htmx/tax/rate-save' =>
                            $isPost
                                ? $this->ctrl->rateSave($req)
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/tax/rate-toggle/(\d+)$#', $this->path, $m) =>
                            $isPost
                                ? $this->ctrl->rateToggle($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/tax/rate-delete/(\d+)$#', $this->path, $m) =>
                            $isDelete
                                ? $this->ctrl->rateDelete($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)
                                    ->withHeader('Allow', CommerceHtmxRouteDispatcher::ALLOW_POST_DELETE),
                        $this->path === '/htmx/tax/rule-modal' => $this->ctrl->ruleModal($req),
                        (bool) preg_match('#^/htmx/tax/rule-modal/(\d+)$#', $this->path, $m) =>
                            $this->ctrl->ruleModal($req->withAttribute('id', (int) $m[1])),
                        $this->path === '/htmx/tax/rule-save' =>
                            $isPost
                                ? $this->ctrl->ruleSave($req)
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/tax/rule-delete/(\d+)$#', $this->path, $m) =>
                            $isDelete
                                ? $this->ctrl->ruleDelete($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)
                                    ->withHeader('Allow', CommerceHtmxRouteDispatcher::ALLOW_POST_DELETE),
                        $this->path === '/htmx/tax/simulate' =>
                            $isPost
                                ? $this->ctrl->simulate($req)
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        default => $this->psr17->createResponse(404),
                    };
                }
            }
        );
    }

    private function dispatchHtmxDiscountRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->discountHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->discountHtmxController;
        $psr17 = $this->psr17Factory;

        return $this->processWithCsrfAndAuth(
            $request,
            new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private DiscountHtmxController $ctrl,
                    private string $path,
                    private Psr17Factory $psr17
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $method = strtoupper($req->getMethod());
                    $isPost = $method === 'POST';
                    $isDelete = in_array($method, ['POST', 'DELETE'], true);

                    return match (true) {
                        $this->path === '/htmx/discount/tab-discounts' => $this->ctrl->tabDiscounts($req),
                        $this->path === '/htmx/discount/rate-modal' => $this->ctrl->rateModal($req),
                        (bool) preg_match('#^/htmx/discount/rate-modal/(\d+)$#', $this->path, $m) =>
                            $this->ctrl->rateModal($req->withAttribute('id', (int) $m[1])),
                        $this->path === '/htmx/discount/rate-save' =>
                            $isPost
                                ? $this->ctrl->rateSave($req)
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/discount/rate-save/(\d+)$#', $this->path, $m) =>
                            $isPost
                                ? $this->ctrl->rateSave($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/discount/rate-toggle/(\d+)$#', $this->path, $m) =>
                            $isPost
                                ? $this->ctrl->rateToggle($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/discount/rate-delete/(\d+)$#', $this->path, $m) =>
                            $isDelete
                                ? $this->ctrl->rateDelete($req->withAttribute('id', (int) $m[1]))
                                : $this->psr17->createResponse(405)
                                    ->withHeader('Allow', CommerceHtmxRouteDispatcher::ALLOW_POST_DELETE),
                        default => $this->psr17->createResponse(404),
                    };
                }
            }
        );
    }

    private function dispatchHtmxInventoryFieldRoutes(
        string $path,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->inventoryFieldsHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->inventoryFieldsHtmxController;
        $psr17 = $this->psr17Factory;

        return $this->processWithCsrfAndAuth(
            $request,
            new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private LineItemsSettingsHtmxController $ctrl,
                    private string $path,
                    private Psr17Factory $psr17
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $method = strtoupper($req->getMethod());
                    $isPost = $method === 'POST';
                    $isDelete = in_array($method, ['POST', 'DELETE'], true);

                    return match (true) {
                        (bool) preg_match('#^/htmx/line-item-fields/(\d+)/table$#', $this->path, $m) =>
                            $this->ctrl->table($req, (int) $m[1]),
                        (bool) preg_match('#^/htmx/line-item-fields/(\d+)/modal$#', $this->path, $m) =>
                            $this->ctrl->modal($req, (int) $m[1]),
                        (bool) preg_match('#^/htmx/line-item-fields/(\d+)/save$#', $this->path, $m) =>
                            $isPost
                                ? $this->ctrl->save($req, (int) $m[1])
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/line-item-fields/(\d+)/toggle/(\d+)$#', $this->path, $m) =>
                            $isPost
                                ? $this->ctrl->toggle($req, (int) $m[1], (int) $m[2])
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match('#^/htmx/line-item-fields/(\d+)/delete/(\d+)$#', $this->path, $m) =>
                            $isDelete
                                ? $this->ctrl->delete($req, (int) $m[1], (int) $m[2])
                                : $this->psr17->createResponse(405)
                                    ->withHeader('Allow', CommerceHtmxRouteDispatcher::ALLOW_POST_DELETE),
                        default => $this->psr17->createResponse(404),
                    };
                }
            }
        );
    }

    private function dispatchHtmxInventoryItemRoutes(
        string $path,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->inventoryItemsHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->inventoryItemsHtmxController;
        $psr17 = $this->psr17Factory;

        return $this->processWithCsrfAndAuth(
            $request,
            new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private LineItemsHtmxController $ctrl,
                    private string $path,
                    private Psr17Factory $psr17
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $isPost = strtoupper($req->getMethod()) === 'POST';

                    return match (true) {
                        (bool) preg_match('#^/htmx/line-items/([a-zA-Z0-9_-]+)/(\d+)/items$#', $this->path, $m) =>
                            $this->ctrl->items($req, (string) $m[1], (int) $m[2]),
                        (bool) preg_match(
                            '#^/htmx/line-items/([a-zA-Z0-9_-]+)/(\d+)/calculate$#',
                            $this->path,
                            $m
                        ) =>
                            $isPost
                                ? $this->ctrl->calculate($req, (string) $m[1], (int) $m[2])
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        (bool) preg_match(
                            '#^/htmx/line-items/([a-zA-Z0-9_-]+)/(\d+)/save-items$#',
                            $this->path,
                            $m
                        ) =>
                            $isPost
                                ? $this->ctrl->save($req, (string) $m[1], (int) $m[2])
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        default => $this->psr17->createResponse(404),
                    };
                }
            }
        );
    }

    private function dispatchHtmxDataMappingRoutes(
        string $path,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->dataMappingHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->dataMappingHtmxController;
        $psr17 = $this->psr17Factory;

        return $this->processWithCsrfAndAuth(
            $request,
            new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private DataMappingHtmxController $ctrl,
                    private string $path,
                    private Psr17Factory $psr17
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return match (true) {
                        $this->path === '/htmx/data-mapping/editor' => $this->ctrl->editor($req),
                        $this->path === '/htmx/data-mapping/save' =>
                            strtoupper($req->getMethod()) === 'POST'
                                ? $this->ctrl->save($req)
                                : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                        default => $this->psr17->createResponse(404),
                    };
                }
            }
        );
    }

    private function processWithCsrfAndAuth(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $authProtected = new class($this->authMiddleware, $handler) implements RequestHandlerInterface {
            public function __construct(
                private AuthenticatedOnlyMiddleware $authMiddleware,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->authMiddleware->process($req, $this->next);
            }
        };

        if ($this->csrfMiddleware !== null) {
            return $this->csrfMiddleware->process($request, $authProtected);
        }

        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $this->psr17Factory->createResponse(403);
        }

        return $authProtected->handle($request);
    }
}
