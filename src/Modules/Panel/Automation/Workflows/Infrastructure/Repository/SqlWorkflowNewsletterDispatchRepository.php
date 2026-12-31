<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL repository for `#65 Workflows` newsletter campaign dispatch and RFC 8058 header-aware mail queueing.
 *
 * Evaluates effective consent state by selecting Contacts (`special_access = 1`) whose latest non-`error`
 * event `(occurred_at DESC, id DESC)` in `#95 Newsletter` for a given `#105 Campaign` is `confirmed`.
 */
final readonly class SqlWorkflowNewsletterDispatchRepository
{
    private string $tablePrefix;
    private string $crmPrefix;
    private SqlWorkflowDomainActionRepository $domainRepo;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowDomainActionRepository $domainRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $ownTier = AppTier::tryFromPrefix($this->tablePrefix);
        $workloadTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $this->crmPrefix = ($ownTier !== null && $ownTier->isControlPlane() && $workloadTier !== null)
            ? $workloadTier->prefix()
            : $this->tablePrefix;
        $this->domainRepo = $domainRepo ?? new SqlWorkflowDomainActionRepository($this->pdo, $this->tablePrefix);
    }

    /** @return array<string, mixed>|null */
    public function findSubscriberById(int $recordId): ?array
    {
        $tables = $this->resolveCrmTables();
        if ($this->pdo === null || $recordId <= 0 || $tables === null) {
            return null;
        }
        [$qNwl, $qCnt, $qCmp] = $tables;
        $stmt = $this->pdo->prepare(
            "SELECT nwl.`id`, nwl.`contact_id`, nwl.`campaign_id`,
                    COALESCE(NULLIF(cmp.`public_name`, ''), cmp.`name`, nwl.`campaign_public_name`)
                        AS `campaign_public_name`,
                    cnt.`first_name`, cnt.`last_name`, cnt.`email`,
                    nwl.`submission_status` AS `newsletter_status`,
                    COALESCE(NULLIF(nwl.`language_code`, ''), cnt.`locale`) AS `language_code`,
                    nwl.`special_access`, nwl.`owner`,
                    cnt.`special_access` AS `contact_special_access`
             FROM {$qNwl} nwl
             LEFT JOIN {$qCnt} cnt ON cnt.`id` = nwl.`contact_id`
             LEFT JOIN {$qCmp} cmp ON cmp.`id` = nwl.`campaign_id`
             WHERE nwl.`id` = :id AND nwl.`form_type` = 'newsletter'
             LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $contactId = (int) ($row['contact_id'] ?? 0);
        $campaignId = (int) ($row['campaign_id'] ?? 0);
        $hasActiveLinks = (int) ($row['contact_special_access'] ?? 0) === 1 && $contactId > 0 && $campaignId > 0;
        $row['newsletter_status'] = $hasActiveLinks
            ? $this->resolveLatestEffectiveStatus($qNwl, $contactId, $campaignId)
            : 'unsubscribed';

        return $row;
    }

    /**
     * Finds unique confirmed subscribers whose latest non-`error` event for the target campaign is `confirmed`.
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveSubscribers(
        ?string $requiredCampaign = null,
        int $limit = 500,
        ?int $campaignId = null,
    ): array {
        $tables = $this->resolveCrmTables();
        if ($this->pdo === null || $tables === null) {
            return [];
        }
        [$qNwl, $qCnt, $qCmp] = $tables;
        $safeLimit = max(1, min(2000, $limit));

        $cmpRaw = $this->crmPrefix . 'mod_campaigns_records';
        $cmpCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $cmpRaw);
        $consentClauses = ["cmp.`campaign_category` = 'newsletter'"];
        foreach (['processing_purpose', 'consent_text'] as $cCol) {
            if (isset($cmpCols[$cCol])) {
                $consentClauses[] = "(cmp.`{$cCol}` IS NOT NULL AND TRIM(cmp.`{$cCol}`) != '')";
            }
        }
        $where = [
            'nwl.`special_access` = 1',
            "nwl.`form_type` = 'newsletter'",
            "nwl.`submission_status` != 'error'",
            'nwl.`contact_id` IS NOT NULL',
            'nwl.`campaign_id` IS NOT NULL',
            'cnt.`special_access` = 1',
            "cnt.`email` IS NOT NULL AND cnt.`email` != ''",
            'cmp.`special_access` = 1',
            '(' . implode(' OR ', $consentClauses) . ')',
        ];
        $params = [];
        if ($campaignId !== null && $campaignId > 0) {
            $where[] = 'nwl.`campaign_id` = :cmp_id';
            $params[':cmp_id'] = $campaignId;
        } elseif ($requiredCampaign !== null && trim($requiredCampaign) !== '' && trim($requiredCampaign) !== '*') {
            $where[] = '(LOWER(cmp.`public_name`) = LOWER(:cmp_pub) OR LOWER(cmp.`name`) = LOWER(:cmp_title))';
            $params[':cmp_pub'] = trim($requiredCampaign);
            $params[':cmp_title'] = trim($requiredCampaign);
        }

        $sql = "SELECT nwl.`id`, nwl.`contact_id`, nwl.`campaign_id`,
                       COALESCE(NULLIF(cmp.`public_name`, ''), cmp.`name`, nwl.`campaign_public_name`)
                           AS `campaign_public_name`,
                       cnt.`first_name`, cnt.`last_name`, cnt.`email`,
                       nwl.`submission_status` AS `newsletter_status`,
                       COALESCE(NULLIF(nwl.`language_code`, ''), cnt.`locale`) AS `language_code`,
                       nwl.`special_access`, nwl.`owner`
                FROM {$qNwl} nwl
                INNER JOIN {$qCnt} cnt ON cnt.`id` = nwl.`contact_id`
                INNER JOIN {$qCmp} cmp ON cmp.`id` = nwl.`campaign_id`
                WHERE " . implode(' AND ', $where) . '
                ORDER BY nwl.`occurred_at` DESC, nwl.`id` DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $events */
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return $this->deduplicateConfirmedSubscribers($events, $safeLimit);
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function deduplicateConfirmedSubscribers(array $events, int $safeLimit): array
    {
        $latestByPair = [];
        $dedupedByContact = [];
        foreach ($events as $ev) {
            $pairKey = ((int) $ev['contact_id']) . ':' . ((int) $ev['campaign_id']);
            if (isset($latestByPair[$pairKey])) {
                continue;
            }
            $latestByPair[$pairKey] = true;
            $contactKey = (int) $ev['contact_id'];
            if (
                strtolower((string) ($ev['newsletter_status'] ?? '')) === 'confirmed'
                && !isset($dedupedByContact[$contactKey])
            ) {
                $dedupedByContact[$contactKey] = $ev;
                if (count($dedupedByContact) >= $safeLimit) {
                    break;
                }
            }
        }
        ksort($dedupedByContact);

        return array_values($dedupedByContact);
    }

    /** @param array<string, mixed> $row */
    public function subscriberMatchesCampaign(
        array $row,
        ?string $requiredCampaign = null,
        ?int $requiredCampaignId = null,
    ): bool {
        if ($requiredCampaignId !== null && $requiredCampaignId > 0) {
            return (int) ($row['campaign_id'] ?? 0) === $requiredCampaignId;
        }
        $clean = strtolower(trim((string) $requiredCampaign));
        if ($clean === '' || $clean === '*') {
            return true;
        }

        return strtolower(trim((string) ($row['campaign_public_name'] ?? ''))) === $clean;
    }

    /** @param array<string, mixed> $payload */
    public function enqueueMailWithHeaders(array $payload): ?int
    {
        $headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
        $rawTable = $this->tablePrefix . 'mod_mail_queue_records';
        if (
            $this->pdo === null
            || $headers === []
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'headers_json')
        ) {
            return $this->pdo !== null ? $this->domainRepo->enqueueMailRecord($payload) : null;
        }

        $tplRepo = $this->domainRepo->getMailTemplateRepository();
        $explicitSmtpId = (isset($payload['smtp_id']) && (int) $payload['smtp_id'] > 0)
            ? (int) $payload['smtp_id']
            : null;
        $resolvedSmtpId = $explicitSmtpId ?? $tplRepo->findDefaultSmtpId();
        if ($resolvedSmtpId === null && $tplRepo->hasSmtpTable()) {
            return null;
        }
        $smtpId = $resolvedSmtpId ?? 1;
        $actorId = max(1, (int) ($payload['actor_id'] ?? 1));
        $safeTable = SqlIdentifierValidator::quote($rawTable);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`template_id`, `smtp_id`, `recipient_email`, `recipient_name`, `subject`, "
            . '`body_html`, `body_text`, `headers_json`, `status`, `priority`, `dispatch_mode`, `created_by`, `owner`) '
            . 'VALUES (:tpl_id, :smtp_id, :email, :name, :subject, :html, :text, :hdr, '
            . "'pending', 'normal', 'automatic', :uid, :owner)"
        );
        $stmt->execute([
            ':tpl_id'  => $payload['template_id'] ?? null,
            ':smtp_id' => $smtpId,
            ':email'   => (string) $payload['recipient_email'],
            ':name'    => (string) ($payload['recipient_name'] ?? ''),
            ':subject' => (string) $payload['subject'],
            ':html'    => (string) $payload['body_html'],
            ':text'    => (string) ($payload['body_text'] ?? ''),
            ':hdr'     => (string) json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':uid'     => $actorId,
            ':owner'   => $actorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function resolveLatestEffectiveStatus(string $qNwl, int $contactId, int $campaignId): string
    {
        assert($this->pdo !== null);
        $stmt = $this->pdo->prepare(
            "SELECT `submission_status`
             FROM {$qNwl}
             WHERE `contact_id` = :cnt
               AND `campaign_id` = :cmp
               AND `form_type` = 'newsletter'
               AND `special_access` = 1
               AND `submission_status` != 'error'
             ORDER BY `occurred_at` DESC, `id` DESC
             LIMIT 1"
        );
        $stmt->execute([':cnt' => $contactId, ':cmp' => $campaignId]);
        $status = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));

        return $status !== '' ? $status : 'unsubscribed';
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    private function resolveCrmTables(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $nwl = $this->crmPrefix . 'mod_form_submissions_records';
        $cnt = $this->crmPrefix . 'mod_contacts_records';
        $cmp = $this->crmPrefix . 'mod_campaigns_records';
        foreach ([$nwl, $cnt, $cmp] as $tbl) {
            $cols = SqlIdentifierValidator::isValid($tbl)
                ? SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl)
                : [];
            if ($cols === []) {
                return null;
            }
        }

        return [
            SqlIdentifierValidator::quote($nwl),
            SqlIdentifierValidator::quote($cnt),
            SqlIdentifierValidator::quote($cmp),
        ];
    }
}
