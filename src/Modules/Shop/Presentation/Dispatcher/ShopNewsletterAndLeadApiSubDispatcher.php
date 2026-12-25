<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Forms\Presentation\Api\ShopB2bLeadModalApiController;
use App\Modules\Shop\Forms\Presentation\Api\ShopCmsFormApiController;
use App\Modules\Shop\Newsletter\Presentation\Api\ShopNewsletterApiController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sub-dispatcher routing `/api/v1/shop/newsletter/*` and `/api/v1/shop/lead-inquiry/submit`
 * with CSRF protection and per-bucket rate limiting.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopNewsletterAndLeadApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $withCsrf
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $withRateLimit
     */
    public function __construct(
        private ?ShopNewsletterApiController $newsletterApiController,
        private ?ShopB2bLeadModalApiController $leadApiController,
        private Closure $withCsrf,
        private Closure $withRateLimit,
        private ?ShopCmsFormApiController $cmsFormApiController = null,
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($method !== 'POST') {
            return null;
        }

        $spec = $this->resolveRouteSpec($path);
        if ($spec === null) {
            return null;
        }
        [$bucket, $limit, $handler] = $spec;

        return ($this->withCsrf)(
            $request,
            fn(ServerRequestInterface $req): ResponseInterface => ($this->withRateLimit)(
                $req,
                $bucket,
                $limit,
                $handler
            )
        );
    }

    /**
     * @return array{0: string, 1: int, 2: Closure(ServerRequestInterface): ResponseInterface}|null
     */
    private function resolveRouteSpec(string $path): ?array
    {
        $formOrLead = $this->resolveFormOrLeadSpec($path);
        if ($formOrLead !== null || $this->newsletterApiController === null) {
            return $formOrLead;
        }
        $ctrl = $this->newsletterApiController;

        return match ($path) {
            '/api/v1/shop/newsletter/subscribe'   => ['shop_nl_sub', 15, $ctrl->subscribe(...)],
            '/api/v1/shop/newsletter/confirm'     => ['shop_nl_confirm', 20, $ctrl->confirm(...)],
            '/api/v1/shop/newsletter/unsubscribe' => ['shop_nl_unsub', 20, $ctrl->unsubscribe(...)],
            default                               => null,
        };
    }

    /**
     * @return array{0: string, 1: int, 2: Closure(ServerRequestInterface): ResponseInterface}|null
     */
    private function resolveFormOrLeadSpec(string $path): ?array
    {
        if ($path === '/api/v1/shop/lead-inquiry/submit' && $this->leadApiController !== null) {
            return ['shop_lead_sub', 15, $this->leadApiController->submit(...)];
        }
        if (
            $this->cmsFormApiController === null
            || preg_match('#^/api/v1/shop/forms/([a-zA-Z0-9_-]{1,128})/submit$#', $path, $m) !== 1
        ) {
            return null;
        }
        $slug = $m[1];
        $formCtrl = $this->cmsFormApiController;

        return [
            'shop_cms_form_' . $slug,
            15,
            static fn(ServerRequestInterface $r): ResponseInterface => $formCtrl->submit($r, $slug),
        ];
    }
}
