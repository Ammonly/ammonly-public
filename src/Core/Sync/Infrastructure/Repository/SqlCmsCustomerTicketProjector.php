<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `Workspace -> CMS` read-model projector synchronizing `mod_tickets_records` and public
 * `mod_comments_records` (`is_sync_enabled = 1`) into CMS `mod_tickets_records`,
 * `mod_ticket_comments_records`, and linked `mod_returns_records` without N+1 queries.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsCustomerTicketProjector
{
    private const int CMS_SYNC_PROFILE_ID = 2;

    private SqlCmsTicketCommentProjector $commentProjector;

    public function __construct(
        private SqlCmsCustomerTicketSyncRepository $repo,
        ?SqlCmsTicketCommentProjector $commentProjector = null
    ) {
        $this->commentProjector = $commentProjector ?? new SqlCmsTicketCommentProjector($repo);
    }

    public function projectWorkspaceTicketsAndCommentsToCms(int $limit = 100, ?int $singleWsTicketId = null): int
    {
        if (!$this->repo->hasTicketSyncTables()) {
            return 0;
        }
        $pdo = $this->repo->getPdo();
        $wsRows = $this->fetchCandidateWorkspaceTickets($pdo, $limit, $singleWsTicketId);
        if ($wsRows === []) {
            return 0;
        }

        $wsTicketIds = array_column($wsRows, 'id');
        $ticketNos = array_values(array_unique(array_filter(array_map(
            static fn(array $r): string => trim((string) ($r['ticket_no'] ?? '')),
            $wsRows
        ))));
        $requesterEmails = $this->preloadTicketRequesterEmails($pdo, $wsTicketIds);
        $compMap = (new SqlCmsErpMirrorSyncRepository($pdo))->preloadCompanyIdMap();
        $userMap = $this->preloadCmsCustomersByEmail($pdo, array_values(array_unique($requesterEmails)));
        [$existingByWsId, $existingByNo] = $this->preloadExistingCmsTickets($pdo, $wsTicketIds, $ticketNos);

        $synced = 0;
        $cmsTicketIdsByWsId = [];
        foreach ($wsRows as $wRow) {
            $wsId = (int) $wRow['id'];
            $tno = trim((string) ($wRow['ticket_no'] ?? ''));
            $existing = $existingByWsId[$wsId] ?? ($tno !== '' ? ($existingByNo[$tno] ?? null) : null);
            $cmsId = $this->projectSingleTicketRow(
                $pdo, $wRow, $existing, $compMap, $userMap, $requesterEmails[$wsId] ?? ''
            );
            $returnSynced = $this->syncLinkedCmsReturnStatus(
                $pdo, $wsId, $tno, (string) ($wRow['ticket_status'] ?? '')
            );
            if ($cmsId !== null && $cmsId > 0) {
                $this->repo->identityMap()->recordMapping(new SyncIdentityMapPayloadDto(
                    self::CMS_SYNC_PROFILE_ID, 'workspace', 'tickets', $wsId, 'cms', 'cms_tickets', $cmsId
                ));
                $cmsTicketIdsByWsId[$wsId] = $cmsId;
                $synced++;
            } elseif ($returnSynced) {
                $synced++;
            }
        }
        if ($cmsTicketIdsByWsId !== []) {
            $synced += $this->commentProjector->projectPublicCommentsBatch($pdo, $pdo, $cmsTicketIdsByWsId);
        }

        return $synced;
    }

    /** @return list<array<string, mixed>> */
    private function fetchCandidateWorkspaceTickets(PDO $wsPdo, int $limit, ?int $singleId): array
    {
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        $cols = SqlTableSchemaHelper::getTableColumns($wsPdo, $wsTicketsTbl);
        $select = '`id`, `ticket_no`, `subject`, `description`, `ticket_type`, `ticket_status`, `priority`, '
            . '`category`, `channel`, `company_id`, `sla_status`, `first_response_due`, `resolution_due`, '
            . '`resolved_at`, `resolution_code`, `resolution_comment`, `special_access`'
            . (isset($cols['is_shared']) ? ', `is_shared`' : ', 0 AS `is_shared`')
            . (isset($cols['is_sync_enabled']) ? ', `is_sync_enabled`' : ', 0 AS `is_sync_enabled`');
        if ($singleId !== null && $singleId > 0) {
            $stmt = $wsPdo->prepare("SELECT {$select} FROM `{$wsTicketsTbl}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $singleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? [$row] : [];
        }
        $orderCol = isset($cols['updated_at']) ? '`updated_at` DESC, `id` DESC' : '`id` DESC';
        $stmt = $wsPdo->prepare("SELECT {$select} FROM `{$wsTicketsTbl}` ORDER BY {$orderCol} LIMIT :lim");
        $stmt->bindValue(':lim', max(1, min(300, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>                                        $wRow
     * @param array<string, mixed>|null                                   $existing
     * @param array<int, int>                                             $compMap
     * @param array<string, array{id: int, name: string, phone: ?string}> $userMap
     */
    private function projectSingleTicketRow(
        PDO $cmsPdo, array $wRow, ?array $existing, array $compMap, array $userMap, string $reqEmail
    ): ?int {
        $wsId = (int) $wRow['id'];
        $wsCompId = !empty($wRow['company_id']) ? (int) $wRow['company_id'] : null;
        $cmsCompId = $wsCompId !== null ? ($compMap[$wsCompId] ?? null) : null;
        $matchedUser = $reqEmail !== '' ? ($userMap[strtolower($reqEmail)] ?? null) : null;
        $isShared = (int) ($wRow['is_shared'] ?? 0) === 1 || (int) ($wRow['is_sync_enabled'] ?? 0) === 1;
        $wsAccess = (int) ($wRow['special_access'] ?? 1);
        if ($existing === null && (!$isShared || $wsAccess !== 1 || ($cmsCompId === null && $matchedUser === null))) {
            return null;
        }
        $targetAccess = ($wsAccess === 1 && $isShared) ? 1 : 3;
        $category = $this->normalizeCmsCategory((string) ($wRow['category'] ?? 'other'));
        $common = [
            ':tno' => (string) $wRow['ticket_no'], ':sbj' => (string) $wRow['subject'],
            ':dsc' => $wRow['description'] ?? null, ':ttp' => (string) ($wRow['ticket_type'] ?? 'service_request'),
            ':tst' => (string) ($wRow['ticket_status'] ?? 'verification'),
            ':pri' => (string) ($wRow['priority'] ?? 'p3_medium'),
            ':sla' => (string) ($wRow['sla_status'] ?? 'within_sla'),
            ':frd' => $wRow['first_response_due'] ?? null, ':rsd' => $wRow['resolution_due'] ?? null,
            ':rsa' => $wRow['resolved_at'] ?? null, ':rsc' => $wRow['resolution_code'] ?? null,
            ':rsm' => $wRow['resolution_comment'] ?? null, ':scmp' => $cmsCompId,
            ':shr' => $isShared ? 1 : 0, ':sa' => $targetAccess,
        ];
        $insertParams = [
            ':uid' => $matchedUser['id'] ?? null,
            ':rnm' => $matchedUser['name'] ?? 'Customer', ':rem' => $reqEmail,
            ':rph' => $matchedUser['phone'] ?? null, ':cat' => $category,
            ':chn' => (string) ($wRow['channel'] ?? 'portal'),
        ];
        $syncId = $existing !== null ? (int) $existing['id'] : $wsId;
        SyncExecutionContext::enter('cms_tickets', $syncId);
        try {
            return $this->persistProjectedCmsTicket($cmsPdo, $existing, $common, $insertParams, $category);
        } finally {
            SyncExecutionContext::leave('cms_tickets', $syncId);
        }
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param array<string, mixed>      $common
     * @param array<string, mixed>      $insertParams
     */
    private function persistProjectedCmsTicket(
        PDO $cmsPdo, ?array $existing, array $common, array $insertParams, string $category
    ): int {
        $ticketsTbl = AppTier::cms()->moduleTable('tickets');
        if ($existing !== null) {
            $sid = (int) $existing['id'];
            $catVal = !empty($existing['category']) ? (string) $existing['category'] : $category;
            $cmsPdo->prepare(
                "UPDATE `{$ticketsTbl}` SET `ticket_no` = :tno, `subject` = :sbj, "
                . '`description` = COALESCE(:dsc, `description`), `ticket_type` = :ttp, `ticket_status` = :tst, '
                . '`priority` = :pri, `category` = :cat, `sla_status` = :sla, `first_response_due` = :frd, '
                . '`resolution_due` = :rsd, `resolved_at` = :rsa, `resolution_code` = :rsc, '
                . '`resolution_comment` = :rsm, `company_id` = COALESCE(:scmp, `company_id`), '
                . '`is_shared` = :shr, `is_synced` = 1, `special_access` = :sa WHERE `id` = :id'
            )->execute($common + [':cat' => $catVal, ':id' => $sid]);

            return $sid;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$ticketsTbl}` (`ticket_no`, `customer_id`, `company_id`, "
            . '`requester_name`, `requester_email`, `requester_phone`, `subject`, '
            . '`description`, `category`, `ticket_type`, `ticket_status`, `priority`, `channel`, `sla_status`, '
            . '`first_response_due`, `resolution_due`, `resolved_at`, `resolution_code`, `resolution_comment`, '
            . '`is_shared`, `is_synced`, `special_access`) VALUES ('
            . ':tno, :uid, :scmp, :rnm, :rem, :rph, :sbj, :dsc, :cat, :ttp, :tst, :pri, :chn, '
            . ':sla, :frd, :rsd, :rsa, :rsc, :rsm, :shr, 1, :sa)'
        )->execute($common + $insertParams);

        return (int) $cmsPdo->lastInsertId();
    }

    private function syncLinkedCmsReturnStatus(PDO $cmsPdo, int $wsTicketId, string $ticketNo, string $wsStatus): bool
    {
        $returnsTbl = AppTier::cms()->moduleTable('returns');
        $mapped = $this->repo->hasTable($returnsTbl)
            ? match (strtolower(trim($wsStatus))) {
                'closed'   => 'refunded',
                'rejected' => 'rejected',
                'in_progress', 'awaiting_acceptance' => 'received',
                default    => null,
            }
            : null;
        if ($mapped === null) {
            return false;
        }
        $mappedReturnId = $this->repo->identityMap()->resolveTargetId(
            'workspace', 'tickets', $wsTicketId, 'cms', 'cms_returns'
        );
        if ($mappedReturnId !== null && $mappedReturnId > 0) {
            $stmt = $cmsPdo->prepare(
                "UPDATE `{$returnsTbl}` SET `status` = :st WHERE `id` = :rid AND `status` != 'refunded'"
            );
            $stmt->execute([':st' => $mapped, ':rid' => $mappedReturnId]);

            return $stmt->rowCount() > 0;
        }
        $updated = false;
        if ($ticketNo !== '') {
            $hasTicketNo = SqlTableSchemaHelper::hasColumn($cmsPdo, $returnsTbl, 'ticket_no');
            $matchSql = $hasTicketNo ? '(`ticket_no` = :no1 OR `return_number` = :no2)' : '`return_number` = :no1';
            $params = $hasTicketNo
                ? [':st' => $mapped, ':no1' => $ticketNo, ':no2' => $ticketNo]
                : [':st' => $mapped, ':no1' => $ticketNo];
            $stmt = $cmsPdo->prepare(
                "UPDATE `{$returnsTbl}` SET `status` = :st WHERE {$matchSql} AND `status` != 'refunded'"
            );
            $stmt->execute($params);
            $updated = $stmt->rowCount() > 0;
        }

        return $updated;
    }

    private function normalizeCmsCategory(string $wsCategory): string
    {
        $clean = strtolower(trim($wsCategory));

        return match ($clean) {
            'return', 'complaint', 'order_support', 'billing' => $clean,
            'hardware', 'software', 'digital', 'license' => 'technical',
            default => 'other',
        };
    }

    /**
     * @param list<string> $emails
     * @return array<string, array{id: int, name: string, phone: ?string}>
     */
    private function preloadCmsCustomersByEmail(PDO $cmsPdo, array $emails): array
    {
        $usersTbl = AppTier::cms()->moduleTable('users');
        $cleanEmails = array_values(array_unique(array_filter(array_map(
            static fn(string $e): string => strtolower(trim($e)),
            $emails
        ))));
        if ($cleanEmails === [] || !$this->repo->hasTable($usersTbl)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($cleanEmails), '?'));
        $stmt = $cmsPdo->prepare(
            'SELECT `id`, `email`, `first_name`, `last_name`, `username`, `phone` '
            . "FROM `{$usersTbl}` WHERE COALESCE(`special_access`, 1) = 1 AND LOWER(`email`) IN ({$ph})"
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
     * @param list<int|string> $wsTicketIds
     * @return array<int, string>
     */
    private function preloadTicketRequesterEmails(PDO $wsPdo, array $wsTicketIds): array
    {
        $relTbl = AppTier::workspace()->relationTable('tickets_contacts_records');
        $contactsTbl = AppTier::workspace()->moduleTable('contacts');
        if ($wsTicketIds === [] || !$this->repo->hasTable($relTbl) || !$this->repo->hasTable($contactsTbl)) {
            return [];
        }
        $ids = array_values(array_map('intval', $wsTicketIds));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $wsPdo->prepare(
            "SELECT rel.`ticket_id`, cnt.`email` FROM `{$relTbl}` rel "
            . "INNER JOIN `{$contactsTbl}` cnt ON cnt.`id` = rel.`contact_id` "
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
     * @param list<int|string> $wsTicketIds
     * @param list<string>     $ticketNos
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function preloadExistingCmsTickets(PDO $cmsPdo, array $wsTicketIds, array $ticketNos): array
    {
        unset($wsTicketIds);
        $ticketsTbl = AppTier::cms()->moduleTable('tickets');
        $wsToCmsMap = (new SqlCmsErpMirrorSyncRepository($cmsPdo))
            ->preloadIdentityMapPairs('tickets', 'cms_tickets');
        $cmsIds = array_values($wsToCmsMap);
        $clauses = [];
        $bind = [];
        if ($cmsIds !== []) {
            $clauses[] = '`id` IN (' . implode(',', array_fill(0, count($cmsIds), '?')) . ')';
            $bind = array_merge($bind, $cmsIds);
        }
        if ($ticketNos !== []) {
            $clauses[] = '`ticket_no` IN (' . implode(',', array_fill(0, count($ticketNos), '?')) . ')';
            $bind = array_merge($bind, $ticketNos);
        }
        if ($clauses === []) {
            return [[], []];
        }
        $stmt = $cmsPdo->prepare(
            "SELECT `id`, `ticket_no`, `category` FROM `{$ticketsTbl}` WHERE " . implode(' OR ', $clauses)
        );
        $stmt->execute($bind);
        $byCmsId = [];
        $byNo = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byCmsId[(int) $r['id']] = $r;
            $no = trim((string) ($r['ticket_no'] ?? ''));
            if ($no !== '') {
                $byNo[$no] = $r;
            }
        }
        $byWsId = [];
        foreach ($wsToCmsMap as $wsId => $cmsId) {
            if (isset($byCmsId[$cmsId])) {
                $byWsId[$wsId] = $byCmsId[$cmsId];
            }
        }

        return [$byWsId, $byNo];
    }
}
