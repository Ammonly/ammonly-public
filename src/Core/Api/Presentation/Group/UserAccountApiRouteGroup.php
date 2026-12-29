<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Preference\Presentation\Api\UserPreferencesApiController;
use App\Modules\Panel\Start\Notifications\Presentation\Api\UserNotificationsApiController;
use App\Modules\Panel\Automation\Queue\Presentation\Api\UserTasksApiController;
use App\Modules\Workspace\Desk\Dav\Presentation\Api\DavDeviceApiController;
use App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api\BrowserExtensionApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\MfaApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\UserProfileApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes authenticated user self-service endpoints: Preferences, Profile, DAV Devices, Browser Extension, and MFA.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class UserAccountApiRouteGroup
{
    private const string PATH_USER_PREFERENCES = '/api/v1/user/preferences';
    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?UserPreferencesApiController $preferencesApi = null,
        private ?UserProfileApiController $userProfileApi = null,
        private ?DavDeviceApiController $davDeviceApi = null,
        private ?MfaApiController $mfaApi = null,
        private ?BrowserExtensionApiController $browserExtensionApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?UserTasksApiController $userTasksApi = null,
        private ?UserNotificationsApiController $userNotificationsApi = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $context): ?ResponseInterface
    {
        return $this->routeUserEndpoints($path, $req, $context)
            ?? $this->routeDeviceAndMfaEndpoints($path, $req)
            ?? $this->routeBrowserExtensionEndpoints($path, $req);
    }

    private function routeUserEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        return match (true) {
            $path === self::PATH_USER_PREFERENCES && $req->getMethod() === 'GET'
                => $this->preferencesApi?->list($req),
            $path === self::PATH_USER_PREFERENCES && $req->getMethod() === 'POST'
                => $this->preferencesApi?->save($req),
            $path === self::PATH_USER_PREFERENCES && $req->getMethod() === 'DELETE'
                => $this->preferencesApi?->reset($req),
            $path === '/api/v1/user/preferences/clear-my-cache' && $req->getMethod() === 'POST'
                => $this->preferencesApi?->clearMyCache($req),
            $path === '/api/v1/user/preferences/bulk-reset' && $req->getMethod() === 'POST'
                => $this->preferencesApi?->bulkReset($req, $context),
            (bool) preg_match('#^/api/v1/user/preferences/(\d+)/reset$#', $path, $m) && $req->getMethod() === 'POST'
                => $this->preferencesApi?->resetUser($req, (int) $m[1], $context),
            (bool) preg_match('#^/api/v1/user/preferences/([a-zA-Z0-9_.-]+)$#', $path, $m)
                => $this->preferencesApi?->get($req, $m[1]),
            $path === '/api/v1/user/profile' && $req->getMethod() === 'GET'
                => $this->userProfileApi?->getProfile($req),
            $path === '/api/v1/user/change-password' && $req->getMethod() === 'POST'
                => $this->userProfileApi?->changePassword($req),
            $path === '/api/v1/user/avatar' && $req->getMethod() === 'POST'
                => $this->userProfileApi?->updateAvatar($req),
            $path === '/api/v1/user/pinned-menu' && $req->getMethod() === 'POST'
                => $this->userProfileApi?->updatePinnedMenu($req),
            $path === '/api/v1/user/tasks' && $req->getMethod() === 'GET'
                => $this->userTasksApi?->listTasks($req),
            $path === '/api/v1/user/notifications' && $req->getMethod() === 'GET'
                => $this->userNotificationsApi?->listNotifications($req),
            $path === '/api/v1/user/notifications/read' && $req->getMethod() === 'POST'
                => $this->userNotificationsApi?->markReadApi($req),
            $path === '/api/v1/user/notifications/read-all' && $req->getMethod() === 'POST'
                => $this->userNotificationsApi?->markAllReadApi($req),
            default => null,
        };
    }

    private function routeDeviceAndMfaEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        return match (true) {
            $path === '/api/v1/dav/devices' && $req->getMethod() === 'GET'
                => $this->davDeviceApi?->listDevices($req),
            $path === '/api/v1/dav/devices' && $req->getMethod() === 'POST'
                => $this->davDeviceApi?->createDevice($req),
            (bool) preg_match('#^/api/v1/dav/devices/(\d+)$#', $path, $m) && $req->getMethod() === 'DELETE'
                => $this->davDeviceApi?->deleteDevice($req, (int) $m[1]),
            $path === '/api/v1/user/mfa/devices' && $req->getMethod() === 'GET'
                => $this->mfaApi?->listDevices($req),
            $path === '/api/v1/user/mfa/enroll' && $req->getMethod() === 'POST'
                => $this->mfaApi?->enrollDevice($req),
            $path === '/api/v1/user/mfa/confirm' && $req->getMethod() === 'POST'
                => $this->mfaApi?->confirmDevice($req),
            $path === '/api/v1/user/mfa/revoke' && $req->getMethod() === 'POST'
                => $this->mfaApi?->revokeDevice($req),
            $path === '/api/v1/user/mfa/default' && $req->getMethod() === 'POST'
                => $this->mfaApi?->setDefaultDevice($req),
            default => null,
        };
    }

    private function routeBrowserExtensionEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if (!str_starts_with($path, '/api/v1/user/browser-extension/')) {
            return null;
        }
        if ($this->browserExtensionApi === null) {
            return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($this->factory))
                ->error('Feature unavailable.', 403, null, 'FORBIDDEN', $req);
        }

        $method = $req->getMethod();

        return match (true) {
            $path === '/api/v1/user/browser-extension/status' && $method === 'GET'
                => $this->browserExtensionApi->status($req),
            $path === '/api/v1/user/browser-extension/pair' && $method === 'POST'
                => $this->browserExtensionApi->createPairing($req),
            $path === '/api/v1/user/browser-extension/xpi' && $method === 'GET'
                => $this->browserExtensionApi->downloadUniversalXpi($req),
            (bool) preg_match('#^/api/v1/user/browser-extension/download/([a-zA-Z\d_-]{8,64})$#', $path, $m)
                && $method === 'GET'
                => $this->browserExtensionApi->downloadPackage($req, $m[1]),
            (bool) preg_match('#^/api/v1/user/browser-extension/pairings/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->browserExtensionApi->revokePairing($req, (int) $m[1]),
            $path === '/api/v1/user/browser-extension/verify-handshake' && $method === 'POST'
                => $this->browserExtensionApi->verifyHandshake($req),
            $path === '/api/v1/user/browser-extension/import-contacts' && $method === 'POST'
                => $this->browserExtensionApi->importContacts($req),
            $path === '/api/v1/user/browser-extension/authorize-purge' && $method === 'POST'
                => $this->browserExtensionApi->authorizePurge($req),
            $path === '/api/v1/user/browser-extension/ai-enrich' && $method === 'POST'
                => $this->browserExtensionApi->enrichBatch($req),
            $path === '/api/v1/user/browser-extension/vision-ocr' && $method === 'POST'
                => $this->browserExtensionApi->extractVisionOcr($req),
            default => null,
        };
    }
}
