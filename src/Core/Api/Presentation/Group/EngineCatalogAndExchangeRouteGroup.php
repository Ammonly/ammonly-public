<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Presentation\Api\DataExchangeApiController;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes Central Engine Picklist Values, Language Translations, and Data Exchange (Import/Export) endpoints.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineCatalogAndExchangeRouteGroup
{
    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?PicklistValuesApiController $picklistValuesApi = null,
        private ?LanguageTranslationsApiController $languageTranslationsApi = null,
        private ?DataExchangeApiController $dataExchangeApi = null,
        ?ResponseFactoryInterface $factory = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routePicklistAndLanguageEndpoints($path, $req, $ctx)
            ?? $this->routeDataExchangeEndpoints($path, $req, $ctx);
    }

    private function routePicklistAndLanguageEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return match (true) {
            (bool) preg_match('#^/api/v1/engine/system_picklists/(\d+)/values/reorder$#', $path, $m)
                => $this->picklistValuesApi?->reorder($req, (int) $m[1], null, $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/system_picklists/(\d+)/values/(\d+)$#', $path, $m)
                => match ($req->getMethod()) {
                    'PUT'    => $this->picklistValuesApi?->update($req, (int) $m[1], (int) $m[2], null, null, $ctx)
                        ?? $this->factory->createResponse(404),
                    'DELETE' => $this->picklistValuesApi?->delete($req, (int) $m[1], (int) $m[2], null, null, $ctx)
                        ?? $this->factory->createResponse(404),
                    default  => $this->factory->createResponse(405),
                },
            (bool) preg_match('#^/api/v1/engine/system_picklists/(\d+)/values$#', $path, $m)
                => match ($req->getMethod()) {
                    'GET'   => $this->picklistValuesApi?->list((int) $m[1], null, $req, $ctx)
                        ?? $this->factory->createResponse(404),
                    'POST'  => $this->picklistValuesApi?->create($req, (int) $m[1], $ctx)
                        ?? $this->factory->createResponse(404),
                    default => $this->factory->createResponse(405),
                },
            (bool) preg_match('#^/api/v1/(?:engine/system_|system/)languages/(\d+)/translations/(\d+)$#', $path, $m)
                => match ($req->getMethod()) {
                    'PUT'    => $this->languageTranslationsApi?->update($req, (int) $m[1], (int) $m[2], $ctx)
                        ?? $this->factory->createResponse(404),
                    'DELETE' => $this->languageTranslationsApi?->delete((int) $m[1], (int) $m[2], $req, $ctx)
                        ?? $this->factory->createResponse(404),
                    default  => $this->factory->createResponse(405),
                },
            (bool) preg_match('#^/api/v1/(?:engine/system_|system/)languages/(\d+)/translations$#', $path, $m)
                => match ($req->getMethod()) {
                    'GET'    => $this->languageTranslationsApi?->list($req, (int) $m[1], $ctx)
                        ?? $this->factory->createResponse(404),
                    'POST'   => $this->languageTranslationsApi?->create($req, (int) $m[1], $ctx)
                        ?? $this->factory->createResponse(404),
                    default  => $this->factory->createResponse(405),
                },
            default => null,
        };
    }

    private function routeDataExchangeEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return match (true) {
            (bool) (preg_match('#^/api/v1/engine/([a-zA-Z0-9_-]+)/export$#', $path, $m)
                && $req->getMethod() === 'POST')
                => $this->dataExchangeApi?->actionExport($req, $m[1], $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) (preg_match('#^/api/v1/engine/([a-zA-Z0-9_-]+)/import/analyze$#', $path, $m)
                && $req->getMethod() === 'POST')
                => $this->dataExchangeApi?->actionAnalyze($req, $m[1], $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) (preg_match('#^/api/v1/engine/([a-zA-Z0-9_-]+)/import/execute$#', $path, $m)
                && $req->getMethod() === 'POST')
                => $this->dataExchangeApi?->actionExecuteImport($req, $m[1], $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) (preg_match('#^/api/v1/engine/([a-zA-Z0-9_-]+)/import/jobs/(\d+)$#', $path, $m)
                && $req->getMethod() === 'GET')
                => $this->dataExchangeApi?->actionJobStatus($m[1], (int) $m[2], $ctx)
                    ?? $this->factory->createResponse(404),
            default => null,
        };
    }
}
