<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-isolated and BOLA-scoped persistence for `{prefix}mod_ai_threads_records`
 * and `{prefix}mod_ai_proposals_records` (including `SELECT ... FOR UPDATE` confirmation locking).
 *
 * @package App\Core\Assistant\Infrastructure\Repository
 */
final readonly class SqlAiThreadAndProposalRepository
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listThreadsForUser(
        AppTier $tier,
        int $humanUserId,
        ?int $aiUserId = null,
        int $limit = 30,
    ): array {
        $table = $tier->prefix() . 'mod_ai_threads_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'thread_uuid')) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $aiFilter = ($aiUserId !== null && $aiUserId > 0) ? ' AND `ai_user_id` = :aid' : '';
        $sql = "SELECT `id`, `thread_uuid`, `ai_user_id`, `integration_id`, `title`, `context_module`, "
            . "`context_record_id`, `message_count`, `total_tokens`, `last_message_at`, `created_at` "
            . "FROM {$quoted} WHERE `human_user_id` = :uid AND `special_access` = 1{$aiFilter} "
            . 'ORDER BY `last_message_at` DESC, `id` DESC LIMIT :lim';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':uid', $humanUserId, PDO::PARAM_INT);
        if ($aiUserId !== null && $aiUserId > 0) {
            $stmt->bindValue(':aid', $aiUserId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findThreadForUser(AppTier $tier, string $threadUuid, int $humanUserId): ?array
    {
        $cleanUuid = trim($threadUuid);
        if ($cleanUuid === '') {
            return null;
        }
        $table = $tier->prefix() . 'mod_ai_threads_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'thread_uuid')) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `thread_uuid`, `human_user_id`, `ai_user_id`, `integration_id`, `title`, "
            . "`context_module`, `context_record_id`, `turns_json`, `message_count`, `total_tokens`, "
            . "`last_message_at` FROM {$quoted} "
            . 'WHERE `thread_uuid` = :uuid AND `human_user_id` = :uid AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':uuid' => $cleanUuid, ':uid' => $humanUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array{module?: string|null, record_id?: int|null} $pageContext
     * @return array<string, mixed>
     */
    public function createOrLoadThread(
        AppTier $tier,
        ?string $threadUuid,
        int $humanUserId,
        int $aiUserId,
        int $integrationId,
        string $initialPrompt,
        array $pageContext = [],
    ): array {
        if ($threadUuid !== null && trim($threadUuid) !== '') {
            $existing = $this->findThreadForUser($tier, $threadUuid, $humanUserId);
            if ($existing !== null) {
                return $existing;
            }
        }

        $uuid = $this->generateUuidV4();
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $initialPrompt)), 0, 90, 'UTF-8');
        if ($title === '') {
            $title = 'New Conversation';
        }
        $ctxMod = isset($pageContext['module']) && is_string($pageContext['module']) && $pageContext['module'] !== ''
            ? substr($pageContext['module'], 0, 64)
            : null;
        $ctxRec = isset($pageContext['record_id']) && (int) $pageContext['record_id'] > 0
            ? (int) $pageContext['record_id']
            : null;

        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_threads_records');
        $now = gmdate(self::SQL_DATETIME_FORMAT);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} (`thread_uuid`, `human_user_id`, `ai_user_id`, `integration_id`, `title`, "
            . '`context_module`, `context_record_id`, `turns_json`, `message_count`, `total_tokens`, '
            . '`last_message_at`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:uuid, :huid, :auid, :iid, :title, :cmod, :crec, :turns, 0, 0, :now, 1, :cb, :own)'
        );
        $stmt->execute([
            ':uuid'  => $uuid,
            ':huid'  => $humanUserId,
            ':auid'  => $aiUserId,
            ':iid'   => $integrationId,
            ':title' => $title,
            ':cmod'  => $ctxMod,
            ':crec'  => $ctxRec,
            ':turns' => '[]',
            ':now'   => $now,
            ':cb'    => $aiUserId,
            ':own'   => $humanUserId,
        ]);

        return [
            'id'                => (int) $this->pdo->lastInsertId(),
            'thread_uuid'       => $uuid,
            'human_user_id'     => $humanUserId,
            'ai_user_id'        => $aiUserId,
            'integration_id'    => $integrationId,
            'title'             => $title,
            'context_module'    => $ctxMod,
            'context_record_id' => $ctxRec,
            'turns_json'        => '[]',
            'message_count'     => 0,
            'total_tokens'      => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>>                                                            $existingTurns
     * @param int|array{tokens?: int, meta?: array<string, mixed>, user_meta?: array<string, mixed>} $tokensOrOptions
     */
    public function appendExchangeToThread(
        AppTier $tier,
        int $threadId,
        int $humanUserId,
        array $existingTurns,
        string $userMessage,
        string $assistantMessage,
        int|array $tokensOrOptions = 0,
    ): void {
        $tokensUsed = is_array($tokensOrOptions) ? (int) ($tokensOrOptions['tokens'] ?? 0) : $tokensOrOptions;
        $assistantTurnMeta = is_array($tokensOrOptions) && is_array($tokensOrOptions['meta'] ?? null)
            ? $tokensOrOptions['meta']
            : [];
        $userTurnMeta = is_array($tokensOrOptions) && is_array($tokensOrOptions['user_meta'] ?? null)
            ? $tokensOrOptions['user_meta']
            : [];

        $userTurn = [
            'role'       => 'user',
            'content'    => $userMessage,
            'created_at' => gmdate(DATE_ATOM),
        ];
        if ($userTurnMeta !== []) {
            $userTurn['meta'] = $userTurnMeta;
        }
        $existingTurns[] = $userTurn;
        $existingTurns[] = [
            'role'       => 'assistant',
            'content'    => $assistantMessage,
            'meta'       => $assistantTurnMeta,
            'created_at' => gmdate(DATE_ATOM),
        ];
        if (count($existingTurns) > 100) {
            $existingTurns = array_slice($existingTurns, -100);
        }

        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_threads_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `turns_json` = :turns, `message_count` = `message_count` + 2, "
            . '`total_tokens` = `total_tokens` + :tok, `last_message_at` = :now '
            . 'WHERE `id` = :id AND `human_user_id` = :uid'
        );
        $stmt->execute([
            ':turns' => (string) json_encode($existingTurns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':tok'   => max(0, $tokensUsed),
            ':now'   => gmdate(self::SQL_DATETIME_FORMAT),
            ':id'    => $threadId,
            ':uid'   => $humanUserId,
        ]);
    }

    public function archiveThreadForUser(AppTier $tier, string $threadUuid, int $humanUserId): bool
    {
        $table = $tier->prefix() . 'mod_ai_threads_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'thread_uuid')) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `special_access` = 3 WHERE `thread_uuid` = :uuid AND `human_user_id` = :uid"
        );
        $stmt->execute([':uuid' => trim($threadUuid), ':uid' => $humanUserId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{id: int, proposal_token: string, expires_at: string}
     */
    public function createProposal(AppTier $tier, array $spec, int $ttlMinutes): array
    {
        $token = bin2hex(random_bytes(24));
        $expiresAt = gmdate(self::SQL_DATETIME_FORMAT, time() + max(60, $ttlMinutes * 60));
        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_proposals_records');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} (`proposal_token`, `thread_id`, `human_user_id`, `ai_user_id`, "
            . '`integration_id`, `target_tier`, `target_module`, `http_method`, `endpoint_path`, '
            . '`target_record_id`, `confirmation_mode`, `confirmation_step`, `status`, `snapshot_hash`, '
            . '`summary_text`, `payload_json`, `warnings_json`, `follow_ups_json`, `expires_at`, '
            . '`special_access`, `created_by`, `owner`) VALUES ('
            . ':tok, :tid, :huid, :auid, :iid, :ttier, :tmod, :mth, :ep, :trid, :cmode, 0, '
            . "'pending', :shash, :sum, :pay, :warn, :fup, :exp, 1, :cb, :own)"
        );
        $stmt->execute([
            ':tok'   => $token,
            ':tid'   => (int) $spec['thread_id'],
            ':huid'  => (int) $spec['human_user_id'],
            ':auid'  => (int) $spec['ai_user_id'],
            ':iid'   => (int) $spec['integration_id'],
            ':ttier' => (string) $spec['target_tier'],
            ':tmod'  => (string) $spec['target_module'],
            ':mth'   => strtoupper((string) $spec['http_method']),
            ':ep'    => (string) $spec['endpoint_path'],
            ':trid'  => $spec['target_record_id'] ?? null,
            ':cmode' => (string) ($spec['confirmation_mode'] ?? 'single_confirm'),
            ':shash' => $spec['snapshot_hash'] ?? null,
            ':sum'   => (string) $spec['summary_text'],
            ':pay'   => (string) json_encode(
                $spec['payload'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ':warn'  => (string) json_encode(
                $spec['warnings'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ':fup'   => (string) json_encode(
                $spec['follow_ups'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ':exp'   => $expiresAt,
            ':cb'    => (int) $spec['ai_user_id'],
            ':own'   => (int) $spec['human_user_id'],
        ]);

        return [
            'id'             => (int) $this->pdo->lastInsertId(),
            'proposal_token' => $token,
            'expires_at'     => $expiresAt,
        ];
    }

    /**
     * Acquires a row-level `FOR UPDATE` lock on a user's proposal inside an active transaction.
     *
     * @return array<string, mixed>|null
     */
    public function lockProposalForUser(AppTier $tier, string $proposalToken, int $humanUserId): ?array
    {
        $clean = trim($proposalToken);
        if ($clean === '' || strlen($clean) > 64) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_proposals_records');
        $forUpdate = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `proposal_token`, `thread_id`, `human_user_id`, `ai_user_id`, `integration_id`, "
            . "`target_tier`, `target_module`, `http_method`, `endpoint_path`, `target_record_id`, "
            . "`confirmation_mode`, `confirmation_step`, `status`, `snapshot_hash`, `summary_text`, "
            . "`payload_json`, `warnings_json`, `follow_ups_json`, `expires_at` "
            . "FROM {$quoted} WHERE `proposal_token` = :tok AND `human_user_id` = :uid LIMIT 1{$forUpdate}"
        );
        $stmt->execute([':tok' => $clean, ':uid' => $humanUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function advanceDoubleConfirmStep(AppTier $tier, int $proposalId): void
    {
        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_proposals_records');
        $this->pdo->prepare("UPDATE {$quoted} SET `confirmation_step` = 1 WHERE `id` = :id AND `status` = 'pending'")
            ->execute([':id' => $proposalId]);
    }

    /**
     * @param list<string>              $selectedOptions
     * @param array<string, mixed>|null $result
     */
    public function markProposalResolved(
        AppTier $tier,
        int $proposalId,
        string $status,
        array $selectedOptions = [],
        ?array $result = null,
    ): void {
        $quoted = SqlIdentifierValidator::quote($tier->prefix() . 'mod_ai_proposals_records');
        $confirmedAt = $status === 'confirmed' ? gmdate('Y-m-d H:i:s') : null;
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `status` = :st, `selected_options_json` = :opts, "
            . "`result_json` = :res, `confirmed_at` = :cat WHERE `id` = :id AND `status` = 'pending'"
        );
        $stmt->execute([
            ':st'   => $status,
            ':opts' => (string) json_encode($selectedOptions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':res'  => $result !== null
                ? (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
            ':cat'  => $confirmedAt,
            ':id'   => $proposalId,
        ]);
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
