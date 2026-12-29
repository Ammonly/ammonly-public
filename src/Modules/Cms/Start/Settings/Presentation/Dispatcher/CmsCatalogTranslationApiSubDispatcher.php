<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Presentation\Api\CmsCatalogTranslationApiController;
use Closure;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};

/**
 * Sub-dispatcher routing authenticated & signed Control-Plane `1:M` catalog translation endpoints:
 * `/api/v1/cms/products/{id}/translations*` and `/api/v1/cms/services/{id}/translations*`.
 */
final readonly class CmsCatalogTranslationApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $withCsrf
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $withRateLimit
     */
    public function __construct(
        private ?CmsCatalogTranslationApiController $translationApi,
        private Closure $withCsrf,
        private Closure $withRateLimit,
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->translationApi;
        if ($ctrl === null || !str_contains($path, '/translations')) {
            return null;
        }
        $readResponse = $method === 'GET' ? $this->dispatchRead($ctrl, $path, $request) : null;
        if ($readResponse !== null) {
            return $readResponse;
        }

        return in_array($method, ['PUT', 'DELETE'], true)
            ? $this->dispatchWrite($ctrl, $path, $method, $request)
            : null;
    }

    private function dispatchRead(
        CmsCatalogTranslationApiController $ctrl, string $path, ServerRequestInterface $request
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/cms/products/(\d+)/translations$#', $path, $m) === 1) {
            return $ctrl->listProductTranslations($request, (int) $m[1]);
        }
        if (preg_match('#^/api/v1/cms/services/(\d+)/translations$#', $path, $m) === 1) {
            return $ctrl->listServiceTranslations($request, (int) $m[1]);
        }

        return null;
    }

    private function dispatchWrite(
        CmsCatalogTranslationApiController $ctrl, string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/cms/products/(\d+)/translations/([a-zA-Z0-9_-]+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            $lang = $m[2];
            return $this->runWrite($request, 'shop_prod_trans_write', static fn(ServerRequestInterface $r) =>
                $method === 'PUT'
                    ? $ctrl->upsertProductTranslation($r, $id, $lang)
                    : $ctrl->deleteProductTranslation($r, $id, $lang)
            );
        }
        if (preg_match('#^/api/v1/cms/services/(\d+)/translations/([a-zA-Z0-9_-]+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            $lang = $m[2];
            return $this->runWrite($request, 'shop_serv_trans_write', static fn(ServerRequestInterface $r) =>
                $method === 'PUT'
                    ? $ctrl->upsertServiceTranslation($r, $id, $lang)
                    : $ctrl->deleteServiceTranslation($r, $id, $lang)
            );
        }

        return null;
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function runWrite(ServerRequestInterface $request, string $scope, Closure $action): ResponseInterface
    {
        $needsLocalCsrf = $request->getAttribute('auth_type') === null
            && $request->getAttribute('tier_signature_verified') !== true
            && $request->getAttribute('internal_subrequest') !== true;
        $limited = fn(ServerRequestInterface $r): ResponseInterface =>
            ($this->withRateLimit)($r, $scope, 60, $action);

        return $needsLocalCsrf ? ($this->withCsrf)($request, $limited) : $limited($request);
    }
}
