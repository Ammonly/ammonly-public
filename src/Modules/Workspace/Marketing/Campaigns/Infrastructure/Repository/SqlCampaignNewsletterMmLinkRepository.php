<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Workspace\Marketing\Campaigns\Domain\Repository\CampaignNewsletterMmLinkRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see CampaignNewsletterMmLinkRepositoryInterface}.
 *
 * @package App\Modules\Workspace\Marketing\Campaigns\Infrastructure\Repository
 */
final readonly class SqlCampaignNewsletterMmLinkRepository implements CampaignNewsletterMmLinkRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function findCampaignById(string $campaignTable, int $campaignId): ?array
    {
        if ($campaignTable === '' || !SqlIdentifierValidator::isValid($campaignTable)) {
            return null;
        }
        $qTable = SqlIdentifierValidator::quote($campaignTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `campaign_category`, `campaign_status`, `public_name`, `name`, `special_access`
             FROM {$qTable}
             WHERE `id` = :id
             LIMIT 1"
        );
        $stmt->execute([':id' => $campaignId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findLatestNonErrorNewsletterStatus(
        string $newsletterTable,
        int $contactId,
        int $campaignId,
    ): string {
        $qNwl = SqlIdentifierValidator::quote($newsletterTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $newsletterTable);
        $statusCol = isset($cols['submission_status']) ? 'submission_status' : 'newsletter_status';
        $typeFilter = isset($cols['form_type']) ? " AND `form_type` = 'newsletter'" : '';
        $stmt = $this->pdo->prepare(
            "SELECT `{$statusCol}`
             FROM {$qNwl}
             WHERE `contact_id` = :cnt
               AND `campaign_id` = :cmp{$typeFilter}
               AND `special_access` = 1
               AND `{$statusCol}` != 'error'
             ORDER BY `occurred_at` DESC, `id` DESC
             LIMIT 1"
        );
        $stmt->execute([':cnt' => $contactId, ':cmp' => $campaignId]);

        return strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
    }

    /** {@inheritdoc} */
    public function findContactLocale(string $contactTable, int $contactId): string
    {
        if ($contactTable === '' || !SqlIdentifierValidator::isValid($contactTable)) {
            return 'en';
        }
        try {
            $qCnt = SqlIdentifierValidator::quote($contactTable);
            $stmt = $this->pdo->prepare("SELECT `locale` FROM {$qCnt} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $contactId]);
            $loc = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));

            return $loc !== '' ? substr($loc, 0, 12) : 'en';
        } catch (PDOException) {
            return 'en';
        }
    }

    /** {@inheritdoc} */
    public function insertConfirmedNewsletterEvent(string $newsletterTable, array $event): void
    {
        $qNwl = SqlIdentifierValidator::quote($newsletterTable);
        $nwlCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $newsletterTable);
        $statusCol = isset($nwlCols['submission_status']) ? 'submission_status' : 'newsletter_status';
        $hasFormCols = isset($nwlCols['form_key'], $nwlCols['form_type']);
        $formColsSql = $hasFormCols ? '`form_key`, `form_type`, ' : '';
        $formValsSql = $hasFormCols ? "'newsletter', 'newsletter', " : '';
        $hasIdentityCols = isset($nwlCols['email'], $nwlCols['first_name'], $nwlCols['last_name']);
        $identity = $hasIdentityCols
            ? $this->resolveSiblingContactIdentity($newsletterTable, (int) $event['contact_id'])
            : null;

        if ($hasIdentityCols) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$qNwl}
                 (`event_uuid`, {$formColsSql}`contact_id`, `campaign_id`, `campaign_public_name`,
                  `email`, `first_name`, `last_name`, `{$statusCol}`,
                  `requested_action`, `occurred_at`, `ip_address`, `source`, `language_code`,
                  `special_access`, `created_by`, `owner`)
                 VALUES
                 (:uuid, {$formValsSql}:cnt, :cmp, :pub, :email, :first_name, :last_name, 'confirmed',
                  'confirm', :occ, :ip, 'crm_manual', :lang, 1, :created_by, :owner)"
            );
            $stmt->execute([
                ':uuid'       => $event['event_uuid'],
                ':cnt'        => $event['contact_id'],
                ':cmp'        => $event['campaign_id'],
                ':pub'        => $event['campaign_public_name'],
                ':email'      => $identity['email'] ?? null,
                ':first_name' => $identity['first_name'] ?? '',
                ':last_name'  => $identity['last_name'] ?? null,
                ':occ'        => $event['occurred_at'],
                ':ip'         => $event['ip_address'],
                ':lang'       => $event['language_code'],
                ':created_by' => $event['actor_id'],
                ':owner'      => $event['actor_id'],
            ]);

            return;
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$qNwl}
             (`event_uuid`, {$formColsSql}`contact_id`, `campaign_id`, `campaign_public_name`, `{$statusCol}`,
              `requested_action`, `occurred_at`, `ip_address`, `source`, `language_code`,
              `special_access`, `created_by`, `owner`)
             VALUES
             (:uuid, {$formValsSql}:cnt, :cmp, :pub, 'confirmed',
              'confirm', :occ, :ip, 'crm_manual', :lang,
              1, :created_by, :owner)"
        );
        $stmt->execute([
            ':uuid'       => $event['event_uuid'],
            ':cnt'        => $event['contact_id'],
            ':cmp'        => $event['campaign_id'],
            ':pub'        => $event['campaign_public_name'],
            ':occ'        => $event['occurred_at'],
            ':ip'         => $event['ip_address'],
            ':lang'       => $event['language_code'],
            ':created_by' => $event['actor_id'],
            ':owner'      => $event['actor_id'],
        ]);
    }

    /** @return array{email: ?string, first_name: string, last_name: ?string}|null */
    private function resolveSiblingContactIdentity(string $newsletterTable, int $contactId): ?array
    {
        $contactsTable = '';
        foreach (['mod_form_submissions_records', 'mod_newsletter_records'] as $suffix) {
            if (str_ends_with($newsletterTable, $suffix)) {
                $contactsTable = substr($newsletterTable, 0, -strlen($suffix)) . 'mod_contacts_records';
                break;
            }
        }
        if ($contactId <= 0 || $contactsTable === '' || !SqlIdentifierValidator::isValid($contactsTable)) {
            return null;
        }
        $identity = null;
        try {
            $qCnt = SqlIdentifierValidator::quote($contactsTable);
            $stmt = $this->pdo->prepare(
                "SELECT `email`, `first_name`, `last_name` FROM {$qCnt} WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $last = substr(trim((string) ($row['last_name'] ?? '')), 0, 64);
                $identity = [
                    'email'      => $email !== '' ? $email : null,
                    'first_name' => substr(trim((string) ($row['first_name'] ?? '')), 0, 64),
                    'last_name'  => $last !== '' ? $last : null,
                ];
            }
        } catch (PDOException $e) {
            error_log('[SqlCampaignNewsletterMmLinkRepository] Contact identity lookup failed: ' . $e->getMessage());
        }

        return $identity;
    }
}
