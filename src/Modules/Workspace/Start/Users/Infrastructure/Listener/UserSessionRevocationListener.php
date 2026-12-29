<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserSessionRepository;

/**
 * PSR-14 Event Listener for User Account Security and Session Revocation.
 *
 * Implements OWASP ASVS 5 (V3.4.1, V3.4.2, V3.4.4, V3.4.5) and NIST SP 800-63B Section 7.3:
 * Automatically terminates all active concurrent sessions within the target tier
 * when a user record is deactivated, suspended, archived, deleted, or when critical credentials
 * and role privileges change.
 *
 * @package App\Modules\Workspace\Start\Users\Infrastructure\Listener
 */
final readonly class UserSessionRevocationListener
{
    private const array IDENTITY_MODULES = [
        'system_users',
        'users',
    ];

    public function __construct(
        private SqlUserSessionRepository $sessionRepository
    ) {
    }

    /**
     * Handles RecordUpdatedEvent and invalidates sessions if security-critical attributes changed.
     */
    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        if (!$this->isIdentityModule($event->moduleName)) {
            return;
        }

        if ($this->shouldRevokeOnUpdate($event->diff)) {
            $this->revokeSessionsForModule($event->moduleName, $event->recordId);
        }
    }

    /**
     * Handles RecordDeletedEvent and terminates all active sessions for the deleted user.
     */
    public function onRecordDeleted(RecordDeletedEvent $event): void
    {
        if (!$this->isIdentityModule($event->moduleName)) {
            return;
        }

        $this->revokeSessionsForModule($event->moduleName, $event->recordId);
    }

    private function revokeSessionsForModule(string $moduleName, int $recordId): void
    {
        $targetTier = $this->resolveModuleTier($moduleName);
        if ($targetTier !== null) {
            $this->sessionRepository->forTier($targetTier)->revokeAllUserSessions($recordId, false);
            return;
        }

        $this->sessionRepository->revokeAllUserSessions($recordId, false);
    }

    private function resolveModuleTier(string $moduleName): ?AppTier
    {
        if (str_contains($moduleName, '.')) {
            return AppTier::tryFromProfile(explode('.', $moduleName, 2)[0]);
        }

        return null;
    }

    private function isIdentityModule(string $moduleName): bool
    {
        $base = str_contains($moduleName, '.') ? explode('.', $moduleName, 2)[1] : $moduleName;

        return in_array($base, self::IDENTITY_MODULES, true);
    }

    /**
     * Evaluates whether the diff contains security attribute changes requiring session termination.
     *
     * @param array<string, array{old: mixed, new: mixed}> $diff
     */
    private function shouldRevokeOnUpdate(array $diff): bool
    {
        if (isset($diff['special_access'])) {
            $newVal = (int) ($diff['special_access']['new'] ?? 0);
            if ($newVal !== 1) {
                return true;
            }
        }

        if (isset($diff['status'])) {
            $newStatus = strtolower((string) ($diff['status']['new'] ?? ''));
            if ($newStatus !== 'active' && $newStatus !== '') {
                return true;
            }
        }

        return isset($diff['password_hash'])
            || isset($diff['password'])
            || isset($diff['profile_id'])
            || isset($diff['access_id'])
            || isset($diff['role'])
            || isset($diff['is_superuser'])
            || isset($diff['auth_mode'])
            || isset($diff['is_mfa_enabled']);
    }
}
