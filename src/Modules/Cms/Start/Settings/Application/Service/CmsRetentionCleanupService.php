<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Modules\Cms\Start\Settings\Domain\Model\CmsRetentionPolicy;
use App\Modules\Cms\Start\Settings\Domain\Repository\CmsRetentionCleanupRepositoryInterface;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsRetentionCleanupRepository;
use PDO;

/**
 * Enforces configured GDPR & operational retention limits across Tier 4 (`s_*`) tables.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class CmsRetentionCleanupService
{
    private const int BATCH_SIZE = 1000;
    private const int MAX_BATCHES = 50;
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private CmsRetentionCleanupRepositoryInterface $privacyRepo;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private ?CmsRetentionPolicy $policyOverride = null,
        ?string $tablePrefix = null,
        ?CmsRetentionCleanupRepositoryInterface $privacyRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
        $this->privacyRepo = $privacyRepo ?? new SqlCmsRetentionCleanupRepository($pdo, $this->tablePrefix);
    }

    /**
     * Purges expired guest/customer sessions, abandoned carts, closed chats, and auth/audit/security logs.
     *
     * @return array<string, int>
     */
    public function prune(?int $nowTimestamp = null): array
    {
        $policy = $this->resolvePolicy();
        $now = $nowTimestamp ?? time();

        $sessionCutoff = $now - $policy->sessionLifetimeSeconds;
        $guestCutoff = $now - ($policy->guestSessionRetentionDays * 86400);
        $cartCutoff = gmdate(self::SQL_DATETIME_FORMAT, $now - ($policy->cartRetentionDays * 86400));
        $chatCutoff = gmdate(self::SQL_DATETIME_FORMAT, $now - ($policy->chatRetentionDays * 86400));
        $tokenCutoff = gmdate(self::SQL_DATETIME_FORMAT, $now - (7 * 86400));
        $newsletterCutoff = gmdate(self::SQL_DATETIME_FORMAT, $now - ($policy->newsletterRetentionDays * 86400));

        $results = [
            'mod_user_sessions' => $this->privacyRepo->pruneExpiredSessions(
                $sessionCutoff,
                $guestCutoff,
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
            'mod_cart_records' => $this->privacyRepo->pruneByCutoff(
                'mod_cart_records',
                'WHERE `updated_at` < :cutoff',
                [':cutoff' => $cartCutoff],
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
            'mod_cart_recovery_tokens' => $this->privacyRepo->clearExpiredCartRecoveryTokens($now),
            'mod_product_chats_records' => $this->privacyRepo->pruneByCutoff(
                'mod_product_chats_records',
                "WHERE `status` IN ('closed', 'answered') AND `last_message_at` < :cutoff",
                [':cutoff' => $chatCutoff],
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
            'mod_unverified_guests' => $this->privacyRepo->pruneUnverifiedGuestsAtomically(
                $chatCutoff,
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
            'mod_form_tokens' => $this->privacyRepo->pruneByCutoff(
                'mod_form_tokens',
                'WHERE `expires_at` < :cutoff OR `used_at` IS NOT NULL OR `revoked_at` IS NOT NULL',
                [':cutoff' => $tokenCutoff],
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
            'mod_form_submissions_records' => $this->privacyRepo->pruneByCutoff(
                'mod_form_submissions_records',
                "WHERE `form_type` = 'newsletter' AND `submission_status` = 'unsubscribed' AND `updated_at` < :cutoff",
                [':cutoff' => $newsletterCutoff],
                self::BATCH_SIZE,
                self::MAX_BATCHES
            ),
        ];

        $auditService = new AuditRetentionService($this->pdo, $this->tablePrefix);
        $auditPruned = $auditService->pruneExpiredLogs(
            $policy->auditRetentionDays,
            $policy->securityLogRetentionDays,
            $policy->authLogRetentionDays
        );
        $auditPruned['mod_user_sessions'] = $results['mod_user_sessions']
            + ($auditPruned['mod_user_sessions'] ?? 0);

        return array_merge($results, $auditPruned);
    }

    public function resolvePolicy(): CmsRetentionPolicy
    {
        if ($this->policyOverride !== null) {
            return $this->policyOverride;
        }

        $layoutRepo = new SqlCmsLayoutRepository($this->pdo, $this->tablePrefix);

        return CmsRetentionPolicy::fromSettings($layoutRepo->fetchStorefrontSettingsMap());
    }
}
