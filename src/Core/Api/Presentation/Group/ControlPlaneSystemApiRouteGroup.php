<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Asr\Presentation\Api\TinyAsrPackAndSyncApiController;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Presentation\Api\SystemSyncOutboxInboxApiController;
use App\Core\Sync\Vault\Presentation\Api\SystemVaultApiController;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiAuditAndRollbackController;
use App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiInspectorController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes System-Plane API Account Management, Inspector, OpenAPI Export, Sync Outbox/Inbox, and Compiler Rebuild.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class ControlPlaneSystemApiRouteGroup
{
    private const string PATH_HEALTH = '/api/v1/system/health';
    private const string PATH_REBUILD = '/api/v1/system/api-compiler/rebuild';
    private const string PATH_ACCOUNTS = '/api/v1/system/api-accounts';
    private const string PATH_SYNC_OUTBOX = '/api/v1/system/sync/outbox';
    private const string PATH_SYNC_INBOX = '/api/v1/system/sync/inbox';
    private const string PATH_SYNC_ACK = '/api/v1/system/sync/ack';
    private const string PATH_SYNC_MAIL_SERVERS = '/api/v1/system/mail-servers/sync';
    private const string PATH_SYNC_NEWSLETTER = '/api/v1/system/sync/newsletter';
    private const string PATH_SYNC_COMMERCE = '/api/v1/system/sync/commerce';
    private const string PATH_SYNC_VIEW_DEFAULTS = '/api/v1/system/sync/view-defaults';
    private const string PATH_VAULT_QUERY = '/api/v1/system/vault/query';
    private const string PATH_VAULT_VERIFY_GRANT = '/api/v1/system/vault/verify-grant';
    private const string PATH_VAULT_PUBLIC_FAQ = '/api/v1/system/vault/public-faq';
    private const string PATH_ASR_SYNC_PACK = '/api/v1/system/asr/sync-pack';

    public function __construct(
        private ResponseFactoryInterface $factory,
        private ?SystemApiInspectorController $inspectorApi = null,
        private ?SystemSyncOutboxInboxApiController $syncOutboxInboxApi = null,
        private ?SystemApiAuditAndRollbackController $auditRollbackApi = null,
        private ?SystemUpdatesApiRouteGroup $updatesRouteGroup = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?SystemVaultApiController $systemVaultApi = null,
        private ?TinyAsrPackAndSyncApiController $tinyAsrSyncApi = null,
    ) {
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        $method = strtoupper($req->getMethod());
        if ($path === self::PATH_HEALTH && $method === 'GET') {
            return (new ApiJsonResponder($this->factory))->success(['plane' => 'system', 'status' => 'ok']);
        }

        return $this->updatesRouteGroup?->route($path, $req, $ctx)
            ?? $this->routeSyncOutboxInbox($path, $method, $req)
            ?? $this->routeSystemVault($path, $method, $req)
            ?? $this->routeTinyAsrSync($path, $method, $req)
            ?? $this->routeInspectorEndpoints($path, $method, $req, $ctx);
    }

    private function routeSyncOutboxInbox(
        string $path,
        string $method,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        $syncPaths = [
            self::PATH_SYNC_OUTBOX,
            self::PATH_SYNC_INBOX,
            self::PATH_SYNC_ACK,
            self::PATH_SYNC_MAIL_SERVERS,
            self::PATH_SYNC_NEWSLETTER,
            self::PATH_SYNC_COMMERCE,
            self::PATH_SYNC_VIEW_DEFAULTS,
        ];
        if ($this->syncOutboxInboxApi === null || !in_array($path, $syncPaths, true)) {
            return null;
        }
        if (!$this->isAuthorizedForSyncPlane($req)) {
            return (new ApiJsonResponder($this->factory))->error(
                'Forbidden: System sync plane requires verified Panel S2S transport.',
                403,
                null,
                null,
                $req
            );
        }

        return match (true) {
            $path === self::PATH_SYNC_OUTBOX && $method === 'GET' => $this->syncOutboxInboxApi->pullOutbox($req),
            $path === self::PATH_SYNC_INBOX && $method === 'POST' => $this->syncOutboxInboxApi->pushInbox($req),
            $path === self::PATH_SYNC_ACK && $method === 'POST'
                => $this->syncOutboxInboxApi->acknowledgeOutbox($req),
            $path === self::PATH_SYNC_MAIL_SERVERS && $method === 'PUT'
                => $this->syncOutboxInboxApi->syncMailServer($req),
            $path === self::PATH_SYNC_NEWSLETTER && $method === 'GET'
                => $this->syncOutboxInboxApi->pullNewsletter($req),
            $path === self::PATH_SYNC_NEWSLETTER && $method === 'PUT'
                => $this->syncOutboxInboxApi->syncNewsletter($req),
            $path === self::PATH_SYNC_COMMERCE && $method === 'GET'
                => $this->syncOutboxInboxApi->pullCommerce($req),
            $path === self::PATH_SYNC_COMMERCE && $method === 'PUT'
                => $this->syncOutboxInboxApi->syncCommerce($req),
            $path === self::PATH_SYNC_VIEW_DEFAULTS && $method === 'PUT'
                => $this->syncOutboxInboxApi->syncViewDefaults($req),
            default => null,
        };
    }

    private function routeSystemVault(string $path, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        $vaultPaths = [self::PATH_VAULT_QUERY, self::PATH_VAULT_VERIFY_GRANT, self::PATH_VAULT_PUBLIC_FAQ];
        if ($this->systemVaultApi === null || !in_array($path, $vaultPaths, true)) {
            return null;
        }
        if (!$this->isAuthorizedForSyncPlane($req)) {
            return (new ApiJsonResponder($this->factory))->error(
                'Forbidden: System vault plane requires verified Panel S2S transport.',
                403,
                null,
                null,
                $req
            );
        }

        return match (true) {
            $path === self::PATH_VAULT_QUERY && $method === 'POST' => $this->systemVaultApi->queryCustomerVault($req),
            $path === self::PATH_VAULT_VERIFY_GRANT && $method === 'POST'
                => $this->systemVaultApi->verifyShareGrant($req),
            $path === self::PATH_VAULT_PUBLIC_FAQ && $method === 'GET'
                => $this->systemVaultApi->listPublicProductFaq($req),
            default => null,
        };
    }

    private function routeTinyAsrSync(string $path, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->tinyAsrSyncApi === null || $path !== self::PATH_ASR_SYNC_PACK || $method !== 'POST') {
            return null;
        }
        if (!$this->isAuthorizedForSyncPlane($req)) {
            return (new ApiJsonResponder($this->factory))->error(
                'Forbidden: System ASR sync plane requires verified Panel S2S transport.',
                403,
                null,
                null,
                $req
            );
        }

        return $this->tinyAsrSyncApi->receiveSystemSync($req);
    }

    private function isAuthorizedForSyncPlane(ServerRequestInterface $req): bool
    {
        if ($req->getAttribute('actor_token_verified') === true) {
            return false;
        }
        $issuer = $req->getAttribute('issuer_tier');
        $isPanelIssuer = $issuer === AppTier::panel() || $issuer === AppTier::panel()->value;
        if (
            $isPanelIssuer
            && ($req->getAttribute('tier_signature_verified') === true
                || $req->getAttribute('internal_subrequest') === true)
        ) {
            return true;
        }
        $scopes = $req->getAttribute('scopes');
        $scopeList = is_array($scopes) ? $scopes : [];
        $hasSyncScope = in_array('system', $scopeList, true) || in_array('cluster:sync', $scopeList, true);
        $actorTierId = (int) $req->getAttribute('actor_tier_id', 0);
        $apiKey = $req->getAttribute('api_key');
        $isTrustedSystemKey = $apiKey === null
            || ($apiKey instanceof ApiKey && $apiKey->isSystemAccount && $apiKey->apiPlane === ApiPlane::System);

        return $req->getAttribute('auth_type') === 'token'
            && $actorTierId === AppTier::panel()->tierId()
            && $hasSyncScope
            && $isTrustedSystemKey;
    }

    private function routeInspectorEndpoints(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->inspectorApi === null || ($this->permissionGuard === null && $path === self::PATH_REBUILD)) {
            return null;
        }

        return match (true) {
            $path === self::PATH_REBUILD && $method === 'POST'
                => $this->inspectorApi->rebuildTierManifest($req, $ctx),
            $path === self::PATH_ACCOUNTS && $method === 'GET'
                => $this->inspectorApi->listAccounts($req, $ctx),
            $path === self::PATH_ACCOUNTS && $method === 'POST'
                => $this->inspectorApi->provisionAccount($req, $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->inspectorApi->deleteAccount($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/rotate-secret$#', $path, $m) && $method === 'POST'
                => $this->inspectorApi->rotateSecret($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/inspector$#', $path, $m) && $method === 'GET'
                => $this->inspectorApi->inspectAccount($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/openapi\.json$#', $path, $m) && $method === 'GET'
                => $this->inspectorApi->exportAccountOpenApi($req, (int) $m[1], $ctx),
            $path === '/api/v1/system/api-accounts/options' && $method === 'GET'
                => $this->auditRollbackApi?->listTierBindingOptions($req, $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/versions$#', $path, $m) && $method === 'GET'
                => $this->auditRollbackApi?->listVersions($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/rollback$#', $path, $m) && $method === 'POST'
                => $this->auditRollbackApi?->rollbackVersion($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/system/api-accounts/(\d+)/logs$#', $path, $m) && $method === 'GET'
                => $this->auditRollbackApi?->listAccountLogs($req, (int) $m[1], $ctx),
            default => null,
        };
    }
}
