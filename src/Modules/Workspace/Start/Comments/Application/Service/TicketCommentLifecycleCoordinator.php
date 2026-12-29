<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\Service\RecordSyncAuditService;
use App\Core\Sync\Application\Service\SyncRecordIdMapperService;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Factory\CommentRepositoryFactory;
use App\Modules\Workspace\Support\Tickets\Application\Service\TicketSlaAndPendingLifecycleService;

/**
 * Coordinates author attribution and ticket SLA / cross-tier synchronization side effects
 * when conversational comments are posted from HTMX endpoints.
 *
 * Fail-closed: never instantiates bare `new PermissionGuard()`.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class TicketCommentLifecycleCoordinator
{
    public function __construct(
        private ?UniversalCrudService $crudService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?TierPrefixResolver $tierResolver = null,
        private ?TicketSlaAndPendingLifecycleService $slaService = null,
        private ?RecordSyncAuditService $syncAuditService = null,
        private ?CommentTargetMetadataRepositoryInterface $targetMetadataRepo = null,
    ) {
    }

    /**
     * Resolves display name of the comment author from impersonation or tier identity storage.
     */
    public function resolveActorAuthorName(PermissionContext $ctx): string
    {
        if ($ctx->isImpersonating() && trim($ctx->getRealUserName()) !== '') {
            return trim($ctx->getRealUserName());
        }

        $userId = $ctx->getAuditActorUserId();
        $metaRepo = $this->resolveMetadataRepository();
        $dbName = ($metaRepo !== null && $userId > 0)
            ? $metaRepo->findAuthorDisplayName($userId, $ctx->actorTierId)
            : '';

        return $dbName !== '' ? $dbName : 'User #' . $userId;
    }

    /**
     * Triggers Helpdesk customer SLA wakeup and cross-tier comment sync toggling when applicable.
     *
     * @param array<string, mixed> $parsed
     */
    public function handleTicketCommentSideEffects(
        string $module,
        int $ticketId,
        int $commentId,
        array $parsed,
        PermissionContext $ctx,
        bool $canEditParent,
    ): void {
        if ($module !== 'tickets' || $this->crudService === null) {
            return;
        }

        $pdo = $this->crudService->getPersistenceManager()->getPdo();
        $resolvedTier = ($this->tierResolver ?? new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $tierKey = $resolvedTier->profileName();

        if ($this->shouldWakeCustomerSla($tierKey, $ctx, $parsed)) {
            ($this->slaService ?? new TicketSlaAndPendingLifecycleService($pdo))
                ->onCustomerReplyOrInboundEmail($resolvedTier->moduleTable('tickets'), $ticketId);
        }

        if ($this->shouldEnableCommentSync($module, $tierKey, $ctx, $parsed, $canEditParent)) {
            $syncAudit = $this->syncAuditService ?? new RecordSyncAuditService(
                $pdo,
                new SyncRecordIdMapperService(new SqlSyncIdentityMapRepository($pdo), $pdo)
            );
            $syncAudit->toggleSyncFlag($tierKey, 'comments', $commentId, true);
        }
    }

    /** @param array<string, mixed> $parsed */
    public function shouldWakeCustomerSla(string $tierKey, PermissionContext $ctx, array $parsed): bool
    {
        $tier = AppTier::tryFromProfile($tierKey);

        return $tier !== null
            && $tier->hasCapability('company_isolation')
            && $ctx->actorTierId === $tier->tierId()
            && empty($parsed['is_internal']);
    }

    /** @param array<string, mixed> $parsed */
    public function shouldEnableCommentSync(
        string $module,
        string $tierKey,
        PermissionContext $ctx,
        array $parsed,
        bool $canEditParent,
    ): bool {
        if ($this->shouldWakeCustomerSla($tierKey, $ctx, $parsed)) {
            return true;
        }
        if ($this->permissionGuard === null) {
            return false;
        }

        return !empty($parsed['is_sync_enabled'])
            && empty($parsed['is_internal'])
            && $canEditParent
            && $this->permissionGuard->canAction($ctx, 'edit', $module);
    }

    private function resolveMetadataRepository(): ?CommentTargetMetadataRepositoryInterface
    {
        if ($this->targetMetadataRepo !== null) {
            return $this->targetMetadataRepo;
        }
        $pdo = $this->crudService?->getPersistenceManager()->getPdo();

        return CommentRepositoryFactory::createTargetMetadataRepository($pdo);
    }
}
