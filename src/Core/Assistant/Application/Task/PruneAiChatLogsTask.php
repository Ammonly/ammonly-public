<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Scheduled CRON job (`#19 ai_chat_log_cleanup`) pruning expired AI Copilot audit logs,
 * orphaned payload blobs, and expired pending proposals across all active tiers (`AppTier::cases()`)
 * according to per-tier `ai.log_retention_days` in `#8 settings_parameters`.
 *
 * @package App\Core\Assistant\Application\Task
 */
final readonly class PruneAiChatLogsTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?int $overrideRetentionDays = null,
    ) {
    }

    public function run(): string
    {
        $conn = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$conn instanceof PDO) {
            return 'PruneAiChatLogsTask: skipped (no database connection available).';
        }

        $limits = new AiRuntimeLimitsConfig($conn);
        $logger = new SqlAiChatAuditLogger($conn);
        $totalDeleted = 0;

        $localTiers = \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
            $conn,
            null,
            'logs_ai_chat_records'
        );
        foreach ($localTiers as $tier) {
            $days = $this->overrideRetentionDays ?? $limits->logRetentionDays($tier);
            $totalDeleted += $logger->purgeExpiredForTier($tier, $days);
        }

        return sprintf('PruneAiChatLogsTask: purged %d expired AI chat log/proposal record(s).', $totalDeleted);
    }
}
