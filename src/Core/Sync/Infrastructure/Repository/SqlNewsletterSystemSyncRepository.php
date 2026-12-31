<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowNewsletterLifecycleActionHandler;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use PDO;

/**
 * Tier-scoped event ledger persistence helper for System-Plane Newsletter synchronization
 * (`/api/v1/system/sync/newsletter`), composing `SqlNewsletterSharedConfigRepository` for shared secrets & picklists.
 */
final readonly class SqlNewsletterSystemSyncRepository
{
    public const int CATEGORY_PICKLIST_ID = SqlNewsletterSharedConfigRepository::CATEGORY_PICKLIST_ID;
    public const string SETTING_SIGNING_SECRET = SqlNewsletterSharedConfigRepository::SETTING_SIGNING_SECRET;
    public const string SETTING_STOREFRONT_URL = SqlNewsletterSharedConfigRepository::SETTING_STOREFRONT_URL;
    public const string SETTING_UNSUB_TTL_DAYS = SqlNewsletterSharedConfigRepository::SETTING_UNSUB_TTL_DAYS;

    public const array CRM_COLUMNS = [
        'id', 'event_uuid', 'form_key', 'form_type', 'contact_id', 'campaign_id', 'campaign_public_name',
        'email', 'first_name', 'last_name',
        'submission_status', 'newsletter_status', 'requested_action', 'error_reason', 'occurred_at',
        'ip_address', 'user_agent', 'source', 'language_code', 'consent_version', 'consents_json',
        'raw_contact_payload_json', 'special_access', 'updated_at', 'created_by', 'owner',
    ];

    public const array SHOP_COLUMNS = [
        'id', 'event_uuid', 'form_key', 'form_type', 'campaign_public_name', 'email', 'first_name', 'last_name',
        'contact_payload_json', 'submission_status', 'newsletter_status', 'requested_action', 'occurred_at',
        'ip_address', 'user_agent', 'source', 'language_code', 'consent_version', 'consents_json',
        'special_access', 'updated_at', 'created_by', 'owner',
    ];

    private SqlNewsletterSharedConfigRepository $configRepo;

    public function __construct(
        private PDO $pdo,
        ?EncryptionServiceInterface $encryption = null,
        ?SqlNewsletterSharedConfigRepository $configRepo = null,
    ) {
        $this->configRepo = $configRepo ?? new SqlNewsletterSharedConfigRepository($pdo, $encryption);
    }

    public function config(): SqlNewsletterSharedConfigRepository
    {
        return $this->configRepo;
    }

    /** @return array<string, mixed>|null */
    public function findTierSubscription(
        AppTier $tier,
        ?int $id,
        ?string $email = null,
        ?string $eventUuid = null,
    ): ?array {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        if ($table === null) {
            return null;
        }
        $cleanUuid = trim((string) $eventUuid);
        $cleanEmail = strtolower(trim((string) $email));
        if ($id !== null && $id > 0) {
            $row = $this->selectOne($table, $cols, '`id` = :val', $id);
        } elseif ($cleanUuid !== '') {
            $row = $this->selectOne($table, $cols, '`event_uuid` = :val', $cleanUuid);
        } elseif ($cleanEmail !== '' && self::isCmsTier($tier)) {
            $row = $this->selectOne($table, $cols, '`email` = :val', $cleanEmail);
        } elseif ($cleanEmail !== '' && $tier->hasCapability('workspace')) {
            $row = $this->findLatestCrmEventByContactEmail($table, $cols, $cleanEmail);
        } else {
            return null;
        }

        return ($row !== null && $tier->hasCapability('workspace')) ? $this->enrichCrmRow($row) : $row;
    }

    /** @return list<array<string, mixed>> */
    public function listRecentTierSubscriptions(AppTier $tier, int $limit = 100): array
    {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        if ($table === null) { return []; }
        $safeLimit = max(1, min(250, $limit));
        $selectCols = '`' . implode('`, `', $cols) . '`';
        $typeClause = in_array('form_type', $cols, true) ? " WHERE `form_type` = 'newsletter'" : '';
        $stmt = $this->pdo->query(
            "SELECT {$selectCols} FROM `{$table}`{$typeClause} ORDER BY `id` DESC LIMIT {$safeLimit}"
        );
        $rows = $stmt !== false ? array_map(self::aliasStatusRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC)) : [];

        return $tier->hasCapability('workspace') ? array_map($this->enrichCrmRow(...), $rows) : $rows;
    }

    /** @param array<string, mixed> $payload */
    public function upsertTierSubscription(AppTier $tier, array $payload, ?int $recordId = null): int
    {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        $isStorefrontError = self::isCmsTier($tier)
            && strtolower(trim((string) ($payload['newsletter_status'] ?? ''))) === 'error';
        if ($table === null || $isStorefrontError) {
            return 0;
        }
        $targetId = $this->resolveExistingTierTargetId($table, $cols, $payload, $recordId);
        $filtered = $this->filterPayloadForTier($tier, $cols, $payload, $targetId === null);
        if ($filtered === []) {
            return 0;
        }
        if ($targetId !== null) {
            unset($filtered['created_by'], $filtered['owner'], $filtered['event_uuid']);
            if ($filtered !== []) {
                $this->executeUpdate($table, $targetId, $filtered);
            }
        }

        return $targetId ?? $this->insertAndRunCrmLifecycle($tier, $table, $payload, $filtered);
    }

    /** @param list<string> $cols @param array<string, mixed> $payload */
    private function resolveExistingTierTargetId(string $table, array $cols, array $payload, ?int $recordId): ?int
    {
        if ($recordId !== null && $recordId > 0) {
            return $recordId;
        }
        $uuid = trim((string) ($payload['event_uuid'] ?? ''));
        $existing = $uuid !== '' ? $this->selectOne($table, $cols, '`event_uuid` = :val', $uuid) : null;
        return $existing !== null ? (int) $existing['id'] : null;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $filtered */
    private function insertAndRunCrmLifecycle(AppTier $tier, string $table, array $payload, array $filtered): int
    {
        $insertedId = $this->executeInsert($table, $filtered);
        if ($insertedId > 0 && $tier === AppTier::workspace() && empty($filtered['contact_id'])) {
            $ctx = new WorkflowExecutionContext(
                'sync-' . $insertedId, 4, 'after_create', 'forms', $insertedId, array_merge($payload, $filtered)
            );
            (new WorkflowNewsletterLifecycleActionHandler($this->pdo, AppTier::workspace()->prefix()))
                ->executeFullPipeline($ctx);
        }
        return $insertedId;
    }

    /** @param list<string> $cols @return array<string, mixed>|null */
    private function selectOne(string $table, array $cols, string $whereSql, int|string $val): ?array
    {
        $selectCols = '`' . implode('`, `', $cols) . '`';
        $typeFilter = in_array('form_type', $cols, true) ? " AND `form_type` = 'newsletter'" : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM `{$table}` WHERE {$whereSql}{$typeFilter} ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':val' => $val]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::aliasStatusRow($row) : null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function aliasStatusRow(array $row): array
    {
        if (!isset($row['newsletter_status']) && isset($row['submission_status'])) {
            $row['newsletter_status'] = $row['submission_status'];
        }
        return $row;
    }

    /** @param list<string> $cols @return array<string, mixed>|null */
    private function findLatestCrmEventByContactEmail(string $table, array $cols, string $email): ?array
    {
        $direct = $this->selectOne($table, $cols, 'LOWER(`email`) = :val', $email);
        if ($direct !== null) {
            return $direct;
        }
        $contactsTable = AppTier::workspace()->moduleTable('contacts');
        if (!$this->hasTable($contactsTable)) {
            return null;
        }
        $cStmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$contactsTable}` WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 1"
        );
        $cStmt->execute([':em' => $email]);
        $cid = (int) $cStmt->fetchColumn();
        return $cid > 0 ? $this->selectOne($table, $cols, '`contact_id` = :val', $cid) : null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function enrichCrmRow(array $row): array
    {
        $row = $this->enrichCrmContactFields($row, (int) ($row['contact_id'] ?? 0));
        $campaignId = (int) ($row['campaign_id'] ?? 0);
        $campaignsTable = AppTier::workspace()->moduleTable('campaigns');
        if ($campaignId > 0 && $this->hasTable($campaignsTable)) {
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(NULLIF(`public_name`, ''), `name`) FROM `{$campaignsTable}` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $campaignId]);
            $pub = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($pub !== '') {
                $row['campaign_public_name'] = $pub;
            }
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function enrichCrmContactFields(array $row, int $contactId): array
    {
        $contactsTable = AppTier::workspace()->moduleTable('contacts');
        if ($contactId <= 0 || !$this->hasTable($contactsTable)) {
            return $row;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `email`, `first_name`, `last_name` FROM `{$contactsTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $contactId]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($contact)) {
            return $row;
        }
        $row['email'] = trim((string) ($row['email'] ?? '')) ?: (string) ($contact['email'] ?? '');
        $row['first_name'] = trim((string) ($row['first_name'] ?? '')) ?: (string) ($contact['first_name'] ?? '');
        $row['last_name'] = trim((string) ($row['last_name'] ?? '')) !== ''
            ? (string) $row['last_name'] : ($contact['last_name'] ?? null);

        return $row;
    }

    /** @param list<string> $cols @param array<string, mixed> $payload @return array<string, mixed> */
    private function filterPayloadForTier(AppTier $tier, array $cols, array $payload, bool $isInsert): array
    {
        $normalized = $payload;
        if (!isset($normalized['newsletter_status']) && isset($normalized['status'])) {
            $normalized['newsletter_status'] = $normalized['status'];
        }
        if (isset($normalized['newsletter_status']) && in_array('submission_status', $cols, true)) {
            $normalized['submission_status'] = $normalized['newsletter_status'];
        }
        $normalized = $isInsert ? $this->populateInsertDefaults($tier, $normalized) : $normalized;
        $filtered = [];
        foreach (array_diff($cols, ['id']) as $col) {
            if (array_key_exists($col, $normalized)) {
                $val = $normalized[$col];
                if (is_array($val)) {
                    $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $val = $encoded !== false ? $encoded : '{}';
                }
                $filtered[$col] = $val;
            }
        }

        return $filtered;
    }

    /** @param array<string, mixed> $normalized @return array<string, mixed> */
    private function populateInsertDefaults(AppTier $tier, array $normalized): array
    {
        $normalized['form_key'] = trim((string) ($normalized['form_key'] ?? '')) ?: 'newsletter';
        $normalized['form_type'] = 'newsletter';
        $normalized['event_uuid'] = trim((string) ($normalized['event_uuid'] ?? '')) ?: self::generateUuidV4();
        $normalized['occurred_at'] = trim((string) ($normalized['occurred_at'] ?? '')) ?: gmdate('Y-m-d H:i:s.u');
        $st = strtolower(trim((string) (
            $normalized['submission_status'] ?? ($normalized['newsletter_status'] ?? 'subscribed')
        )));
        $normalized['submission_status'] = $st;
        $normalized['newsletter_status'] = $st;
        if (trim((string) ($normalized['requested_action'] ?? '')) === '') {
            $normalized['requested_action'] = match ($st) {
                'confirmed' => 'confirm', 'unsubscribed' => 'unsubscribe', default => 'subscribe',
            };
        }
        if ($tier->hasCapability('workspace')) {
            $cleanEmail = strtolower(trim((string) ($normalized['email'] ?? '')));
            $normalized['email'] = $cleanEmail !== '' ? $cleanEmail : null;
            $normalized['first_name'] = substr(trim((string) ($normalized['first_name'] ?? '')), 0, 64);
            $last = substr(trim((string) ($normalized['last_name'] ?? '')), 0, 64);
            $normalized['last_name'] = $last !== '' ? $last : null;
            if (!isset($normalized['raw_contact_payload_json']) && $cleanEmail !== '') {
                $normalized['raw_contact_payload_json'] = json_encode([
                    'email' => $cleanEmail, 'first_name' => $normalized['first_name'], 'last_name' => $last,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if (self::isCmsTier($tier) && empty($normalized['owner']) && !empty($normalized['email'])) {
            $ownerId = $this->resolveShopOwnerByEmail($tier, (string) $normalized['email']);
            $normalized['owner'] = $ownerId;
            $normalized['created_by'] = $ownerId;
        }

        return $normalized;
    }

    private function resolveShopOwnerByEmail(AppTier $tier, string $email): int
    {
        $usersTable = $tier->moduleTable('users');
        $clean = strtolower(trim($email));
        if ($clean === '' || !$this->hasTable($usersTable)) {
            return 1;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$usersTable}` WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':em' => $clean]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : 1;
    }

    /** @param array<string, mixed> $filtered */
    private function executeInsert(string $table, array $filtered): int
    {
        $filtered['created_by'] = (int) ($filtered['created_by'] ?? 1);
        $filtered['owner'] = (int) ($filtered['owner'] ?? 1);
        $insertCols = array_keys($filtered);
        $params = [];
        foreach ($filtered as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $insertCols) . '`) '
            . 'VALUES (:' . implode(', :', $insertCols) . ')';
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $filtered */
    private function executeUpdate(string $table, int $targetId, array $filtered): void
    {
        $sets = [];
        $params = [':id' => $targetId];
        foreach ($filtered as $col => $val) {
            $sets[] = "`{$col}` = :u_{$col}";
            $params[":u_{$col}"] = $val;
        }
        $this->pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id')->execute($params);
    }

    /** @return array{0: ?string, 1: list<string>} */
    private function resolveTierTableAndColumns(AppTier $tier): array
    {
        $table = null;
        $candidateCols = [];
        if (self::isCmsTier($tier)) {
            $table = $tier->moduleTable('form_submissions');
            $candidateCols = self::SHOP_COLUMNS;
        } elseif ($tier->hasCapability('workspace')) {
            $table = $tier->moduleTable('form_submissions');
            $candidateCols = self::CRM_COLUMNS;
        }
        if ($table === null || !SqlIdentifierValidator::isValid($table)) { return [null, []]; }
        $actualCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));

        return $actualCols === [] ? [null, []] : [$table, array_values(array_intersect($candidateCols, $actualCols))];
    }

    private static function isCmsTier(AppTier $tier): bool
    {
        return $tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane();
    }

    private function hasTable(string $table): bool
    {
        return SqlIdentifierValidator::isValid($table)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
