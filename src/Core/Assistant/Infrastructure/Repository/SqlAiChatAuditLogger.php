<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Immutable chronological audit logger for `#143 logs_ai_chat` (`{prefix}logs_ai_chat_records`
 * + `{prefix}logs_ai_chat_payloads_records`), retention pruning, and GDPR erasure anonymization.
 *
 * @package App\Core\Assistant\Infrastructure\Repository
 */
final readonly class SqlAiChatAuditLogger
{
    public function __construct(
        private PDO $pdo,
        private AiOutputAndPromptSanitizer $sanitizer = new AiOutputAndPromptSanitizer(),
    ) {
    }

    /**
     * Records a chronological AI interaction locally and enqueues `{prefix}core_sync_outbox` on workload tiers.
     *
     * @param array<string, mixed> $entry
     */
    public function recordInteraction(AppTier $currentTier, array $entry): int
    {
        $redactedPrompt = $this->sanitizer->redactPromptForAudit((string) ($entry['prompt'] ?? ''));
        $responseMd = (string) ($entry['response'] ?? '');
        $reqId = substr(trim((string) ($entry['request_id'] ?? bin2hex(random_bytes(12)))), 0, 64);

        $primaryId = $this->insertIntoTierTables($currentTier, $entry, $reqId, $redactedPrompt, $responseMd);
        if ($primaryId > 0 && !$currentTier->isControlPlane()) {
            $this->enqueueSyncOutboxAudit($currentTier, $primaryId, $reqId, $entry, $redactedPrompt, $responseMd);
        }

        return $primaryId;
    }

    /**
     * Loads full chronological log record including redacted prompt, answer, UI cards, and sub-requests.
     *
     * @return array<string, mixed>|null
     */
    public function findLogDetail(AppTier $tier, int $logId): ?array
    {
        $mainTable = $tier->logsTable('ai_chat');
        $payTable = $tier->prefix() . 'logs_ai_chat_payloads_records';
        if ($logId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $mainTable, 'request_id')) {
            return null;
        }

        $qMain = SqlIdentifierValidator::quote($mainTable);
        $qPay = SqlIdentifierValidator::quote($payTable);
        $stmt = $this->pdo->prepare(
            "SELECT m.`id`, m.`request_id`, m.`thread_id`, m.`proposal_id`, m.`tier_id`, m.`tier_code`, "
            . "m.`human_user_id`, m.`ai_user_id`, m.`integration_id`, m.`model_identifier`, m.`schema_hash`, "
            . "m.`context_module`, m.`context_record_id`, m.`target_module`, m.`http_method`, m.`policy_outcome`, "
            . "m.`prompt_tokens`, m.`completion_tokens`, m.`total_tokens`, m.`duration_ms`, m.`ip_address`, "
            . "m.`created_at`, p.`prompt_redacted`, p.`response_markdown`, p.`ui_cards_json`, "
            . "p.`subrequests_json`, p.`error_detail` "
            . "FROM {$qMain} m LEFT JOIN {$qPay} p ON p.`log_id` = m.`id` "
            . 'WHERE m.`id` = :id AND m.`special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $logId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Purges expired chronological AI logs, orphaned payload blobs, and expired pending proposals on `$tier`.
     */
    public function purgeExpiredForTier(AppTier $tier, int $retentionDays): int
    {
        $days = max(7, $retentionDays);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $deleted = 0;

        $mainTable = $tier->logsTable('ai_chat');
        $payTable = $tier->prefix() . 'logs_ai_chat_payloads_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $mainTable, 'created_at')) {
            $qMain = SqlIdentifierValidator::quote($mainTable);
            $stmt = $this->pdo->prepare("DELETE FROM {$qMain} WHERE `created_at` < :cutoff");
            $stmt->execute([':cutoff' => $cutoff]);
            $deleted += $stmt->rowCount();

            if (SqlTableSchemaHelper::hasColumn($this->pdo, $payTable, 'log_id')) {
                $qPay = SqlIdentifierValidator::quote($payTable);
                $this->pdo->exec(
                    "DELETE FROM {$qPay} WHERE NOT EXISTS "
                    . "(SELECT 1 FROM {$qMain} m WHERE m.`id` = {$qPay}.`log_id`)"
                );
            }
        }

        $propTable = $tier->prefix() . 'mod_ai_proposals_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $propTable, 'expires_at')) {
            $qProp = SqlIdentifierValidator::quote($propTable);
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->prepare(
                "UPDATE {$qProp} SET `status` = 'expired' WHERE `status` = 'pending' AND `expires_at` < :now"
            )->execute([':now' => $now]);

            $delProp = $this->pdo->prepare("DELETE FROM {$qProp} WHERE `created_at` < :cutoff");
            $delProp->execute([':cutoff' => $cutoff]);
            $deleted += $delProp->rowCount();
        }

        return $deleted;
    }

    /**
     * GDPR right-to-erasure anonymization for a specific human user on `$tier`.
     */
    public function anonymizeUserHistory(AppTier $tier, int $humanUserId): int
    {
        if ($humanUserId <= 0) {
            return 0;
        }
        $affected = 0;
        $threads = $tier->prefix() . 'mod_ai_threads_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $threads, 'human_user_id')) {
            $qt = SqlIdentifierValidator::quote($threads);
            $stmt = $this->pdo->prepare("DELETE FROM {$qt} WHERE `human_user_id` = :uid");
            $stmt->execute([':uid' => $humanUserId]);
            $affected += $stmt->rowCount();
        }

        $proposals = $tier->prefix() . 'mod_ai_proposals_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $proposals, 'human_user_id')) {
            $qp = SqlIdentifierValidator::quote($proposals);
            $stmt = $this->pdo->prepare("DELETE FROM {$qp} WHERE `human_user_id` = :uid");
            $stmt->execute([':uid' => $humanUserId]);
            $affected += $stmt->rowCount();
        }

        $main = $tier->logsTable('ai_chat');
        $pay = $tier->prefix() . 'logs_ai_chat_payloads_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $main, 'human_user_id')) {
            $qm = SqlIdentifierValidator::quote($main);
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $pay, 'log_id')) {
                $qpay = SqlIdentifierValidator::quote($pay);
                $this->pdo->prepare(
                    "UPDATE {$qpay} SET `prompt_redacted` = '[GDPR_ERASED]', `response_markdown` = '[GDPR_ERASED]', "
                    . "`ui_cards_json` = NULL, `subrequests_json` = NULL "
                    . "WHERE `log_id` IN (SELECT `id` FROM {$qm} WHERE `human_user_id` = :uid)"
                )->execute([':uid' => $humanUserId]);
            }
            $stmt = $this->pdo->prepare(
                "UPDATE {$qm} SET `prompt_preview` = '[GDPR_ERASED]', `response_preview` = '[GDPR_ERASED]', "
                . "`ip_address` = '0.0.0.0' WHERE `human_user_id` = :uid"
            );
            $stmt->execute([':uid' => $humanUserId]);
            $affected += $stmt->rowCount();
        }

        return $affected;
    }

    /** @param array<string, mixed> $entry */
    private function enqueueSyncOutboxAudit(
        AppTier $currentTier,
        int $logId,
        string $reqId,
        array $entry,
        string $redactedPrompt,
        string $responseMd,
    ): void {
        try {
            $outbox = new SqlCoreSyncOutboxRepository($this->pdo, $currentTier);
            if (!$outbox->hasOutboxTable()) {
                return;
            }
            $outbox->enqueue('logs_ai_chat', $logId, 'upsert', [
                'request_id'        => $reqId,
                'tier_id'           => $currentTier->tierId(),
                'tier_code'         => $currentTier->value,
                'human_user_id'     => max(1, (int) ($entry['human_user_id'] ?? 1)),
                'ai_user_id'        => max(1, (int) ($entry['ai_user_id'] ?? 1)),
                'integration_id'    => max(1, (int) ($entry['integration_id'] ?? 1)),
                'model_identifier'  => substr((string) ($entry['model_identifier'] ?? ''), 0, 120),
                'schema_hash'       => substr((string) ($entry['schema_hash'] ?? ''), 0, 64),
                'context_module'    => $entry['context_module'] ?? null,
                'context_record_id' => $entry['context_record_id'] ?? null,
                'target_module'     => $entry['target_module'] ?? null,
                'http_method'       => substr(strtoupper((string) ($entry['http_method'] ?? 'GET')), 0, 10),
                'policy_outcome'    => substr((string) ($entry['policy_outcome'] ?? 'executed_get'), 0, 32),
                'prompt_redacted'   => $redactedPrompt,
                'response_markdown' => $responseMd,
                'prompt_tokens'     => max(0, (int) ($entry['prompt_tokens'] ?? 0)),
                'completion_tokens' => max(0, (int) ($entry['completion_tokens'] ?? 0)),
                'total_tokens'      => max(0, (int) ($entry['total_tokens'] ?? 0)),
                'duration_ms'       => max(0, (int) ($entry['duration_ms'] ?? 0)),
                'ip_address'        => substr((string) ($entry['ip_address'] ?? '127.0.0.1'), 0, 45),
            ]);
        } catch (PDOException $e) {
            error_log('[SqlAiChatAuditLogger] Outbox enqueue notice: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $entry */
    private function insertIntoTierTables(
        AppTier $storageTier,
        array $entry,
        string $reqId,
        string $redactedPrompt,
        string $responseMd,
    ): int {
        $mainTable = $storageTier->logsTable('ai_chat');
        $payTable = $storageTier->prefix() . 'logs_ai_chat_payloads_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $mainTable, 'request_id')) {
            return 0;
        }

        try {
            $qMain = SqlIdentifierValidator::quote($mainTable);
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$qMain} (`request_id`, `thread_id`, `proposal_id`, `tier_id`, `tier_code`, "
                . '`human_user_id`, `ai_user_id`, `integration_id`, `model_identifier`, `schema_hash`, '
                . '`context_module`, `context_record_id`, `target_module`, `http_method`, `policy_outcome`, '
                . '`prompt_preview`, `response_preview`, `prompt_tokens`, `completion_tokens`, `total_tokens`, '
                . '`duration_ms`, `ip_address`, `special_access`, `created_by`, `owner`) VALUES ('
                . ':req, :tid, :pid, :tier_id, :tier_code, :huid, :auid, :iid, :mod_id, :shash, '
                . ':cmod, :crec, :tmod, :mth, :out, :pprev, :rprev, :ptok, :ctok, :ttok, :dur, :ip, 1, :cb, :own)'
            );
            $humanId = max(1, (int) ($entry['human_user_id'] ?? 1));
            $aiId = max(1, (int) ($entry['ai_user_id'] ?? 1));
            $stmt->execute([
                ':req'       => $reqId,
                ':tid'       => $entry['thread_id'] ?? null,
                ':pid'       => $entry['proposal_id'] ?? null,
                ':tier_id'   => $storageTier->tierId(),
                ':tier_code' => $storageTier->value,
                ':huid'      => $humanId,
                ':auid'      => $aiId,
                ':iid'       => max(1, (int) ($entry['integration_id'] ?? 1)),
                ':mod_id'    => substr((string) ($entry['model_identifier'] ?? ''), 0, 120),
                ':shash'     => substr((string) ($entry['schema_hash'] ?? ''), 0, 64),
                ':cmod'      => $entry['context_module'] ?? null,
                ':crec'      => $entry['context_record_id'] ?? null,
                ':tmod'      => $entry['target_module'] ?? null,
                ':mth'       => substr(strtoupper((string) ($entry['http_method'] ?? 'GET')), 0, 10),
                ':out'       => substr((string) ($entry['policy_outcome'] ?? 'executed_get'), 0, 32),
                ':pprev'     => mb_substr(preg_replace('/\s+/u', ' ', $redactedPrompt) ?? '', 0, 250, 'UTF-8'),
                ':rprev'     => mb_substr(preg_replace('/\s+/u', ' ', $responseMd) ?? '', 0, 250, 'UTF-8'),
                ':ptok'      => max(0, (int) ($entry['prompt_tokens'] ?? 0)),
                ':ctok'      => max(0, (int) ($entry['completion_tokens'] ?? 0)),
                ':ttok'      => max(0, (int) ($entry['total_tokens'] ?? 0)),
                ':dur'       => max(0, (int) ($entry['duration_ms'] ?? 0)),
                ':ip'        => substr((string) ($entry['ip_address'] ?? '127.0.0.1'), 0, 45),
                ':cb'        => $aiId,
                ':own'       => $humanId,
            ]);
            $logId = (int) $this->pdo->lastInsertId();

            if ($logId > 0 && SqlTableSchemaHelper::hasColumn($this->pdo, $payTable, 'log_id')) {
                $qPay = SqlIdentifierValidator::quote($payTable);
                $this->pdo->prepare(
                    "INSERT INTO {$qPay} (`log_id`, `request_id`, `prompt_redacted`, `response_markdown`, "
                    . '`ui_cards_json`, `subrequests_json`, `error_detail`) '
                    . 'VALUES (:lid, :req, :pr, :rm, :cards, :subs, :err)'
                )->execute([
                    ':lid'   => $logId,
                    ':req'   => $reqId,
                    ':pr'    => $redactedPrompt,
                    ':rm'    => $responseMd,
                    ':cards' => isset($entry['ui_cards'])
                        ? (string) json_encode($entry['ui_cards'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : null,
                    ':subs'  => isset($entry['subrequests'])
                        ? (string) json_encode($entry['subrequests'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : null,
                    ':err'   => $entry['error_detail'] ?? null,
                ]);
            }

            return $logId;
        } catch (PDOException $e) {
            error_log('[SqlAiChatAuditLogger] Write notice: ' . $e->getMessage());

            return 0;
        }
    }
}
