<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL Persistence Repository for `On-Demand -> Control Plane -> Persistent` Write-Back Events.
 *
 * Persists ephemeral shared-form submissions, quote signature decisions, inquiry thread replies,
 * and delegates On-Demand newsletter share-grant flows to `SqlPersistentNewsletterAndInquiryVaultRepository`.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlPersistentVaultWriteBackRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string TS_SEC = 'Y-m-d H:i:s';

    private SqlPersistentNewsletterAndInquiryVaultRepository $extendedRepo;

    public function __construct(
        private PDO $pdo,
        ?SqlPersistentNewsletterAndInquiryVaultRepository $extendedRepo = null,
    ) {
        $this->extendedRepo = $extendedRepo ?? new SqlPersistentNewsletterAndInquiryVaultRepository($this->pdo);
    }

    public function extended(): SqlPersistentNewsletterAndInquiryVaultRepository
    {
        return $this->extendedRepo;
    }

    /** @param array<string, mixed> $payload */
    public function applyPersistentFormSubmission(AppTier $tier, array $payload): ?int
    {
        $table = $tier->moduleTable('ephemeral_form_submissions');
        $subUuid = trim((string) ($payload['submission_uuid'] ?? ''));
        $selector = trim((string) ($payload['grant_selector'] ?? ''));
        if ($subUuid === '' || $selector === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE `submission_uuid` = :su LIMIT 1");
        $stmt->execute([':su' => $subUuid]);
        $existing = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($existing !== false) {
            return (int) $existing;
        }

        $answersJson = self::encodeJsonMap($payload['answers'] ?? ($payload['answers_json'] ?? null));
        $rawSubmitter = isset($payload['submitted_by_name']) ? trim((string) $payload['submitted_by_name']) : '';
        $localId = $this->persistColumns($table, [
            'submission_uuid'   => $subUuid,
            'grant_selector'    => $selector,
            'target_module'     => trim((string) ($payload['target_module'] ?? 'forms')),
            'target_record_id'  => max(0, (int) ($payload['target_record_id'] ?? 0)),
            'submitted_by_name' => $rawSubmitter !== '' ? mb_substr($rawSubmitter, 0, 191) : null,
            'answers_json'      => $answersJson,
            'special_access'    => 1,
        ], null);
        $this->incrementShareGrantUsage($tier, $selector);

        return $localId;
    }

    /** @param array<string, mixed> $payload */
    public function applyPersistentQuoteSignature(AppTier $tier, array $payload): ?int
    {
        $quotesTable = $tier->moduleTable('quotes');
        $quoteId = max(0, (int) ($payload['target_record_id'] ?? ($payload['quote_id'] ?? 0)));
        if ($quoteId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $quotesTable)) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $quotesTable);
        $decision = strtolower(trim((string) ($payload['decision'] ?? 'accepted')));
        $newStatus = $decision === 'rejected' ? 'rejected' : 'accepted';
        $updates = ['updated_at' => gmdate(self::TS_SEC)];
        foreach (['quote_stage', 'status', 'stage'] as $statusCol) {
            if (isset($cols[$statusCol])) {
                $updates[$statusCol] = $newStatus;
            }
        }
        $signerName = mb_substr(trim((string) ($payload['signer_name'] ?? '')), 0, 160);
        if ($signerName !== '' && isset($cols['accepted_by_name'])) {
            $updates['accepted_by_name'] = $signerName;
        }
        if (isset($cols['accepted_at'])) {
            $updates['accepted_at'] = gmdate(self::TS_SEC);
        }

        $this->persistColumns($quotesTable, $updates, $quoteId);
        $this->incrementShareGrantUsage($tier, trim((string) ($payload['grant_selector'] ?? '')));

        return $quoteId;
    }

    /** @param array<string, mixed> $payload */
    public function applyPersistentInquiryReply(AppTier $tier, array $payload): ?int
    {
        $inqTable = $tier->moduleTable('inquiries');
        $msgTable = $tier->moduleTable('inquiry_messages');
        $message = mb_substr(trim((string) ($payload['message'] ?? '')), 0, 4000);
        $tablesOk = $message !== ''
            && SqlTableSchemaHelper::tableExists($this->pdo, $inqTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $msgTable);
        $selector = trim((string) ($payload['grant_selector'] ?? ''));
        $inquiryId = $tablesOk ? $this->resolveTargetPersistentInquiryId($tier, $inqTable, $payload, $selector) : 0;
        if ($inquiryId <= 0) {
            return null;
        }

        $sender = mb_substr(trim((string) ($payload['sender_name'] ?? 'Customer')), 0, 150) ?: 'Customer';
        $qMsg = SqlIdentifierValidator::quote($msgTable);
        $qInq = SqlIdentifierValidator::quote($inqTable);
        $now = gmdate(self::TS_MICRO);
        $this->pdo->prepare(
            "INSERT INTO {$qMsg} (`inquiry_id`, `sender_type`, `sender_name`, `message`, `is_internal`, `created_at`) "
            . "VALUES (:iid, 'customer', :sn, :msg, 0, :cat)"
        )->execute([':iid' => $inquiryId, ':sn' => $sender, ':msg' => $message, ':cat' => $now]);
        $msgId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            "UPDATE {$qInq} SET `inquiry_status` = 'open', `updated_at` = :uat WHERE `id` = :id"
        )->execute([':uat' => $now, ':id' => $inquiryId]);
        $this->incrementShareGrantUsage($tier, $selector);

        return $msgId;
    }

    /** @param array<string, mixed> $payload */
    private function resolveTargetPersistentInquiryId(
        AppTier $tier,
        string $inqTable,
        array $payload,
        string $selector,
    ): int {
        if ($selector !== '') {
            return $this->findInquiryIdFromActiveGrant($tier, $selector);
        }
        $qInq = SqlIdentifierValidator::quote($inqTable);
        $found = 0;
        $rawTarget = $payload['target_record_id'] ?? ($payload['inquiry_id'] ?? ($payload['source_inquiry_id'] ?? 0));
        $targetId = (int) $rawTarget;
        if ($targetId > 0) {
            $stmt = $this->pdo->prepare("SELECT `id` FROM {$qInq} WHERE `id` = :id AND `special_access` = 1 LIMIT 1");
            $stmt->execute([':id' => $targetId]);
            $found = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
        }
        $inqNo = trim((string) ($payload['inquiry_number'] ?? ''));
        $hasNoCol = $inqNo !== '' && SqlTableSchemaHelper::hasColumn($this->pdo, $inqTable, 'inquiry_number');
        if ($found <= 0 && $hasNoCol) {
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM {$qInq} WHERE `inquiry_number` = :no AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute([':no' => $inqNo]);
            $found = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
        }

        return $found;
    }

    private function findInquiryIdFromActiveGrant(AppTier $tier, string $selector): int
    {
        $grantsTable = $tier->coreTable('ephemeral_share_grants');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $grantsTable)) {
            return 0;
        }
        $qGrants = SqlIdentifierValidator::quote($grantsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `target_record_id` FROM {$qGrants} WHERE `grant_selector` = :gs "
            . "AND `grant_kind` = 'inquiry_thread' AND `special_access` = 1 AND `revoked_at` IS NULL "
            . 'AND `expires_at` > :now LIMIT 1'
        );
        $stmt->execute([':gs' => $selector, ':now' => gmdate(self::TS_MICRO)]);
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id;
    }

    private function incrementShareGrantUsage(AppTier $tier, string $selector): void
    {
        $grantsTable = $tier->coreTable('ephemeral_share_grants');
        if ($selector === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $grantsTable)) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($grantsTable);
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `used_count` = `used_count` + 1, `updated_at` = :now WHERE `grant_selector` = :gs"
        )->execute([':now' => gmdate(self::TS_MICRO), ':gs' => $selector]);
    }

    /** @param array<string, mixed> $values */
    private function persistColumns(string $table, array $values, ?int $existingId): ?int
    {
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $filtered = [];
        foreach ($values as $col => $val) {
            if (is_string($col) && $col !== 'id' && isset($schemaCols[$col])) {
                $filtered[$col] = is_array($val) ? self::encodeJsonMap($val) : $val;
            }
        }
        if ($filtered === []) {
            return $existingId;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        if ($existingId !== null && $existingId > 0) {
            $sets = [];
            $params = [':_id' => $existingId];
            foreach ($filtered as $col => $val) {
                $sets[] = SqlIdentifierValidator::quote($col) . ' = :u_' . $col;
                $params[':u_' . $col] = $val;
            }
            $this->pdo->prepare("UPDATE {$quotedTable} SET " . implode(', ', $sets) . ' WHERE `id` = :_id')
                ->execute($params);

            return $existingId;
        }

        [$colSql, $phSql, $params] = [[], [], []];
        foreach ($filtered as $col => $val) {
            $colSql[] = SqlIdentifierValidator::quote($col);
            $phSql[] = ':i_' . $col;
            $params[':i_' . $col] = $val;
        }
        $this->pdo->prepare(
            "INSERT INTO {$quotedTable} (" . implode(', ', $colSql) . ') VALUES (' . implode(', ', $phSql) . ')'
        )->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private static function encodeJsonMap(mixed $value): string
    {
        if (is_string($value)) {
            $clean = trim($value);

            return $clean !== '' ? $clean : '{}';
        }
        if (!is_array($value)) {
            return '{}';
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '{}';
    }
}
