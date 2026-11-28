<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Presentation\Web\SsoWebController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Domain route dispatcher handling browser OIDC 1.0 & SAML 2.0 ceremonies
 * (`/{tier}/auth/sso/{slug}/{redirect,callback,acs,slo,metadata.xml}`).
 */
final readonly class SsoWebRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_PATTERN =
        '#^/(?:(?:panel|helpdesk|crm|shop)/)?auth/sso/([a-z0-9][a-z0-9\-_]{1,62})/'
        . '(redirect|callback|acs|slo|metadata\.xml)$#';

    public function __construct(
        private ?SsoWebController $ssoWebController,
        private ResponseFactoryInterface $responseFactory
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return preg_match(self::ROUTE_PATTERN, $path) === 1;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (preg_match(self::ROUTE_PATTERN, $path, $m) !== 1) {
            return null;
        }
        if ($this->ssoWebController === null) {
            return $this->responseFactory->createResponse(404);
        }

        $slug = $m[1];
        $action = $m[2];
        $method = strtoupper($request->getMethod());
        $throttled = $action !== 'metadata.xml'
            ? \App\Core\Security\Http\WebRouteRateLimiter::checkOrReject(
                $request,
                $this->responseFactory,
                'web_sso_' . $action,
                20
            )
            : null;

        return $throttled ?? match ($action) {
            'redirect'     => $method === 'GET'
                ? $this->ssoWebController->redirectToIdp($request, $slug)
                : $this->methodNotAllowed('GET'),
            'callback'     => $method === 'GET'
                ? $this->ssoWebController->oidcCallback($request, $slug)
                : $this->methodNotAllowed('GET'),
            'acs'          => $method === 'POST'
                ? $this->ssoWebController->samlAcs($request, $slug)
                : $this->methodNotAllowed('POST'),
            'slo'          => in_array($method, ['GET', 'POST'], true)
                ? $this->ssoWebController->samlSlo($request, $slug)
                : $this->methodNotAllowed('GET, POST'),
            default        => $method === 'GET'
                ? $this->ssoWebController->metadataXml($request, $slug)
                : $this->methodNotAllowed('GET'),
        };
    }

    private function methodNotAllowed(string $allow): ResponseInterface
    {
        return $this->responseFactory->createResponse(405)->withHeader('Allow', $allow);
    }
}
