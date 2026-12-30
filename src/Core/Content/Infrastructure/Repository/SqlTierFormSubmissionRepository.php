<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CmsFormSubmissionRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Contract\WriteOnlyIntakeRepositoryInterface;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlWriteOnlyIntakeRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Tier-isolated SQL repository persisting CMS form submissions (`{prefix}mod_form_submissions_records`)
 * and zero-PII conversion counters (`{prefix}mod_form_stats_daily`).
 *
 * @package App\Core\Content\Infrastructure\Repository
 */
final readonly class SqlTierFormSubmissionRepository implements CmsFormSubmissionRepositoryInterface
{
    private const string STATS_SUFFIX = 'mod_form_stats_daily';
    private const string SUBMISSIONS_SUFFIX = 'mod_form_submissions_records';
    private const string REPUTATION_SUFFIX = 'mod_mail_reputation_records';
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    /** @var list<string> Baseline throw-away disposable email sinkhole domains. */
    private const array BASELINE_DISPOSABLE_DOMAINS = [
        'mailinator.com', '10minutemail.com', 'guerrillamail.com', 'tempmail.com',
        'yopmail.com', 'trashmail.com', 'sharklasers.com', 'throwawaymail.com',
    ];

    private AppTier $tier;
    private TierResidencyPolicy $residencyPolicy;
    private WriteOnlyIntakeRepositoryInterface $writeOnlyRepo;

    public function __construct(
        private PDO $pdo,
        ?AppTier $tier = null,
        ?TierResidencyPolicy $residencyPolicy = null,
        ?WriteOnlyIntakeRepositoryInterface $writeOnlyRepo = null,
    ) {
        $this->tier = $tier ?? self::resolveDefaultCmsTier();
        $this->residencyPolicy = $residencyPolicy ?? new TierResidencyPolicy($this->pdo);
        $this->writeOnlyRepo = $writeOnlyRepo ?? new SqlWriteOnlyIntakeRepository($this->pdo, $this->tier);
    }

    public function recordFormView(string $formKey, ?int $pageId = null, ?string $statDate = null): void
    {
        $this->incrementDailyCounter($formKey, $pageId, 'views_count', $statDate);
    }

    public function recordRejectedAttempt(
        string $formKey,
        string $formType,
        ?int $pageId,
        string $rejectionStatus,
        string $errorReason,
        string $ipAddress,
        string $locale,
    ): void {
        $col = $rejectionStatus === 'rejected_spam' ? 'rejected_spam_count' : 'rejected_validation_count';
        $this->incrementDailyCounter($formKey, $pageId, $col);

        $subTable = $this->tier->prefix() . self::SUBMISSIONS_SUFFIX;
        if (
            $this->residencyPolicy->isOnDemandTier($this->tier, $this->pdo)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $subTable)
        ) {
            return;
        }

        $this->insertDirectRow($subTable, [
            'event_uuid'        => self::generateUuidV4(),
            'form_key'          => $formKey,
            'form_type'         => $formType,
            'page_id'           => $pageId,
            'first_name'        => '',
            'submission_status' => $rejectionStatus,
            'requested_action'  => 'submit',
            'error_reason'      => $errorReason,
            'occurred_at'       => gmdate(self::TS_MICRO),
            'ip_address'        => $ipAddress !== '' ? substr($ipAddress, 0, 45) : null,
            'source'            => 'cms_form',
            'language_code'     => $locale !== '' ? substr($locale, 0, 12) : 'en',
            'special_access'    => 1,
        ]);
    }

    public function persistAcceptedSubmission(array $record): WriteOnlyIntakeReceipt
    {
        $formKey = trim((string) ($record['form_key'] ?? 'cms_form')) ?: 'cms_form';
        $pageId = isset($record['page_id']) && (int) $record['page_id'] > 0 ? (int) $record['page_id'] : null;
        $moduleSlug = $this->tier->hasCapability('cms') ? 'cms_forms' : 'forms';
        $isOnDemand = $this->residencyPolicy->isOnDemandTier($this->tier, $this->pdo);

        if ($isOnDemand) {
            $receipt = $this->writeOnlyRepo->insertIntakeRecord($moduleSlug, $record, 'create');
            $this->incrementDailyCounter($formKey, $pageId, 'accepted_count');

            return $receipt;
        }

        $subTable = $this->tier->prefix() . self::SUBMISSIONS_SUFFIX;
        $uuid = isset($record['event_uuid']) && is_string($record['event_uuid']) && trim($record['event_uuid']) !== ''
            ? strtolower(trim($record['event_uuid']))
            : self::generateUuidV4();
        $payload = $record + ['event_uuid' => $uuid];
        $recordId = $this->insertDirectRow($subTable, $payload);
        $this->enqueueOutboxIfAvailable($moduleSlug, $recordId, $uuid, $payload);
        $this->incrementDailyCounter($formKey, $pageId, 'accepted_count');

        return new WriteOnlyIntakeReceipt($recordId, $uuid, $moduleSlug);
    }

    public function isEmailDomainBlocked(string $emailDomain): bool
    {
        $domain = strtolower(trim($emailDomain, " \t\n\r\0\x0B@."));
        if ($domain === '') {
            return false;
        }
        if (in_array($domain, self::BASELINE_DISPOSABLE_DOMAINS, true)) {
            return true;
        }

        return $this->isDomainBlockedInReputationTable($domain);
    }

    public function fetchFormStatistics(
        string $formKey,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $cleanKey = trim($formKey);
        $statsTable = $this->tier->prefix() . self::STATS_SUFFIX;
        $empty = [
            'form_key' => $cleanKey, 'views' => 0, 'accepted' => 0, 'confirmed' => 0,
            'materialized' => 0, 'rejected_spam' => 0, 'rejected_validation' => 0, 'conversion_rate' => 0.0,
        ];
        if ($cleanKey === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $statsTable)) {
            return $empty;
        }

        $qTable = SqlIdentifierValidator::quote($statsTable);
        $where = '`form_key` = :fk';
        $params = [':fk' => $cleanKey];
        if ($fromDate !== null && preg_match(self::DATE_PATTERN, $fromDate) === 1) {
            $where .= ' AND `stat_date` >= :fd';
            $params[':fd'] = $fromDate;
        }
        if ($toDate !== null && preg_match(self::DATE_PATTERN, $toDate) === 1) {
            $where .= ' AND `stat_date` <= :td';
            $params[':td'] = $toDate;
        }

        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(`views_count`), 0) AS `v`, COALESCE(SUM(`accepted_count`), 0) AS `a`, '
            . 'COALESCE(SUM(`confirmed_count`), 0) AS `c`, COALESCE(SUM(`materialized_count`), 0) AS `m`, '
            . 'COALESCE(SUM(`rejected_spam_count`), 0) AS `rs`, COALESCE(SUM(`rejected_validation_count`), 0) AS `rv` '
            . "FROM {$qTable} WHERE {$where}"
        );
        $stmt->execute($params);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return $empty;
        }

        $views = (int) ($row['v'] ?? 0);
        $accepted = (int) ($row['a'] ?? 0);

        return [
            'form_key'            => $cleanKey,
            'views'               => $views,
            'accepted'            => $accepted,
            'confirmed'           => (int) ($row['c'] ?? 0),
            'materialized'        => (int) ($row['m'] ?? 0),
            'rejected_spam'       => (int) ($row['rs'] ?? 0),
            'rejected_validation' => (int) ($row['rv'] ?? 0),
            'conversion_rate'     => $views > 0 ? round(($accepted / $views) * 100, 2) : 0.0,
        ];
    }

    private function isDomainBlockedInReputationTable(string $domain): bool
    {
        $repTable = $this->tier->prefix() . self::REPUTATION_SUFFIX;
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $repTable)) {
            return false;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $repTable);
        $domainCol = self::pickPresentColumn($cols, ['sender_domain', 'domain']);
        $statusCol = self::pickPresentColumn($cols, ['reputation_status', 'status']);
        if ($domainCol === null || $statusCol === null) {
            return false;
        }

        $qTable = SqlIdentifierValidator::quote($repTable);
        $qDom = SqlIdentifierValidator::quote($domainCol);
        $qStat = SqlIdentifierValidator::quote($statusCol);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$qTable} WHERE {$qDom} = :dom AND {$qStat} IN ('blocked', 'disposable', 'blacklisted') "
            . 'AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':dom' => $domain]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $candidates
     */
    private static function pickPresentColumn(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    private function incrementDailyCounter(
        string $formKey,
        ?int $pageId,
        string $counterCol,
        ?string $statDate = null,
    ): void {
        $statsTable = $this->tier->prefix() . self::STATS_SUFFIX;
        $cleanKey = trim($formKey);
        if ($cleanKey === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $statsTable)) {
            return;
        }

        $date = ($statDate !== null && preg_match(self::DATE_PATTERN, $statDate) === 1)
            ? $statDate
            : gmdate('Y-m-d');
        $qTable = SqlIdentifierValidator::quote($statsTable);
        $qCol = SqlIdentifierValidator::quote($counterCol);
        $now = gmdate(self::TS_MICRO);
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';

        $sql = $isSqlite
            ? "INSERT INTO {$qTable} (`stat_date`, `form_key`, `page_id`, {$qCol}, `updated_at`) "
                . 'VALUES (:dt, :fk, :pid, 1, :now) '
                . "ON CONFLICT(`stat_date`, `form_key`) DO UPDATE SET {$qCol} = {$qCol} + 1, "
                . '`page_id` = COALESCE(excluded.`page_id`, `page_id`), `updated_at` = excluded.`updated_at`'
            : "INSERT INTO {$qTable} (`stat_date`, `form_key`, `page_id`, {$qCol}, `updated_at`) "
                . 'VALUES (:dt, :fk, :pid, 1, :now) '
                . "ON DUPLICATE KEY UPDATE {$qCol} = {$qCol} + 1, "
                . '`page_id` = COALESCE(VALUES(`page_id`), `page_id`), `updated_at` = VALUES(`updated_at`)';

        $this->pdo->prepare($sql)->execute([
            ':dt'  => $date,
            ':fk'  => substr($cleanKey, 0, 96),
            ':pid' => ($pageId !== null && $pageId > 0) ? $pageId : null,
            ':now' => $now,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function insertDirectRow(string $table, array $payload): int
    {
        $colsMeta = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($colsMeta === []) {
            return 0;
        }
        $now = gmdate(self::TS_MICRO);
        $enriched = $payload + ['created_at' => $now, 'updated_at' => $now, 'special_access' => 1];
        [$cols, $phs, $params] = [[], [], []];
        foreach ($enriched as $col => $val) {
            if ($col === 'id' || !isset($colsMeta[$col])) {
                continue;
            }
            $cols[] = SqlIdentifierValidator::quote($col);
            $ph = ':' . $col;
            $phs[] = $ph;
            $params[$ph] = self::encodeValue($val);
        }
        if ($cols === []) {
            return 0;
        }

        $qTable = SqlIdentifierValidator::quote($table);
        $this->pdo->prepare(
            "INSERT INTO {$qTable} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')'
        )->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private static function encodeValue(mixed $val): mixed
    {
        if (!is_array($val)) {
            return $val;
        }
        $json = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '{}';
    }

    /** @param array<string, mixed> $payload */
    private function enqueueOutboxIfAvailable(string $moduleSlug, int $recordId, string $uuid, array $payload): void
    {
        if (
            $recordId <= 0
            || SyncExecutionContext::isOriginatingFromSync()
            || SyncExecutionContext::isSuppressed($moduleSlug, 0)
            || SyncExecutionContext::isSuppressed($moduleSlug, $recordId)
        ) {
            return;
        }
        $outboxTable = $this->tier->coreTable('sync_outbox');
        if (SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            (new SqlCoreSyncOutboxRepository($this->pdo, $this->tier))
                ->enqueue($moduleSlug, $recordId, 'create', $payload + ['id' => $recordId], $uuid);
        }
    }

    private static function resolveDefaultCmsTier(): AppTier
    {
        foreach (TierRegistry::all() as $desc) {
            if ($desc->hasCapability('cms')) {
                return AppTier::from($desc->name);
            }
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
