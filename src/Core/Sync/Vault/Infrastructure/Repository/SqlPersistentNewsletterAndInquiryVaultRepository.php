<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Application\Security\ShareGrantEnvelopeSigner;
use App\Core\Sync\Vault\Application\Service\PersistentShareGrantService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterMailerService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterTokenService;
use Exception;
use PDO;

/**
 * Authoritative `Persistent`-Tier Handler for On-Demand Newsletter Share-Grant Write-Backs.
 */
final readonly class SqlPersistentNewsletterAndInquiryVaultRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private PersistentShareGrantService $grantService;

    public function __construct(
        private PDO $pdo,
        ?ShareGrantEnvelopeSigner $signer = null,
        private ?SystemMailSenderServiceInterface $mailSender = null,
    ) {
        $this->grantService = new PersistentShareGrantService($this->pdo, $signer);
    }

    /** @param array<string, mixed> $payload */
    public function applyNewsletterSubscribeRequest(AppTier $tier, array $payload): ?int
    {
        $table = $tier->moduleTable('form_submissions');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $campaigns = self::normalizeStringList($payload['campaigns'] ?? []);
        if (!$this->isEligibleNewsletterTarget($table, $email) || $campaigns === []) {
            return null;
        }
        $latest = $this->loadLatestNewsletterStatusMap($table, $email);
        $toConfirm = $this->filterUnconfirmedCampaigns($campaigns, $latest);
        if ($toConfirm === []) {
            return null;
        }
        $actorId = $this->resolveDefaultUserId($tier);
        $lastId = $this->persistInitialSubscribedRows($table, $email, $toConfirm, $latest, $payload, $actorId);
        $grant = $this->issueDoiShareGrant($tier, $email, $toConfirm, $payload, $actorId);
        $this->dispatchShareGrantEmail($tier, $grant['envelope'], $toConfirm, $payload, isDoi: true);

        return $lastId ?? 1;
    }

    /** @param array<string, mixed> $payload */
    public function applyNewsletterConfirmSubmission(AppTier $tier, array $payload): ?int
    {
        $sel = trim((string) ($payload['grant_selector'] ?? ''));
        $gp = $this->consumeActiveNewsletterGrant($tier, $sel, 'newsletter_confirm');
        $table = $tier->moduleTable('form_submissions');
        $email = is_array($gp) ? strtolower(trim((string) ($gp['email'] ?? ''))) : '';
        $campaigns = is_array($gp) ? self::normalizeStringList($gp['campaigns'] ?? []) : [];
        if ($gp === null || $campaigns === [] || !$this->isEligibleNewsletterTarget($table, $email)) {
            return null;
        }
        $actorId = $this->resolveDefaultUserId($tier);
        $rawContactJson = self::encodeNullableJson($gp['contact_payload'] ?? null);
        $ver = (string) (($gp['consent_version'] ?? '') ?: CmsNewsletterService::CONSENT_VERSION);
        $lang = (string) (($gp['language_code'] ?? '') ?: 'en');
        $lastId = null;
        foreach ($campaigns as $cmp) {
            $lastId = $this->insertNewsletterLedgerRow($table, [
                'campaign_public_name' => $cmp, 'email' => $email, 'first_name' => (string) ($gp['first_name'] ?? ''),
                'last_name' => $gp['last_name'] ?? null, 'newsletter_status' => 'confirmed',
                'requested_action' => 'confirm', 'source' => 'on_demand_share_grant_doi', 'language_code' => $lang,
                'consent_version' => $ver, 'raw_contact_payload_json' => $rawContactJson,
                'created_by' => $actorId, 'owner' => $actorId,
            ]);
        }
        return $lastId;
    }

    /** @param array<string, mixed> $payload */
    public function applyNewsletterUnsubscribeLinkRequest(AppTier $tier, array $payload): ?int
    {
        $table = $tier->moduleTable('form_submissions');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        if (!$this->isEligibleNewsletterTarget($table, $email)) {
            return null;
        }
        [$active, $firstName, $lang] = $this->extractActiveSubscriptionSummary(
            $this->loadLatestNewsletterStatusMap($table, $email),
            trim((string) ($payload['locale'] ?? '')) ?: 'en'
        );
        if ($active === []) {
            return null;
        }
        $grant = $this->grantService->issueShareGrant($tier, [
            'grant_kind' => 'newsletter_manage', 'target_module' => 'forms', 'target_record_id' => 0,
            'allowed_actions' => ['view', 'newsletter_manage'], 'max_uses' => 1, 'expires_in_seconds' => 86400,
            'created_by' => $this->resolveDefaultUserId($tier),
            'resource_payload' => [
                'title' => 'Newsletter Subscription Preferences', 'masked_email' => self::maskEmail($email),
                'email' => $email, 'first_name' => $firstName, 'active_campaigns' => $active, 'language_code' => $lang,
            ],
        ]);
        $this->dispatchShareGrantEmail($tier, $grant['envelope'], $active, [
            'email' => $email, 'first_name' => $firstName,
            'language_code' => $lang, 'request_host' => $payload['request_host'] ?? null,
        ], isDoi: false);
        return 1;
    }

    /** @param array<string, mixed> $payload */
    public function applyNewsletterManageSubmission(AppTier $tier, array $payload): ?int
    {
        $sel = trim((string) ($payload['grant_selector'] ?? ''));
        $gp = $this->consumeActiveNewsletterGrant($tier, $sel, 'newsletter_manage');
        $table = $tier->moduleTable('form_submissions');
        $email = is_array($gp) ? strtolower(trim((string) ($gp['email'] ?? ''))) : '';
        if ($gp === null || !$this->isEligibleNewsletterTarget($table, $email)) {
            return null;
        }
        $active = self::normalizeStringList($gp['active_campaigns'] ?? []);
        $keep = !empty($payload['unsubscribe_all']) ? [] : self::normalizeStringList($payload['keep_campaigns'] ?? []);
        $removed = $this->computeRemovedCampaigns($active, $keep);
        if ($removed === []) {
            return null;
        }
        $actorId = $this->resolveDefaultUserId($tier);
        $lang = (string) (($gp['language_code'] ?? '') ?: 'en');
        $lastId = null;
        foreach ($removed as $cmp) {
            $lastId = $this->insertNewsletterLedgerRow($table, [
                'campaign_public_name' => $cmp, 'email' => $email, 'first_name' => (string) ($gp['first_name'] ?? ''),
                'newsletter_status' => 'unsubscribed', 'requested_action' => 'unsubscribe',
                'source' => 'on_demand_share_grant_unsub', 'language_code' => $lang,
                'consent_version' => CmsNewsletterService::CONSENT_VERSION,
                'created_by' => $actorId, 'owner' => $actorId,
            ]);
        }
        return $lastId;
    }

    private function isEligibleNewsletterTarget(string $table, string $email): bool
    {
        return $email !== ''
            && SqlTableSchemaHelper::tableExists($this->pdo, $table)
            && !$this->hasBlockedNewsletterEmail($table, $email);
    }

    /** @param list<string> $campaigns @param array<string, array<string, mixed>> $latest @return list<string> */
    private function filterUnconfirmedCampaigns(array $campaigns, array $latest): array
    {
        $out = [];
        foreach ($campaigns as $c) {
            if (($latest[mb_strtolower($c, 'UTF-8')]['newsletter_status'] ?? '') !== 'confirmed') {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** @param list<string> $toConfirm @param array<string, array<string, mixed>> $latest
     *  @param array<string, mixed> $payload */
    private function persistInitialSubscribedRows(
        string $table, string $email, array $toConfirm, array $latest, array $payload, int $actorId,
    ): ?int {
        $lang = trim((string) ($payload['language_code'] ?? 'en')) ?: 'en';
        $fn = mb_substr(trim((string) ($payload['first_name'] ?? '')), 0, 64);
        $ln = isset($payload['last_name']) ? mb_substr(trim((string) $payload['last_name']), 0, 64) : null;
        $contactJson = self::encodeNullableJson($payload['contact_payload'] ?? null);
        $ver = trim((string) ($payload['consent_version'] ?? '')) ?: CmsNewsletterService::CONSENT_VERSION;
        $src = trim((string) ($payload['source'] ?? 'on_demand_doi')) ?: 'on_demand_doi';
        $lastId = null;
        foreach ($toConfirm as $cmp) {
            if (($latest[mb_strtolower($cmp, 'UTF-8')]['newsletter_status'] ?? '') !== 'subscribed') {
                $lastId = $this->insertNewsletterLedgerRow($table, [
                    'campaign_public_name' => $cmp, 'email' => $email, 'first_name' => $fn, 'last_name' => $ln,
                    'newsletter_status' => 'subscribed', 'requested_action' => 'subscribe', 'source' => $src,
                    'language_code' => $lang, 'consent_version' => $ver,
                    'ip_address' => $payload['ip_address'] ?? null, 'user_agent' => $payload['user_agent'] ?? null,
                    'raw_contact_payload_json' => $contactJson, 'created_by' => $actorId, 'owner' => $actorId,
                ]);
            }
        }
        return $lastId;
    }

    /** @param list<string> $toConfirm @param array<string, mixed> $payload
     *  @return array{grant_uuid: string, grant_selector: string, envelope: string, expires_at: string} */
    private function issueDoiShareGrant(
        AppTier $tier, string $email, array $toConfirm, array $payload, int $actorId,
    ): array {
        $ttl = max(1, min(168, (int) ($payload['ttl_hours'] ?? 24))) * 3600;
        $ln = isset($payload['last_name']) ? mb_substr(trim((string) $payload['last_name']), 0, 64) : null;
        $ver = trim((string) ($payload['consent_version'] ?? '')) ?: CmsNewsletterService::CONSENT_VERSION;
        return $this->grantService->issueShareGrant($tier, [
            'grant_kind' => 'newsletter_confirm', 'target_module' => 'forms', 'target_record_id' => 0,
            'allowed_actions' => ['view', 'newsletter_confirm'], 'max_uses' => 1,
            'expires_in_seconds' => $ttl, 'created_by' => $actorId,
            'resource_payload' => [
                'title' => 'Newsletter Subscription Confirmation', 'masked_email' => self::maskEmail($email),
                'email' => $email, 'first_name' => mb_substr(trim((string) ($payload['first_name'] ?? '')), 0, 64),
                'last_name' => $ln, 'campaigns' => $toConfirm, 'consent_version' => $ver,
                'language_code' => trim((string) ($payload['language_code'] ?? 'en')) ?: 'en',
                'contact_payload' => is_array($payload['contact_payload'] ?? null) ? $payload['contact_payload'] : null,
            ],
        ]);
    }

    /** @param array<string, array<string, mixed>> $latest @return array{0: list<string>, 1: string, 2: string} */
    private function extractActiveSubscriptionSummary(array $latest, string $fallbackLang): array
    {
        [$active, $firstName, $lang] = [[], '', $fallbackLang];
        foreach ($latest as $row) {
            if (!in_array((string) ($row['newsletter_status'] ?? ''), ['confirmed', 'subscribed'], true)) {
                continue;
            }
            $active[] = (string) $row['campaign_public_name'];
            if ($firstName === '' && trim((string) ($row['first_name'] ?? '')) !== '') {
                $firstName = trim((string) $row['first_name']);
            }
            if (trim((string) ($row['language_code'] ?? '')) !== '') {
                $lang = trim((string) $row['language_code']);
            }
        }
        return [$active, $firstName, $lang];
    }

    /** @param list<string> $active @param list<string> $keep @return list<string> */
    private function computeRemovedCampaigns(array $active, array $keep): array
    {
        $keepLower = array_flip(array_map(static fn(string $c): string => mb_strtolower($c, 'UTF-8'), $keep));
        return array_values(array_filter(
            $active,
            static fn(string $c): bool => !isset($keepLower[mb_strtolower($c, 'UTF-8')])
        ));
    }

    /** @return array<string, mixed>|null */
    private function consumeActiveNewsletterGrant(AppTier $tier, string $selector, string $expectedKind): ?array
    {
        $grantsTable = $tier->coreTable('ephemeral_share_grants');
        if ($selector === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $grantsTable)) {
            return null;
        }
        $qGrants = SqlIdentifierValidator::quote($grantsTable);
        $now = gmdate(self::TS_MICRO);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `resource_payload_json`, `max_uses`, `used_count` FROM {$qGrants} "
            . 'WHERE `grant_selector` = :gs AND `grant_kind` = :gk AND `special_access` = 1 '
            . 'AND `revoked_at` IS NULL AND `expires_at` > :now LIMIT 1'
        );
        $stmt->execute([':gs' => $selector, ':gk' => $expectedKind, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $max = is_array($row) && isset($row['max_uses']) && (int) $row['max_uses'] > 0 ? (int) $row['max_uses'] : 1;
        if (!is_array($row) || (int) ($row['used_count'] ?? 0) >= $max) {
            return null;
        }
        $this->pdo->prepare(
            "UPDATE {$qGrants} SET `used_count` = `used_count` + 1, `revoked_at` = :rev, "
            . '`special_access` = 0, `updated_at` = :uat WHERE `id` = :id'
        )->execute([':rev' => $now, ':uat' => $now, ':id' => (int) $row['id']]);
        $decoded = is_string($row['resource_payload_json'] ?? null)
            ? json_decode($row['resource_payload_json'], true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    private function hasBlockedNewsletterEmail(string $table, string $email): bool
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $tf = isset($cols['form_type']) ? " AND `form_type` = 'newsletter'" : '';
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$quoted} WHERE LOWER(`email`) = :em{$tf} AND `special_access` = 0 LIMIT 1"
        );
        $stmt->execute([':em' => $email]);
        $blocked = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $blocked;
    }

    /** @return array<string, array<string, mixed>> */
    private function loadLatestNewsletterStatusMap(string $table, string $email): array
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $sc = isset($cols['submission_status']) ? 'submission_status' : 'newsletter_status';
        $tf = isset($cols['form_type']) ? " AND `form_type` = 'newsletter'" : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `campaign_public_name`, `{$sc}` AS `newsletter_status`, `first_name`, `language_code` "
            . "FROM {$quoted} WHERE LOWER(`email`) = :em{$tf} AND `special_access` = 1 AND `{$sc}` != 'error' "
            . 'ORDER BY `occurred_at` DESC, `id` DESC LIMIT 100'
        );
        $stmt->execute([':em' => $email]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cmp = trim((string) ($row['campaign_public_name'] ?? ''));
            if ($cmp !== '') {
                $map[mb_strtolower($cmp, 'UTF-8')] ??= $row;
            }
        }
        return $map;
    }

    /** @param array<string, mixed> $values */
    private function insertNewsletterLedgerRow(string $table, array $values): int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (isset($values['newsletter_status'], $cols['submission_status'])) {
            $values['submission_status'] = $values['newsletter_status'];
        }
        $now = gmdate(self::TS_MICRO);
        $merged = [
            'event_uuid' => self::generateUuidV4(), 'form_key' => 'newsletter', 'form_type' => 'newsletter',
            'occurred_at' => $now, 'special_access' => 1, 'created_at' => $now, 'updated_at' => $now,
        ] + $values;
        [$colSql, $phSql, $params] = [[], [], []];
        foreach ($merged as $col => $val) {
            if (isset($cols[$col])) {
                $colSql[] = SqlIdentifierValidator::quote($col);
                $phSql[] = ':c_' . $col;
                $params[':c_' . $col] = $val;
            }
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $sql = "INSERT INTO {$quoted} (" . implode(', ', $colSql) . ') VALUES (' . implode(', ', $phSql) . ')';
        $this->pdo->prepare($sql)->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<string> $campaigns @param array<string, mixed> $meta */
    private function dispatchShareGrantEmail(
        AppTier $tier, string $envelope, array $campaigns, array $meta, bool $isDoi,
    ): void {
        try {
            $sender = $this->mailSender ?? new SystemMailSenderService($this->pdo, tablePrefix: $tier->prefix());
            $tokSvc = new CmsNewsletterTokenService(pdo: $this->pdo, tier: $tier);
            $mailer = new CmsNewsletterMailerService($sender, $tokSvc, new CmsConfigService());
            $email = strtolower(trim((string) ($meta['email'] ?? '')));
            $fn = trim((string) ($meta['first_name'] ?? ''));
            $loc = trim((string) ($meta['language_code'] ?? 'en')) ?: 'en';
            $host = is_string($meta['request_host'] ?? null) ? $meta['request_host'] : null;
            $isDoi ? $mailer->sendDoiConfirmationEmail($email, $fn, 'share:' . $envelope, $campaigns, $loc, $host)
                : $mailer->sendUnsubscribeConfirmationEmail($email, $fn, 'share:' . $envelope, $campaigns, $loc, $host);
        } catch (Exception $e) {
            error_log('[SqlPersistentNewsletterAndInquiryVaultRepository] Mail dispatch skipped: ' . $e->getMessage());
        }
    }

    private function resolveDefaultUserId(AppTier $tier): int
    {
        return (new SqlPersistentShareGrantRepository($this->pdo))->resolveDefaultUserId($tier);
    }

    private static function encodeNullableJson(mixed $raw): ?string
    {
        $enc = is_array($raw) ? json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
        return is_string($enc) ? $enc : null;
    }

    /** @return list<string> */
    private static function normalizeStringList(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $out[] = mb_substr(trim((string) $item), 0, 191);
            }
        }
        return array_values(array_unique($out));
    }
    private static function maskEmail(string $email): string
    {
        $p = explode('@', strtolower(trim($email)), 2);
        return count($p) === 2 ? substr($p[0], 0, min(2, strlen($p[0]))) . '***@' . $p[1] : '***';
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
