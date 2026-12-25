<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Privacy\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Domain\Model\StorefrontRetentionPolicy;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Privacy\Infrastructure\Repository\SqlShopPrivacyRepository;
use PDO;

/**
 * Enforces configured GDPR & operational retention limits across Tier 4 (`s_*`) tables.
 *
 * @package App\Modules\Shop\Privacy\Application\Service
 */
final readonly class ShopRetentionCleanupService
{
    private const int BATCH_SIZE = 1000;
    private const int MAX_BATCHES = 50;
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private SqlShopPrivacyRepository $privacyRepo;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private ?StorefrontRetentionPolicy $policyOverride = null,
        ?string $tablePrefix = null,
        ?SqlShopPrivacyRepository $privacyRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
        $this->privacyRepo = $privacyRepo ?? new SqlShopPrivacyRepository($pdo, $this->tablePrefix);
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
            'mod_user_sessions' => $this->pruneSessions($sessionCutoff, $guestCutoff),
            'mod_cart_records'  => $this->privacyRepo->pruneByCutoff(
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
            'mod_unverified_guests' => $this->pruneUnverifiedGuestAccounts($chatCutoff),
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

    public function resolvePolicy(): StorefrontRetentionPolicy
    {
        if ($this->policyOverride !== null) {
            return $this->policyOverride;
        }

        $layoutRepo = new SqlStorefrontLayoutRepository($this->pdo, $this->tablePrefix);

        return StorefrontRetentionPolicy::fromSettings($layoutRepo->fetchStorefrontSettingsMap());
    }

    private function pruneSessions(int $sessionCutoff, int $guestCutoff): int
    {
        if ($this->hasEndedAtColumn()) {
            return $this->privacyRepo->pruneByCutoff(
                'mod_user_sessions',
                "WHERE (`ended_at` IS NULL AND `last_activity` < :session_cutoff) "
                . "OR (`user_type` = 'guest' AND `last_activity` < :guest_cutoff)",
                [
                    ':session_cutoff' => $sessionCutoff,
                    ':guest_cutoff'   => $guestCutoff,
                ],
                self::BATCH_SIZE,
                self::MAX_BATCHES
            );
        }

        return $this->privacyRepo->pruneByCutoff(
            'mod_user_sessions',
            "WHERE `last_activity` < :session_cutoff OR (`user_type` = 'guest' AND `last_activity` < :guest_cutoff)",
            [
                ':session_cutoff' => $sessionCutoff,
                ':guest_cutoff'   => $guestCutoff,
            ],
            self::BATCH_SIZE,
            self::MAX_BATCHES
        );
    }

    private function hasEndedAtColumn(): bool
    {
        try {
            $table = $this->tablePrefix . 'mod_user_sessions';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $this->pdo->query("PRAGMA table_info(`{$table}`)");
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

                return array_any($rows, static fn(array $r): bool => ($r['name'] ?? '') === 'ended_at');
            }
            $stmt = $this->pdo->query("SHOW COLUMNS FROM `{$table}` LIKE 'ended_at'");

            return $stmt !== false && $stmt->fetch() !== false;
        } catch (\PDOException $e) {
            error_log('[ShopRetentionCleanupService] Schema check fallback: ' . $e->getMessage());
            return false;
        }
    }

    private function pruneUnverifiedGuestAccounts(string $cutoffDatetime): int
    {
        return $this->privacyRepo->pruneUnverifiedGuestsAtomically(
            $cutoffDatetime,
            self::BATCH_SIZE,
            self::MAX_BATCHES
        );
    }
}
