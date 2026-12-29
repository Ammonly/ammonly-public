<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * CRM SQL Repository persisting Partner leads (`partners`), Campaign M:M links (`campaigns_contacts`),
 * Partner M:M links (`partners_contacts`), and Inquiries (`inquiries` + `inquiry_messages`) for
 * synchronized Storefront B2B Lead submissions (`cms_leads`).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlWorkspaceLeadSyncTargetRepository
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private PDO $crmPdo,
    ) {
    }

    public function resolveOrCreatePartnerLead(
        string $companyName,
        string $email,
        string $phone,
        string $locale,
        int $ownerId,
    ): ?int {
        $partnersTable = AppTier::workspace()->moduleTable('partners');
        if (SqlTableSchemaHelper::getTableColumns($this->crmPdo, $partnersTable) === []) {
            return null;
        }

        $quoted = SqlIdentifierValidator::quote($partnersTable);
        $findStmt = $this->crmPdo->prepare(
            "SELECT `id` FROM {$quoted} "
            . 'WHERE LOWER(TRIM(`name`)) = :name AND `special_access` = 1 ORDER BY `id` ASC LIMIT 1'
        );
        $findStmt->execute([':name' => WorkspaceIdentityResolverService::normalizeCompanyName($companyName)]);
        $existing = $findStmt->fetchColumn();
        if ($existing !== false && (int) $existing > 0) {
            return (int) $existing;
        }

        $now = gmdate(self::DATETIME_FORMAT);
        $this->crmPdo->prepare(
            "INSERT INTO {$quoted} "
            . '(`name`, `status`, `email`, `phone`, `locale`, `special_access`, `created_at`, `updated_at`, '
            . '`created_by`, `owner`) '
            . "VALUES (:name, 'lead', :email, :phone, :locale, 1, :created, :updated, :actor, :owner)"
        )->execute([
            ':name'    => mb_substr($companyName, 0, 255),
            ':email'   => $email !== '' ? mb_substr($email, 0, 128) : null,
            ':phone'   => $phone !== '' ? mb_substr($phone, 0, 64) : null,
            ':locale'  => in_array($locale, ['pl', 'en', 'de'], true) ? $locale : 'en',
            ':created' => $now,
            ':updated' => $now,
            ':actor'   => $ownerId,
            ':owner'   => $ownerId,
        ]);

        return (int) $this->crmPdo->lastInsertId();
    }

    public function linkPartnerContact(int $partnerId, int $contactId): void
    {
        $this->linkManyToManyIfMissing(
            AppTier::workspace()->relationTable('partners_contacts_records'),
            'partner_id',
            $partnerId,
            'contact_id',
            $contactId
        );
    }

    public function resolveAndLinkCampaign(string $campaignPublicName, ?int $contactId): ?int
    {
        $campaignsTable = AppTier::workspace()->moduleTable('campaigns');
        if (
            $campaignPublicName === ''
            || SqlTableSchemaHelper::getTableColumns($this->crmPdo, $campaignsTable) === []
        ) {
            return null;
        }

        $quotedCmpg = SqlIdentifierValidator::quote($campaignsTable);
        $stmt = $this->crmPdo->prepare(
            "SELECT `id` FROM {$quotedCmpg} WHERE LOWER(TRIM(`public_name`)) = :pub AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':pub' => mb_strtolower($campaignPublicName)]);
        $found = $stmt->fetchColumn();
        $campaignId = ($found !== false && (int) $found > 0) ? (int) $found : null;
        if ($campaignId !== null && $contactId !== null && $contactId > 0) {
            $this->linkManyToManyIfMissing(
                AppTier::workspace()->relationTable('campaigns_contacts_records'),
                'campaign_id',
                $campaignId,
                'contact_id',
                $contactId
            );
        }

        return $campaignId;
    }

    /** @param array<string, mixed> $ctx */
    public function upsertInquiryAndInitialMessage(array $ctx): int
    {
        $inquiriesTable = AppTier::workspace()->moduleTable('inquiries');
        $availableCols = SqlTableSchemaHelper::getTableColumns($this->crmPdo, $inquiriesTable);
        $quotedInq = SqlIdentifierValidator::quote($inquiriesTable);
        $subjectPrefix = $ctx['lead_type'] === 'company' ? '[B2B Lead]' : '[Partner Lead]';
        $subject = mb_substr(trim($subjectPrefix . ' ' . (string) $ctx['company_name']), 0, 255);
        $questionBody = self::composeQuestionBody($ctx);
        $existingId = isset($ctx['existing_id']) && (int) $ctx['existing_id'] > 0
            ? (int) $ctx['existing_id']
            : null;

        if ($existingId !== null) {
            $chk = $this->crmPdo->prepare("SELECT `id` FROM {$quotedInq} WHERE `id` = :id LIMIT 1");
            $chk->execute([':id' => $existingId]);
            $existingId = $chk->fetchColumn() !== false ? $existingId : null;
        }

        $inquiryId = $existingId !== null
            ? $this->updateExistingInquiry($quotedInq, $availableCols, $existingId, $subject, $questionBody, $ctx)
            : $this->insertNewInquiry($quotedInq, $availableCols, $subject, $questionBody, $ctx);

        $this->ensureInitialInquiryMessage(
            $inquiryId,
            (string) ($ctx['full_name'] ?: $ctx['company_name']),
            $questionBody,
            (string) $ctx['event_uuid']
        );

        return $inquiryId;
    }

    private function linkManyToManyIfMissing(
        string $relationTable,
        string $leftCol,
        int $leftId,
        string $rightCol,
        int $rightId,
    ): void {
        if (SqlTableSchemaHelper::getTableColumns($this->crmPdo, $relationTable) === []) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($relationTable);
        $qLeft = SqlIdentifierValidator::quote($leftCol);
        $qRight = SqlIdentifierValidator::quote($rightCol);
        $chk = $this->crmPdo->prepare(
            "SELECT 1 FROM {$quotedTable} WHERE {$qLeft} = :lid AND {$qRight} = :rid LIMIT 1"
        );
        $chk->execute([':lid' => $leftId, ':rid' => $rightId]);
        if ($chk->fetchColumn() === false) {
            $this->crmPdo->prepare("INSERT INTO {$quotedTable} ({$qLeft}, {$qRight}) VALUES (:lid, :rid)")
                ->execute([':lid' => $leftId, ':rid' => $rightId]);
        }
    }

    /**
     * @param array<string, mixed> $availableCols
     * @param array<string, mixed> $ctx
     */
    private function insertNewInquiry(
        string $quotedInq,
        array $availableCols,
        string $subject,
        string $questionBody,
        array $ctx,
    ): int {
        $now = gmdate(self::DATETIME_FORMAT);
        $randSuffix = strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
        $values = [
            'inquiry_number'       => 'INQ/' . gmdate('Y') . '/LEAD-' . $randSuffix,
            'subject'              => $subject,
            'inquiry_status'       => 'new',
            'inquiry_source'       => 'shop_b2b_lead',
            'inquiry_priority'     => 'medium',
            'contact_id'           => $ctx['contact_id'],
            'company_id'           => $ctx['company_id'],
            'partner_id'           => $ctx['partner_id'],
            'campaign_id'          => $ctx['campaign_id'],
            'requester_first_name' => $ctx['first_name'] !== '' ? $ctx['first_name'] : null,
            'requester_last_name'  => $ctx['last_name'] !== '' ? $ctx['last_name'] : null,
            'requester_email'      => $ctx['email'] !== '' ? $ctx['email'] : null,
            'requester_phone'      => $ctx['phone'] !== '' ? $ctx['phone'] : null,
            'question_body'        => $questionBody,
            'special_access'       => 1,
            'status'               => 'active',
            'owner'                => $ctx['owner_id'],
            'created_by'           => $ctx['owner_id'],
            'created_at'           => $now,
            'updated_at'           => $now,
        ];

        [$cols, $placeholders, $params] = [[], [], []];
        foreach ($values as $col => $val) {
            if (isset($availableCols[$col])) {
                $cols[] = SqlIdentifierValidator::quote($col);
                $placeholders[] = ':' . $col;
                $params[':' . $col] = $val;
            }
        }
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $quotedInq,
            implode(', ', $cols),
            implode(', ', $placeholders)
        );
        $this->crmPdo->prepare($sql)->execute($params);

        return (int) $this->crmPdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $availableCols
     * @param array<string, mixed> $ctx
     */
    private function updateExistingInquiry(
        string $quotedInq,
        array $availableCols,
        int $inquiryId,
        string $subject,
        string $questionBody,
        array $ctx,
    ): int {
        $updates = [
            'subject'       => $subject,
            'contact_id'    => $ctx['contact_id'],
            'company_id'    => $ctx['company_id'],
            'partner_id'    => $ctx['partner_id'],
            'campaign_id'   => $ctx['campaign_id'],
            'question_body' => $questionBody,
            'updated_at'    => gmdate(self::DATETIME_FORMAT),
        ];
        [$sets, $params] = [[], [':id' => $inquiryId]];
        foreach ($updates as $col => $val) {
            if (isset($availableCols[$col])) {
                $sets[] = SqlIdentifierValidator::quote($col) . ' = :' . $col;
                $params[':' . $col] = $val;
            }
        }
        $setClause = implode(', ', $sets);
        $this->crmPdo->prepare("UPDATE {$quotedInq} SET {$setClause} WHERE `id` = :id")->execute($params);

        return $inquiryId;
    }

    private function ensureInitialInquiryMessage(
        int $inquiryId,
        string $senderName,
        string $messageBody,
        string $eventUuid,
    ): void {
        $msgTable = AppTier::workspace()->moduleTable('inquiry_messages');
        if ($inquiryId <= 0 || SqlTableSchemaHelper::getTableColumns($this->crmPdo, $msgTable) === []) {
            return;
        }
        $quotedMsg = SqlIdentifierValidator::quote($msgTable);
        $syncUuid = $eventUuid !== '' ? substr($eventUuid, 0, 36) : null;
        if ($syncUuid !== null) {
            $chk = $this->crmPdo->prepare("SELECT 1 FROM {$quotedMsg} WHERE `sync_uuid` = :uuid LIMIT 1");
            $chk->execute([':uuid' => $syncUuid]);
            if ($chk->fetchColumn() !== false) {
                return;
            }
        }
        $this->crmPdo->prepare(
            "INSERT INTO {$quotedMsg} "
            . '(`inquiry_id`, `sender_type`, `sender_name`, `message`, `is_internal`, `sync_uuid`, `created_at`) '
            . "VALUES (:iid, 'customer', :sname, :msg, 0, :uuid, :created)"
        )->execute([
            ':iid'     => $inquiryId,
            ':sname'   => mb_substr($senderName, 0, 150),
            ':msg'     => $messageBody,
            ':uuid'    => $syncUuid,
            ':created' => gmdate(self::DATETIME_FORMAT),
        ]);
    }

    /** @param array<string, mixed> $ctx */
    private static function composeQuestionBody(array $ctx): string
    {
        $lines = [
            'Company: ' . (string) $ctx['company_name'],
            'Contact: ' . (string) $ctx['full_name'],
            'Email: ' . (string) $ctx['email'],
            'Phone: ' . (string) $ctx['phone'],
            'Form: ' . (string) $ctx['form_key'] . ' (' . (string) $ctx['lead_type'] . ')',
        ];
        if ($ctx['campaign_name'] !== '') {
            $lines[] = 'Campaign: ' . (string) $ctx['campaign_name'];
        }
        if ($ctx['source_url'] !== '') {
            $lines[] = 'Source URL: ' . (string) $ctx['source_url'];
        }
        if ($ctx['message'] !== '') {
            $lines[] = '';
            $lines[] = (string) $ctx['message'];
        }

        return implode("\n", $lines);
    }
}
