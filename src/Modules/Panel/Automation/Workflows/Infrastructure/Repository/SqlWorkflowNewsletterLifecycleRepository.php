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
 * SQL persistence repository for `#65 Workflows` `#95 Newsletter` lifecycle DAG action blocks.
 */
final readonly class SqlWorkflowNewsletterLifecycleRepository
{
    public const array ALLOWED_CONTACT_FILL_COLUMNS = [
        'first_name', 'last_name', 'phone', 'secondary_phone',
        'c_o', 'job_title', 'address_city', 'address_country',
    ];

    private string $crmPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $ownTier = AppTier::tryFromPrefix($resolved);
        $workloadTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $this->crmPrefix = ($ownTier !== null && $ownTier->isControlPlane() && $workloadTier !== null)
            ? $workloadTier->prefix()
            : $resolved;
    }

    /** @return array<string, mixed>|null */
    public function fetchEventRow(int $recordId): ?array
    {
        if ($this->pdo === null || $recordId <= 0) {
            return null;
        }
        $tableName = $this->crmPrefix . 'mod_form_submissions_records';
        $qNwl = SqlIdentifierValidator::quote($tableName);
        $nwlCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $statusExpr = isset($nwlCols['submission_status'])
            ? '`submission_status` AS `newsletter_status`'
            : '`newsletter_status`';
        $selectList = [
            '`id`', '`contact_id`', '`campaign_id`', '`campaign_public_name`', $statusExpr,
            '`requested_action`', '`error_reason`', '`language_code`', '`source`',
            '`raw_contact_payload_json`', '`created_by`', '`owner`',
        ];
        foreach (['email', 'first_name', 'last_name', 'consents_json', 'consent_version'] as $identityCol) {
            if (isset($nwlCols[$identityCol])) {
                $selectList[] = "`{$identityCol}`";
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $selectList) . " FROM {$qNwl} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function activeContactExists(int $contactId): bool
    {
        return $this->findActiveContactIdentity($contactId) !== null;
    }

    /**
     * @return array{email: string, first_name: string, last_name: ?string}|null
     */
    public function findActiveContactIdentity(int $contactId): ?array
    {
        if ($this->pdo === null || $contactId <= 0) {
            return null;
        }
        $qContacts = SqlIdentifierValidator::quote($this->crmPrefix . 'mod_contacts_records');
        $stmt = $this->pdo->prepare(
            "SELECT `email`, `first_name`, `last_name`
             FROM {$qContacts}
             WHERE `id` = :id AND `special_access` = 1
             LIMIT 1"
        );
        $stmt->execute([':id' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $last = substr(trim((string) ($row['last_name'] ?? '')), 0, 64);

        return [
            'email'      => strtolower(trim((string) ($row['email'] ?? ''))),
            'first_name' => substr(trim((string) ($row['first_name'] ?? '')), 0, 64),
            'last_name'  => $last !== '' ? $last : null,
        ];
    }

    /**
     * Finds a Contact by normalized email (applying `fill-empty-only` on blank fields) or creates a new lead.
     *
     * @param array<string, string> $payload
     * @param array<string, mixed>  $eventData
     * @return array{0: int, 1: string}
     */
    public function findOrCreateContactByEmail(string $email, array $payload, array $eventData): array
    {
        assert($this->pdo !== null);
        $tableName = $this->crmPrefix . 'mod_contacts_records';
        $qContacts = SqlIdentifierValidator::quote($tableName);
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $selectList = ['`id`'];
        if (isset($schemaCols['formatted_name'])) {
            $selectList[] = '`formatted_name`';
        }
        foreach (self::ALLOWED_CONTACT_FILL_COLUMNS as $col) {
            if (isset($schemaCols[$col])) {
                $selectList[] = "`{$col}`";
            }
        }
        $cols = implode(', ', $selectList);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$qContacts} WHERE LOWER(`email`) = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($existing)) {
            $contactId = (int) $existing['id'];
            $this->fillEmptyContactColumns($qContacts, $schemaCols, $contactId, $existing, $payload);

            return [$contactId, 'matched_email'];
        }

        return [$this->insertContactLead($qContacts, $schemaCols, $email, $payload, $eventData), 'created_lead'];
    }

    /** @return array<string, mixed>|null */
    public function findTargetNewsletterCampaign(int $campaignId, string $publicName): ?array
    {
        if ($this->pdo === null || ($campaignId <= 0 && $publicName === '')) {
            return null;
        }
        $campTable = $this->crmPrefix . 'mod_campaigns_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $campTable);
        $select = ['`id`', '`name`', '`public_name`', '`campaign_status`', '`campaign_category`'];
        $consentChecks = ["`campaign_category` = 'newsletter'"];
        foreach (['processing_purpose', 'consent_text'] as $optCol) {
            if (isset($cols[$optCol])) {
                $select[] = "`{$optCol}`";
                $consentChecks[] = "(`{$optCol}` IS NOT NULL AND TRIM(`{$optCol}`) != '')";
            }
        }
        $qCamp = SqlIdentifierValidator::quote($campTable);
        $whereCol = $campaignId > 0 ? '`id` = :val' : 'LOWER(`public_name`) = LOWER(:val)';
        $consentWhere = '(' . implode(' OR ', $consentChecks) . ')';
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $select)
            . " FROM {$qCamp} WHERE {$whereCol} AND `special_access` = 1 AND {$consentWhere} LIMIT 1"
        );
        $stmt->execute([':val' => $campaignId > 0 ? $campaignId : $publicName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function hasPriorValidSubscription(int $contactId, int $campaignId, int $excludeRecordId): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $tableName = $this->crmPrefix . 'mod_form_submissions_records';
        $nwlCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $statusCol = isset($nwlCols['submission_status']) ? 'submission_status' : 'newsletter_status';
        $typeFilter = isset($nwlCols['form_type']) ? " AND `form_type` = 'newsletter'" : '';
        $qNwl = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$qNwl}
             WHERE `contact_id` = :cnt
               AND `campaign_id` = :cmp
               AND `id` != :excl{$typeFilter}
               AND `special_access` = 1
               AND `{$statusCol}` IN ('subscribed', 'confirmed')
             LIMIT 1"
        );
        $stmt->execute([':cnt' => $contactId, ':cmp' => $campaignId, ':excl' => $excludeRecordId]);
        if ($stmt->fetchColumn() !== false) {
            return true;
        }

        $qPivot = SqlIdentifierValidator::quote($this->crmPrefix . 'rel_campaigns_contacts_records');
        $pStmt = $this->pdo->prepare(
            "SELECT 1 FROM {$qPivot} WHERE `campaign_id` = :cmp AND `contact_id` = :cnt LIMIT 1"
        );
        $pStmt->execute([':cmp' => $campaignId, ':cnt' => $contactId]);

        return $pStmt->fetchColumn() !== false;
    }

    public function insertCampaignContactMmLink(int $campaignId, int $contactId): void
    {
        if ($this->pdo === null || $campaignId <= 0 || $contactId <= 0) {
            return;
        }
        $qPivot = SqlIdentifierValidator::quote($this->crmPrefix . 'rel_campaigns_contacts_records');
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT OR IGNORE INTO {$qPivot} (`campaign_id`, `contact_id`) VALUES (:cmp, :cnt)"
            : "INSERT IGNORE INTO {$qPivot} (`campaign_id`, `contact_id`) VALUES (:cmp, :cnt)";
        $this->pdo->prepare($sql)->execute([':cmp' => $campaignId, ':cnt' => $contactId]);
    }

    public function deleteCampaignContactMmLink(int $campaignId, int $contactId): void
    {
        if ($this->pdo === null || $campaignId <= 0 || $contactId <= 0) {
            return;
        }
        $qPivot = SqlIdentifierValidator::quote($this->crmPrefix . 'rel_campaigns_contacts_records');
        $this->pdo->prepare(
            "DELETE FROM {$qPivot} WHERE `campaign_id` = :cmp AND `contact_id` = :cnt"
        )->execute([':cmp' => $campaignId, ':cnt' => $contactId]);
    }

    /** @param array<string, mixed> $columns */
    public function updateNewsletterColumns(int $recordId, array $columns): void
    {
        if ($this->pdo === null || $recordId <= 0 || $columns === []) {
            return;
        }
        $tableName = $this->crmPrefix . 'mod_form_submissions_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if (isset($columns['newsletter_status']) && isset($liveCols['submission_status'])) {
            $columns['submission_status'] = $columns['newsletter_status'];
            unset($columns['newsletter_status']);
        }
        $qNwl = SqlIdentifierValidator::quote($tableName);
        $sets = [];
        $params = [':id' => $recordId];
        foreach ($columns as $col => $val) {
            if ($liveCols !== [] && !isset($liveCols[$col])) {
                continue;
            }
            $sets[] = SqlIdentifierValidator::quote($col) . ' = :' . $col;
            $params[':' . $col] = $val;
        }
        if ($sets !== []) {
            $this->pdo->prepare("UPDATE {$qNwl} SET " . implode(', ', $sets) . ' WHERE `id` = :id')->execute($params);
        }
    }

    /**
     * @param array<string, mixed>  $schemaCols
     * @param array<string, mixed>  $existing
     * @param array<string, string> $payload
     */
    private function fillEmptyContactColumns(
        string $qContacts,
        array $schemaCols,
        int $contactId,
        array $existing,
        array $payload,
    ): void {
        assert($this->pdo !== null);
        $updates = [];
        $params = [':id' => $contactId];
        foreach (self::ALLOWED_CONTACT_FILL_COLUMNS as $col) {
            if (!isset($schemaCols[$col])) {
                continue;
            }
            if (trim((string) ($existing[$col] ?? '')) === '' && isset($payload[$col]) && $payload[$col] !== '') {
                $updates[] = SqlIdentifierValidator::quote($col) . ' = :' . $col;
                $params[':' . $col] = $payload[$col];
            }
        }
        $fn = trim(
            ((string) ($params[':first_name'] ?? $existing['first_name'] ?? ''))
            . ' '
            . ((string) ($params[':last_name'] ?? $existing['last_name'] ?? ''))
        );
        $hasEmptyFormattedName = isset($schemaCols['formatted_name'])
            && trim((string) ($existing['formatted_name'] ?? '')) === '';
        if ($hasEmptyFormattedName && $fn !== '') {
            $updates[] = '`formatted_name` = :fn';
            $params[':fn'] = $fn;
        }
        if ($updates !== []) {
            $this->pdo->prepare(
                "UPDATE {$qContacts} SET " . implode(', ', $updates) . ' WHERE `id` = :id'
            )->execute($params);
        }
    }

    /**
     * @param array<string, mixed>  $schemaCols
     * @param array<string, string> $payload
     * @param array<string, mixed>  $eventData
     */
    private function insertContactLead(
        string $qContacts,
        array $schemaCols,
        string $email,
        array $payload,
        array $eventData,
    ): int {
        assert($this->pdo !== null);
        $first = $payload['first_name'] ?? '';
        $last = $payload['last_name'] ?? '';
        $fn = trim($first . ' ' . $last);
        $lang = strtolower(trim((string) ($eventData['language_code'] ?? 'en')));
        $locale = preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/i', $lang) === 1 ? substr($lang, 0, 12) : 'en';
        $owner = max(1, (int) ($eventData['owner'] ?? 1));
        $creator = max(1, (int) ($eventData['created_by'] ?? $owner));

        $candidates = [
            'first_name'      => $first,
            'last_name'       => $last,
            'formatted_name'  => $fn !== '' ? $fn : null,
            'email'           => $email,
            'phone'           => $payload['phone'] ?? null,
            'secondary_phone' => $payload['secondary_phone'] ?? null,
            'c_o'             => $payload['c_o'] ?? null,
            'job_title'       => $payload['job_title'] ?? null,
            'address_city'    => $payload['address_city'] ?? null,
            'address_country' => $payload['address_country'] ?? null,
            'locale'          => $locale,
            'special_access'  => 1,
            'created_by'      => $creator,
            'owner'           => $owner,
        ];
        $cols = [];
        $params = [];
        foreach ($candidates as $col => $val) {
            if (isset($schemaCols[$col])) {
                $cols[] = $col;
                $params[':' . $col] = $val;
            }
        }
        $sql = "INSERT INTO {$qContacts} (`" . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')';
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
