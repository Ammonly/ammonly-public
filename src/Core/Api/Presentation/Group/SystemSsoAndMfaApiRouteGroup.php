<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Presentation\Api\SudoApiController;
use App\Modules\Panel\Security\SsoProviders\Presentation\Api\SsoProviderManagementApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\MfaApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\WebAuthnApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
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
    private const string PATH_SUDO_VERIFY = '/api/v1/security/sudo/verify';
    private const string PATH_SUDO_STATUS = '/api/v1/security/sudo/status';
    private const string PATH_SUDO_DROP = '/api/v1/security/sudo/drop';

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
            [self::PATH_SUDO_VERIFY, 'POST'] => $this->sudoApi?->verify($req) ?? $this->notFound($req),
            [self::PATH_SUDO_STATUS, 'GET']  => $this->sudoApi?->status($req) ?? $this->notFound($req),
            [self::PATH_SUDO_DROP, 'POST']   => $this->sudoApi?->drop($req) ?? $this->notFound($req),
            default => $this->sudoMethodNotAllowed($path, $req),
        };
    }

    private function routeUserMfaAndWebAuthn(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        $method = strtoupper($req->getMethod());

        return match (true) {
            $path === '/api/v1/user/mfa/recovery-codes/regenerate' && $method === 'POST'
                => $this->mfaApi?->regenerateRecoveryCodes($req) ?? $this->notFound($req),
            $path === '/api/v1/user/webauthn/credentials' && $method === 'GET'
                => $this->webAuthnApi?->listCredentials($req) ?? $this->notFound($req),
            $path === '/api/v1/user/webauthn/register/options' && $method === 'POST'
                => $this->webAuthnApi?->registerOptions($req) ?? $this->notFound($req),
            $path === '/api/v1/user/webauthn/register/verify' && $method === 'POST'
                => $this->webAuthnApi?->registerVerify($req) ?? $this->notFound($req),
            (bool) preg_match('#^/api/v1/user/webauthn/credentials/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->webAuthnApi?->revokeCredential($req, (int) $m[1]) ?? $this->notFound($req),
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
                'GET'   => $this->ssoAdminApi?->list($req, $ctx) ?? $this->notFound($req),
                'POST'  => $this->ssoAdminApi?->create($req, $ctx) ?? $this->notFound($req),
                default => null,
            };
        }

        if (preg_match('#^/api/v1/system/sso-providers/(\d+)(/test)?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            $suffix = $m[2] ?? '';

            return match ([$suffix, $method]) {
                ['', 'GET']       => $this->ssoAdminApi?->detail($req, $id, $ctx) ?? $this->notFound($req),
                ['', 'PUT']       => $this->ssoAdminApi?->update($req, $id, $ctx) ?? $this->notFound($req),
                ['', 'DELETE']    => $this->ssoAdminApi?->delete($req, $id, $ctx) ?? $this->notFound($req),
                ['/test', 'POST'] => $this->ssoAdminApi?->testConnection($req, $id, $ctx) ?? $this->notFound($req),
                default           => null,
            };
        }

        return null;
    }

    private function notFound(ServerRequestInterface $req): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))->error('Resource not found.', 404, null, 'NOT_FOUND', $req);
    }

    private function sudoMethodNotAllowed(string $path, ServerRequestInterface $req): ResponseInterface
    {
        if (!in_array($path, [self::PATH_SUDO_VERIFY, self::PATH_SUDO_STATUS, self::PATH_SUDO_DROP], true)) {
            return $this->notFound($req);
        }
        $allow = $path === self::PATH_SUDO_STATUS ? 'GET' : 'POST';

        return (new ApiJsonResponder($this->factory))
            ->error('Method not allowed.', 405, null, 'METHOD_NOT_ALLOWED', $req)
            ->withHeader('Allow', $allow);
    }
}
