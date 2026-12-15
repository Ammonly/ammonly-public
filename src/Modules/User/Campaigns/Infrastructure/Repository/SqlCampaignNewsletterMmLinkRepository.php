<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Campaigns\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\User\Campaigns\Domain\Repository\CampaignNewsletterMmLinkRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see CampaignNewsletterMmLinkRepositoryInterface}.
 *
 * @package App\Modules\User\Campaigns\Infrastructure\Repository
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
        $stmt = $this->pdo->prepare(
            "SELECT `newsletter_status`
             FROM {$qNwl}
             WHERE `contact_id` = :cnt
               AND `campaign_id` = :cmp
               AND `special_access` = 1
               AND `newsletter_status` != 'error'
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
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$qNwl}
             (`event_uuid`, `contact_id`, `campaign_id`, `campaign_public_name`, `newsletter_status`,
              `requested_action`, `occurred_at`, `ip_address`, `source`, `language_code`,
              `special_access`, `created_by`, `owner`)
             VALUES
             (:uuid, :cnt, :cmp, :pub, 'confirmed',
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
}
