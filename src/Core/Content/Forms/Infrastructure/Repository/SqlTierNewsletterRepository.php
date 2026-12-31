<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Forms\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandEvictionRepository;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Content\Forms\Domain\Repository\CmsNewsletterRepositoryInterface;
use App\Core\Content\Forms\Domain\Service\CampaignPublicNameListParser;
use App\Core\Content\Forms\Domain\Service\NewsletterPluginConsentSpecParser;
use PDO;

/**
 * Storefront Newsletter event ledger (`<prefix>mod_form_submissions_records`) and single-use token repository.
 */
final readonly class SqlTierNewsletterRepository implements CmsNewsletterRepositoryInterface
{
    public const string DEFAULT_CAMPAIGN_NAME = 'Store News';
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';
    private const string SUBMISSIONS_TABLE = 'mod_form_submissions_records';
    private const string TOKENS_TABLE = 'mod_form_tokens';
    private const string COL_CONSENTS_SQL = '`consents_json`, ';

    private string $prefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $clean = $tablePrefix !== null ? rtrim(trim($tablePrefix), '_') : '';
        $isValid = $clean !== '' && SqlIdentifierValidator::isValid($clean);
        $this->prefix = $isValid ? $clean . '_' : ActiveTierContext::prefix();
    }

    public function appendEvent(array $event): int
    {
        $uuid = trim((string) ($event['event_uuid'] ?? ''));
        $existing = $uuid !== '' ? $this->findByEventUuid($uuid) : null;
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        $uuid = $uuid !== '' ? $uuid : self::generateUuidV4();
        $email = strtolower(trim((string) ($event['email'] ?? '')));
        $campaign = CampaignPublicNameListParser::parse($event['campaign_public_name'] ?? '')[0]
            ?? self::DEFAULT_CAMPAIGN_NAME;
        $status = $this->normalizeStatus((string) ($event['newsletter_status'] ?? 'subscribed'));
        $action = $this->normalizeAction((string) ($event['requested_action'] ?? ''), $status);
        $now = gmdate(self::TS_FORMAT);
        $occ = trim((string) ($event['occurred_at'] ?? '')) ?: $now;
        $ownerId = $this->resolveOwnerId($event['owner'] ?? null, $email);
        $createdBy = isset($event['created_by']) && (int) $event['created_by'] > 0
            ? (int) $event['created_by'] : $ownerId;
        $rawPayload = $event['contact_payload_json'] ?? ($event['contact_payload'] ?? null);
        [$consentVer, $consentsJson] = NewsletterPluginConsentSpecParser::resolveEventConsentPair(
            $event, $this->fetchAllowedCampaignCatalog(), $campaign, $status, $occ
        );

        $table = $this->prefix . self::SUBMISSIONS_TABLE;
        $hasConsents = $this->hasColumn($table, 'consents_json');
        $cCol = $hasConsents ? self::COL_CONSENTS_SQL : '';
        $cPh = $hasConsents ? ':cjson, ' : '';
        $sql = "INSERT INTO `{$table}` "
            . '(`event_uuid`, `form_key`, `form_type`, `campaign_public_name`, `email`, `first_name`, `last_name`, '
            . "`contact_payload_json`, {$cCol}`submission_status`, `requested_action`, `occurred_at`, "
            . '`ip_address`, `user_agent`, `source`, `language_code`, `consent_version`, '
            . '`special_access`, `created_at`, `updated_at`, `created_by`, `owner`) '
            . "VALUES (:uuid, 'newsletter', 'newsletter', :cmp, :email, :fn, :ln, :payload, {$cPh}:st, :act, :occ, "
            . ':ip, :ua, :src, :lang, :ver, :acc, :cat, :uat, :cby, :own)';

        $params = [
            ':uuid' => $uuid, ':cmp' => $campaign, ':email' => $email,
            ':fn' => mb_substr(trim((string) ($event['first_name'] ?? '')), 0, 64, 'UTF-8'),
            ':ln' => $this->nullableTrim($event['last_name'] ?? null, 64),
            ':payload' => $this->encodeOptionalJson($rawPayload), ':st' => $status, ':act' => $action, ':occ' => $occ,
            ':ip' => $this->nullableTrim($event['ip_address'] ?? null, 45),
            ':ua' => $this->nullableTrim($event['user_agent'] ?? null, 512),
            ':src' => trim((string) ($event['source'] ?? '')) ?: 'shop_plugin',
            ':lang' => trim((string) ($event['language_code'] ?? '')) ?: 'en',
            ':ver' => $this->nullableTrim($consentVer, 64), ':acc' => (int) ($event['special_access'] ?? 1),
            ':cat' => trim((string) ($event['created_at'] ?? '')) ?: $now,
            ':uat' => trim((string) ($event['updated_at'] ?? '')) ?: $now, ':cby' => $createdBy, ':own' => $ownerId,
        ];
        if ($hasConsents) {
            $params[':cjson'] = $consentsJson;
        }
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function findById(int $id): ?array
    {
        $where = "`id` = :id AND `form_type` = 'newsletter'";
        return $id > 0 ? $this->fetchSingleRow($this->prefix . self::SUBMISSIONS_TABLE, $where, [':id' => $id]) : null;
    }

    public function findByEventUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        $where = "`event_uuid` = :u AND `form_type` = 'newsletter'";
        return $clean !== ''
            ? $this->fetchSingleRow($this->prefix . self::SUBMISSIONS_TABLE, $where, [':u' => $clean]) : null;
    }

    public function findLatestEffectiveEventsByEmail(string $email, ?int $strictOwnerUserId = null): array
    {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return [];
        }
        $table = $this->prefix . self::SUBMISSIONS_TABLE;
        $ownerClause = ($strictOwnerUserId !== null && $strictOwnerUserId > 1)
            ? ' AND (`owner` = :uid OR `owner` = 1)' : '';
        $sql = "SELECT {$this->eventColumns()} FROM `{$table}` "
            . "WHERE `email` = :email AND `form_type` = 'newsletter' AND `special_access` = 1 "
            . "AND `submission_status` != 'error'{$ownerClause} ORDER BY `occurred_at` DESC, `id` DESC";
        $params = [':email' => $cleanEmail]
            + (($strictOwnerUserId !== null && $strictOwnerUserId > 1) ? [':uid' => $strictOwnerUserId] : []);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $seenLower = [];
        $latestByCampaign = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cmp = trim((string) ($row['campaign_public_name'] ?? ''));
            $lower = $cmp !== '' ? mb_strtolower($cmp, 'UTF-8') : '';
            if ($lower !== '' && !isset($seenLower[$lower])) {
                $seenLower[$lower] = true;
                $latestByCampaign[$cmp] = $row;
            }
        }

        return $latestByCampaign;
    }

    public function hasBlockedEventsForEmail(string $email): bool
    {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') { return false; }
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `{$this->prefix}" . self::SUBMISSIONS_TABLE . "` WHERE `email` = :email "
            . "AND `form_type` = 'newsletter' AND `special_access` = 0 LIMIT 1"
        );
        $stmt->execute([':email' => $cleanEmail]);

        return $stmt->fetchColumn() !== false;
    }

    public function resolveVerifiedShopUserIdByEmail(string $email): ?int
    {
        $cleanEmail = strtolower(trim($email));
        $usersTable = $this->prefix . 'mod_users_records';
        if ($cleanEmail === '' || SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) === []) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$usersTable}` WHERE LOWER(`email`) = :email AND `special_access` = 1 "
            . 'ORDER BY `id` ASC LIMIT 1'
        );
        $stmt->execute([':email' => $cleanEmail]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : null;
    }

    public function claimUnlinkedEventsForUser(string $email, int $userId): void
    {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '' || $userId <= 1) { return; }
        $this->pdo->prepare(
            "UPDATE `{$this->prefix}" . self::SUBMISSIONS_TABLE . "` SET `owner` = :uid, `updated_at` = :now "
            . "WHERE `email` = :email AND `form_type` = 'newsletter' AND `owner` = 1 AND `special_access` = 1"
        )->execute([':uid' => $userId, ':now' => gmdate(self::TS_FORMAT), ':email' => $cleanEmail]);
    }

    public function createToken(array $tokenData): int
    {
        $table = $this->prefix . self::TOKENS_TABLE;
        $campaigns = CampaignPublicNameListParser::parse($tokenData['campaigns'] ?? []);
        $campaignsJson = json_encode(array_values($campaigns), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $ownerUserId = isset($tokenData['owner_user_id']) && (int) $tokenData['owner_user_id'] > 0
            ? (int) $tokenData['owner_user_id'] : null;
        $hasConsents = $this->hasColumn($table, 'consents_json');
        $cCol = $hasConsents ? self::COL_CONSENTS_SQL : '';
        $cPh = $hasConsents ? ':cjson, ' : '';

        $sql = "INSERT INTO `{$table}` "
            . "(`email`, `first_name`, `last_name`, `contact_payload_json`, {$cCol}`purpose`, `token_hash`, "
            . '`campaigns_json`, `metadata_json`, `owner_user_id`, `expires_at`, `created_at`) '
            . "VALUES (:email, :fn, :ln, :payload, {$cPh}:purpose, :hash, :cmps, :meta, :uid, :exp, :cat)";
        $params = [
            ':email' => strtolower(trim((string) ($tokenData['email'] ?? ''))),
            ':fn' => mb_substr(trim((string) ($tokenData['first_name'] ?? '')), 0, 64, 'UTF-8'),
            ':ln' => $this->nullableTrim($tokenData['last_name'] ?? null, 64),
            ':payload' => $this->encodeOptionalJson($tokenData['contact_payload'] ?? null),
            ':purpose' => (string) $tokenData['purpose'], ':hash' => (string) $tokenData['token_hash'],
            ':cmps' => $campaignsJson, ':meta' => $this->encodeOptionalJson($tokenData['metadata'] ?? null),
            ':uid' => $ownerUserId, ':exp' => (string) $tokenData['expires_at'], ':cat' => gmdate(self::TS_FORMAT),
        ];
        if ($hasConsents) {
            $params[':cjson'] = $this->encodeOptionalJson($tokenData['consents_json'] ?? null);
        }
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function findTokenByHash(string $tokenHash, string $purpose): ?array
    {
        $table = $this->prefix . self::TOKENS_TABLE;
        $cSel = $this->hasColumn($table, 'consents_json') ? self::COL_CONSENTS_SQL : '';
        $sql = "SELECT `id` AS `token_id`, `email`, `first_name`, `last_name`, `contact_payload_json`, {$cSel}"
            . '`purpose`, `token_hash`, `campaigns_json`, `metadata_json`, `owner_user_id`, '
            . '`expires_at`, `used_at`, `revoked_at`, `created_at` '
            . "FROM `{$table}` WHERE `token_hash` = :hash AND `purpose` = :purpose LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':hash' => $tokenHash, ':purpose' => $purpose]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markTokenUsed(int $tokenId, string $usedAt): bool
    {
        $table = $this->prefix . self::TOKENS_TABLE;
        $stmt = $this->pdo->prepare(
            "UPDATE `{$table}` SET `used_at` = :used_at "
            . 'WHERE `id` = :id AND `used_at` IS NULL AND `revoked_at` IS NULL'
        );
        $stmt->execute([':used_at' => $usedAt, ':id' => $tokenId]);
        $marked = $stmt->rowCount() > 0;
        $cmsTier = ActiveTierContext::tier($this->prefix);
        if ($marked && (new TierResidencyPolicy($this->pdo))->isOnDemandTier($cmsTier, $this->pdo)) {
            (new SqlOnDemandEvictionRepository($this->pdo))->purgeConsumedOrExpiredNewsletterTokens($cmsTier);
        }

        return $marked;
    }

    public function revokeActiveTokensByEmail(string $email, string $purpose, string $revokedAt): void
    {
        $table = $this->prefix . self::TOKENS_TABLE;
        $this->pdo->prepare(
            "UPDATE `{$table}` SET `revoked_at` = :revoked_at "
            . 'WHERE `email` = :email AND `purpose` = :purpose AND `used_at` IS NULL AND `revoked_at` IS NULL'
        )->execute([':revoked_at' => $revokedAt, ':email' => strtolower(trim($email)), ':purpose' => $purpose]);
    }

    public function countOpenTokensByEmail(string $email, string $purpose, string $now): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->prefix}" . self::TOKENS_TABLE . '` WHERE `email` = :email '
            . 'AND `purpose` = :purpose AND `used_at` IS NULL AND `revoked_at` IS NULL AND `expires_at` > :now'
        );
        $stmt->execute([':email' => strtolower(trim($email)), ':purpose' => $purpose, ':now' => $now]);
        return (int) $stmt->fetchColumn();
    }

    public function findLatestTokenCreatedAt(string $email, ?string $purpose = null): ?string
    {
        $purposeSql = $purpose !== null ? ' AND `purpose` = :purpose' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `created_at` FROM `{$this->prefix}" . self::TOKENS_TABLE . "` WHERE `email` = :email{$purposeSql} "
            . 'ORDER BY `created_at` DESC, `id` DESC LIMIT 1'
        );
        $params = [':email' => strtolower(trim($email))] + ($purpose !== null ? [':purpose' => $purpose] : []);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    public function fetchAllowedCampaignCatalog(): array
    {
        $wTable = $this->prefix . 'core_layout_widgets';
        $widgetRows = [];
        foreach (['params_json', 'config_json'] as $col) {
            if ($this->hasColumn($wTable, $col)) {
                array_push(
                    $widgetRows,
                    ...$this->fetchRawColumnList(
                        $wTable,
                        "SELECT `{$col}` FROM `%s` WHERE `widget_type` = 'newsletter' AND `special_access` = 1 "
                        . 'ORDER BY `sort_order` ASC, `id` ASC'
                    )
                );
            }
        }
        $fallbacks = array_merge(
            $this->fetchRawColumnList(
                $this->prefix . 'core_settings_records',
                "SELECT `setting_value` FROM `%s` WHERE `setting_key` IN ('cms.newsletter_campaigns', "
                . "'cms.newsletter_default_category') AND `special_access` = 1 ORDER BY `id` ASC"
            ),
            $this->fetchRawColumnList(
                $this->prefix . self::SUBMISSIONS_TABLE,
                "SELECT DISTINCT `campaign_public_name` FROM `%s` WHERE `form_type` = 'newsletter' "
                . 'AND `special_access` = 1 ORDER BY `id` ASC LIMIT 50'
            )
        );

        return NewsletterPluginConsentSpecParser::buildCatalogFromWidgetPayloads(
            $widgetRows, $fallbacks, self::DEFAULT_CAMPAIGN_NAME
        );
    }

    public static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function hasColumn(string $table, string $column): bool
    {
        return isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $table)[$column]);
    }

    /** @param array<string, mixed> $params @return array<string, mixed>|null */
    private function fetchSingleRow(string $table, string $where, array $params): ?array
    {
        $stmt = $this->pdo->prepare("SELECT {$this->eventColumns()} FROM `{$table}` WHERE {$where} LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<mixed> */
    private function fetchRawColumnList(string $table, string $sqlFormat): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return [];
        }
        $stmt = $this->pdo->query(sprintf($sqlFormat, $table));
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    }

    private function resolveOwnerId(mixed $explicitOwner, string $email): int
    {
        return (is_numeric($explicitOwner) && (int) $explicitOwner > 1)
            ? (int) $explicitOwner : ($this->resolveVerifiedShopUserIdByEmail($email) ?? 1);
    }

    private function normalizeStatus(string $raw): string
    {
        $clean = strtolower(trim($raw));
        return in_array($clean, ['subscribed', 'confirmed', 'unsubscribed', 'error'], true) ? $clean : 'subscribed';
    }

    private function normalizeAction(string $rawAction, string $status): string
    {
        $clean = strtolower(trim($rawAction));
        return in_array($clean, ['subscribe', 'confirm', 'unsubscribe'], true)
            ? $clean
            : match ($status) {
                'confirmed' => 'confirm', 'unsubscribed' => 'unsubscribe', default => 'subscribe',
            };
    }

    private function nullableTrim(mixed $val, int $max): ?string
    {
        $clean = is_scalar($val) ? trim((string) $val) : '';
        return $clean !== '' ? mb_substr($clean, 0, $max, 'UTF-8') : null;
    }

    private function encodeOptionalJson(mixed $raw): ?string
    {
        if (is_string($raw)) {
            $t = trim($raw);
            return ($t !== '' && $t !== '{}' && $t !== '[]') ? $t : null;
        }
        $enc = (is_array($raw) && $raw !== [])
            ? json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
        return $enc !== false ? $enc : null;
    }

    private function eventColumns(): string
    {
        $hasConsents = $this->hasColumn($this->prefix . self::SUBMISSIONS_TABLE, 'consents_json');
        $cCol = $hasConsents ? self::COL_CONSENTS_SQL : '';

        return '`id`, `event_uuid`, `campaign_public_name`, `email`, `first_name`, `last_name`, '
            . "`contact_payload_json`, {$cCol}`submission_status` AS `newsletter_status`, `requested_action`, "
            . '`occurred_at`, `ip_address`, `user_agent`, `source`, `language_code`, `consent_version`, '
            . '`special_access`, `created_at`, `updated_at`, `created_by`, `owner`';
    }
}
