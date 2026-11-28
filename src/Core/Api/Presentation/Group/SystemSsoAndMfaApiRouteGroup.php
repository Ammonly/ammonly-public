<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Presentation\Api\SudoApiController;
use App\Modules\Security\Presentation\Api\SsoProviderManagementApiController;
use App\Modules\User\Presentation\Api\MfaApiController;
use App\Modules\User\Presentation\Api\WebAuthnApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes authenticated REST API v1 endpoints for Step-Up Sudo Mode, MFA recovery code regeneration,
 * FIDO2/WebAuthn passkey management, and Panel SSO provider administration.
 */
final readonly class SystemSsoAndMfaApiRouteGroup
{
    private const string PATH_SSO_PROVIDERS = '/api/v1/system/sso-providers';

    public function __construct(
        private ?MfaApiController $mfaApi,
        private ?WebAuthnApiController $webAuthnApi,
        private ?SsoProviderManagementApiController $ssoAdminApi,
        private ResponseFactoryInterface $factory,
        private ?SudoApiController $sudoApi = null,
    ) {
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeSudoEndpoints($path, $req)
            ?? $this->routeUserMfaAndWebAuthn($path, $req)
            ?? $this->routeSystemSsoProviders($path, $req, $ctx);
    }

    private function routeSudoEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if (!str_starts_with($path, '/api/v1/security/sudo/')) {
            return null;
        }
        $method = strtoupper($req->getMethod());

        return match ([$path, $method]) {
            ['/api/v1/security/sudo/verify', 'POST'] => $this->sudoApi?->verify($req)
                ?? $this->factory->createResponse(404),
            ['/api/v1/security/sudo/status', 'GET']  => $this->sudoApi?->status($req)
                ?? $this->factory->createResponse(404),
            ['/api/v1/security/sudo/drop', 'POST']   => $this->sudoApi?->drop($req)
                ?? $this->factory->createResponse(404),
            default => $this->factory->createResponse(405),
        };
    }

    private function routeUserMfaAndWebAuthn(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        $method = strtoupper($req->getMethod());

        return match (true) {
            $path === '/api/v1/user/mfa/recovery-codes/regenerate' && $method === 'POST'
                => $this->mfaApi?->regenerateRecoveryCodes($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/user/webauthn/credentials' && $method === 'GET'
                => $this->webAuthnApi?->listCredentials($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/user/webauthn/register/options' && $method === 'POST'
                => $this->webAuthnApi?->registerOptions($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/user/webauthn/register/verify' && $method === 'POST'
                => $this->webAuthnApi?->registerVerify($req) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/user/webauthn/credentials/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->webAuthnApi?->revokeCredential($req, (int) $m[1]) ?? $this->factory->createResponse(404),
            default => null,
        };
    }

    private function routeSystemSsoProviders(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        $method = strtoupper($req->getMethod());

        if ($path === self::PATH_SSO_PROVIDERS) {
            return match ($method) {
                'GET'   => $this->ssoAdminApi?->list($req, $ctx) ?? $this->factory->createResponse(404),
                'POST'  => $this->ssoAdminApi?->create($req, $ctx) ?? $this->factory->createResponse(404),
                default => null,
            };
        }

        if (preg_match('#^/api/v1/system/sso-providers/(\d+)(/test)?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            $suffix = $m[2] ?? '';

            return match ([$suffix, $method]) {
                ['', 'GET']      => $this->ssoAdminApi?->detail($req, $id, $ctx) ?? $this->factory->createResponse(404),
                ['', 'PUT']      => $this->ssoAdminApi?->update($req, $id, $ctx) ?? $this->factory->createResponse(404),
                ['', 'DELETE']   => $this->ssoAdminApi?->delete($req, $id, $ctx) ?? $this->factory->createResponse(404),
                ['/test', 'POST'] => $this->ssoAdminApi?->testConnection($req, $id, $ctx)
                    ?? $this->factory->createResponse(404),
                default => null,
            };
        }

        return null;
    }
}
