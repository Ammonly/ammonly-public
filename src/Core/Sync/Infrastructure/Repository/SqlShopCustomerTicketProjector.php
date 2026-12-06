<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `CRM -> Shop` read-model projector synchronizing `c_mod_tickets_records` and public
 * `c_mod_comments_records` (`is_sync_enabled = 1`) into Tier 4 `s_mod_tickets_records`,
 * `s_mod_ticket_comments_records`, and linked `s_mod_returns_records` without N+1 queries.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopCustomerTicketProjector
{
    private SqlShopTicketCommentProjector $commentProjector;

    public function __construct(
        private SqlShopCustomerTicketSyncRepository $repo,
        ?SqlShopTicketCommentProjector $commentProjector = null
    ) {
        $this->commentProjector = $commentProjector ?? new SqlShopTicketCommentProjector($repo);
    }

    public function projectCrmTicketsAndCommentsToShop(int $limit = 100, ?int $singleCrmTicketId = null): int
    {
        if (!$this->repo->hasTicketSyncTables()) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmRows = $this->fetchCandidateCrmTickets($pool->crm(), $limit, $singleCrmTicketId);
        if ($crmRows === []) {
            return 0;
        }

        $crmTicketIds = array_column($crmRows, 'id');
        $crmCompanyIds = array_values(array_unique(array_filter(array_map(
            static fn(array $r): int => !empty($r['company_id']) ? (int) $r['company_id'] : 0,
            $crmRows
        ))));
        $requesterEmails = $this->preloadTicketRequesterEmails($pool->crm(), $crmTicketIds);
        $compMap = $this->preloadShopCompaniesByCrmId($pool->shop(), $crmCompanyIds);
        $userMap = $this->preloadShopCustomersByEmail($pool->shop(), array_values(array_unique($requesterEmails)));
        $existingShopByCrmId = $this->preloadExistingShopTickets($pool->shop(), $crmTicketIds);

        $synced = 0;
        $shopTicketIdsByCrmId = [];
        foreach ($crmRows as $cRow) {
            $crmId = (int) $cRow['id'];
            $shopId = $this->projectSingleTicketRow(
                $pool->shop(),
                $cRow,
                $existingShopByCrmId[$crmId] ?? null,
                $compMap,
                $userMap,
                $requesterEmails[$crmId] ?? ''
            );
            $returnSynced = $this->syncLinkedShopReturnStatus(
                $pool->shop(),
                $crmId,
                (string) ($cRow['ticket_status'] ?? '')
            );
            if ($shopId !== null && $shopId > 0) {
                $shopTicketIdsByCrmId[$crmId] = $shopId;
                $synced++;
            } elseif ($returnSynced) {
                $synced++;
            }
        }
        if ($shopTicketIdsByCrmId !== []) {
            $synced += $this->commentProjector->projectPublicCommentsBatch(
                $pool->crm(),
                $pool->shop(),
                $shopTicketIdsByCrmId
            );
        }

        return $synced;
    }

    /** @return list<array<string, mixed>> */
    private function fetchCandidateCrmTickets(PDO $crmPdo, int $limit, ?int $singleId): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('tickets'));
        $select = '`id`, `ticket_no`, `subject`, `description`, `ticket_type`, `ticket_status`, `priority`, '
            . '`category`, `channel`, `company_id`, `sla_status`, `first_response_due`, `resolution_due`, '
            . '`resolved_at`, `resolution_code`, `resolution_comment`, `special_access`'
            . (isset($cols['is_shared']) ? ', `is_shared`' : ', 0 AS `is_shared`')
            . (isset($cols['is_sync_enabled']) ? ', `is_sync_enabled`' : ', 0 AS `is_sync_enabled`');
        if ($singleId !== null && $singleId > 0) {
            $stmt = $crmPdo->prepare("SELECT {$select} FROM `{$crmPrefix}mod_tickets_records` WHERE `id` = :id "
                . "LIMIT 1");
            $stmt->execute([':id' => $singleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? [$row] : [];
        }
        $orderCol = isset($cols['updated_at']) ? '`updated_at` DESC, `id` DESC' : '`id` DESC';
        $stmt = $crmPdo->prepare("SELECT {$select} FROM `{$crmPrefix}mod_tickets_records` ORDER BY {$orderCol} "
            . "LIMIT :lim");
        $stmt->bindValue(':lim', max(1, min(300, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>                                       $cRow
     * @param array<string, mixed>|null                                  $existing
     * @param array<int, int>                                            $compMap
     * @param array<string, array{id: int, name: string, phone: ?string}> $userMap
     */
    private function projectSingleTicketRow(
        PDO $shopPdo, array $cRow, ?array $existing, array $compMap, array $userMap, string $reqEmail
    ): ?int {
        $crmId = (int) $cRow['id'];
        $crmCompId = !empty($cRow['company_id']) ? (int) $cRow['company_id'] : null;
        $shopCompId = $crmCompId !== null ? ($compMap[$crmCompId] ?? null) : null;
        $matchedUser = $reqEmail !== '' ? ($userMap[strtolower($reqEmail)] ?? null) : null;
        $isShared = (int) ($cRow['is_shared'] ?? 0) === 1 || (int) ($cRow['is_sync_enabled'] ?? 0) === 1;
        $crmAccess = (int) ($cRow['special_access'] ?? 1);
        if ($existing === null && (!$isShared || $crmAccess !== 1 || ($shopCompId === null && $matchedUser === null))) {
            return null;
        }
        $targetAccess = ($crmAccess === 1 && $isShared) ? 1 : 3;
        $category = $this->normalizeShopCategory((string) ($cRow['category'] ?? 'other'));
        $common = [
            ':tno' => (string) $cRow['ticket_no'], ':sbj' => (string) $cRow['subject'],
            ':dsc' => $cRow['description'] ?? null, ':ttp' => (string) ($cRow['ticket_type'] ?? 'service_request'),
            ':tst' => (string) ($cRow['ticket_status'] ?? 'verification'),
            ':pri' => (string) ($cRow['priority'] ?? 'p3_medium'),
            ':sla' => (string) ($cRow['sla_status'] ?? 'within_sla'),
            ':frd' => $cRow['first_response_due'] ?? null, ':rsd' => $cRow['resolution_due'] ?? null,
            ':rsa' => $cRow['resolved_at'] ?? null, ':rsc' => $cRow['resolution_code'] ?? null,
            ':rsm' => $cRow['resolution_comment'] ?? null, ':scmp' => $shopCompId, ':ccmp' => $crmCompId,
            ':shr' => $isShared ? 1 : 0, ':sa' => $targetAccess,
        ];
        $insertParams = [
            ':cid' => $crmId, ':uid' => $matchedUser['id'] ?? null,
            ':rnm' => $matchedUser['name'] ?? 'Customer', ':rem' => $reqEmail,
            ':rph' => $matchedUser['phone'] ?? null, ':cat' => $category,
            ':chn' => (string) ($cRow['channel'] ?? 'portal'),
        ];
        $syncId = $existing !== null ? (int) $existing['id'] : $crmId;
        SyncExecutionContext::enter('shop_tickets', $syncId);
        try {
            return $this->persistProjectedShopTicket($shopPdo, $existing, $common, $insertParams, $category);
        } finally {
            SyncExecutionContext::leave('shop_tickets', $syncId);
        }
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param array<string, mixed>      $common
     * @param array<string, mixed>      $insertParams
     */
    private function persistProjectedShopTicket(
        PDO $shopPdo,
        ?array $existing,
        array $common,
        array $insertParams,
        string $category,
    ): int {
        $shopPrefix = AppTier::shop()->prefix();
        if ($existing !== null) {
            $sid = (int) $existing['id'];
            $catVal = !empty($existing['category']) ? (string) $existing['category'] : $category;
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_tickets_records` SET `ticket_no` = :tno, `subject` = :sbj, "
                . '`description` = COALESCE(:dsc, `description`), `ticket_type` = :ttp, `ticket_status` = :tst, '
                . '`priority` = :pri, `category` = :cat, `sla_status` = :sla, `first_response_due` = :frd, '
                . '`resolution_due` = :rsd, `resolved_at` = :rsa, `resolution_code` = :rsc, '
                . '`resolution_comment` = :rsm, `company_id` = COALESCE(:scmp, `company_id`), '
                . '`crm_company_id` = COALESCE(:ccmp, `crm_company_id`), `is_shared` = :shr, `is_synced` = 1, '
                . '`special_access` = :sa WHERE `id` = :id'
            )->execute($common + [':cat' => $catVal, ':id' => $sid]);
            return $sid;
        }
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_tickets_records` (`ticket_no`, `crm_ticket_id`, `customer_id`, "
                . "`company_id`, "
            . '`crm_company_id`, `requester_name`, `requester_email`, `requester_phone`, `subject`, '
            . '`description`, `category`, `ticket_type`, `ticket_status`, `priority`, `channel`, `sla_status`, '
            . '`first_response_due`, `resolution_due`, `resolved_at`, `resolution_code`, `resolution_comment`, '
            . '`is_shared`, `is_synced`, `special_access`) VALUES ('
            . ':tno, :cid, :uid, :scmp, :ccmp, :rnm, :rem, :rph, :sbj, :dsc, :cat, :ttp, :tst, :pri, :chn, '
            . ':sla, :frd, :rsd, :rsa, :rsc, :rsm, :shr, 1, :sa)'
        )->execute($common + $insertParams);

        return (int) $shopPdo->lastInsertId();
    }

    private function syncLinkedShopReturnStatus(PDO $shopPdo, int $crmTicketId, string $crmStatus): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        $rCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('returns'));
        $mapped = isset($rCols['crm_ticket_id']) ? match (strtolower(trim($crmStatus))) {
            'closed'   => 'refunded',
            'rejected' => 'rejected',
            'in_progress', 'awaiting_acceptance' => 'received',
            default    => null,
        } : null;
        if ($mapped === null) {
            return false;
        }
        $stmt = $shopPdo->prepare(
            "UPDATE `{$shopPrefix}mod_returns_records` SET `status` = :st WHERE `crm_ticket_id` = :cid "
                . "AND `status` != 'refunded'"
        );
        $stmt->execute([':st' => $mapped, ':cid' => $crmTicketId]);

        return $stmt->rowCount() > 0;
    }

    private function normalizeShopCategory(string $crmCategory): string
    {
        $clean = strtolower(trim($crmCategory));

        return match ($clean) {
            'return', 'complaint', 'order_support', 'billing' => $clean,
            'hardware', 'software', 'digital', 'license' => 'technical',
            default => 'other',
        };
    }

    /**
     * @param list<int> $crmCompanyIds
     * @return array<int, int>
     */
    private function preloadShopCompaniesByCrmId(PDO $shopPdo, array $crmCompanyIds): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($crmCompanyIds === [] || !$this->repo->hasTable(AppTier::shop()->moduleTable('companies'))) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($crmCompanyIds), '?'));
        $stmt = $shopPdo->prepare(
            "SELECT `id`, `crm_company_id` FROM `{$shopPrefix}mod_companies_records` WHERE `crm_company_id` IN ({$ph})"
        );
        $stmt->execute($crmCompanyIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int) $r['crm_company_id']] = (int) $r['id'];
        }

        return $map;
    }

    /**
     * @param list<string> $emails
     * @return array<string, array{id: int, name: string, phone: ?string}>
     */
    private function preloadShopCustomersByEmail(PDO $shopPdo, array $emails): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cleanEmails = array_values(array_unique(array_filter(array_map(
            static fn(string $e): string => strtolower(trim($e)),
            $emails
        ))));
        if ($cleanEmails === [] || !$this->repo->hasTable(AppTier::shop()->moduleTable('users'))) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($cleanEmails), '?'));
        $stmt = $shopPdo->prepare(
            'SELECT `id`, `email`, `first_name`, `last_name`, `username`, `phone` '
            . "FROM `{$shopPrefix}mod_users_records` WHERE COALESCE(`special_access`, 1) = 1 "
            . "AND LOWER(`email`) IN ({$ph})"
        );
        $stmt->execute($cleanEmails);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $em = strtolower(trim((string) ($r['email'] ?? '')));
            if ($em !== '') {
                $full = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
                $map[$em] = [
                    'id'    => (int) $r['id'],
                    'name'  => $full !== '' ? $full : ((string) ($r['username'] ?? $em)),
                    'phone' => !empty($r['phone']) ? (string) $r['phone'] : null,
                ];
            }
        }

        return $map;
    }

    /**
     * @param list<int|string> $crmTicketIds
     * @return array<int, string>
     */
    private function preloadTicketRequesterEmails(PDO $crmPdo, array $crmTicketIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        if (
            $crmTicketIds === []
            || !$this->repo->hasTable(AppTier::crm()->relationTable('tickets_contacts_records'))
            || !$this->repo->hasTable(AppTier::crm()->moduleTable('contacts'))
        ) {
            return [];
        }
        $ids = array_values(array_map('intval', $crmTicketIds));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $crmPdo->prepare(
            "SELECT rel.`ticket_id`, cnt.`email` FROM `{$crmPrefix}rel_tickets_contacts_records` rel "
            . "INNER JOIN `{$crmPrefix}mod_contacts_records` cnt ON cnt.`id` = rel.`contact_id` "
            . "WHERE rel.`ticket_id` IN ({$ph}) AND cnt.`email` IS NOT NULL AND cnt.`email` != ''"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int) $r['ticket_id']] ??= strtolower(trim((string) $r['email']));
        }

        return $map;
    }

    /**
     * @param list<int|string> $crmTicketIds
     * @return array<int, array<string, mixed>>
     */
    private function preloadExistingShopTickets(PDO $shopPdo, array $crmTicketIds): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($crmTicketIds === []) {
            return [];
        }
        $ids = array_values(array_map('intval', $crmTicketIds));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $shopPdo->prepare(
            "SELECT `id`, `crm_ticket_id`, `category` FROM `{$shopPrefix}mod_tickets_records` "
                . "WHERE `crm_ticket_id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int) $r['crm_ticket_id']] = $r;
        }

        return $map;
    }
}
