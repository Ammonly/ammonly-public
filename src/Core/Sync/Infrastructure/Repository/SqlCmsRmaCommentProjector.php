<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `Workspace -> CMS` RMA complaint comment projector enforcing `is_sync_enabled = 1`,
 * `is_internal = 0`, `is_private = 0`, and `visibility NOT IN ('private', 'internal')`
 * with batch preloading and revocation of previously projected comments that turn private.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsRmaCommentProjector
{
    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo
    ) {
    }

    /** @return ?array<string, mixed> */
    public function findCmsComplaintCommentWithParent(int $cmsCommentId): ?array
    {
        $commentsTbl = AppTier::cms()->moduleTable('complaint_comments');
        $complaintsTbl = AppTier::cms()->moduleTable('complaints');
        if ($cmsCommentId <= 0 || !$this->repo->tableExists($commentsTbl)
            || !$this->repo->tableExists($complaintsTbl)) {
            return null;
        }
        $pdo = $this->repo->getPdo();
        $stmt = $pdo->prepare(
            'SELECT cc.`id`, cc.`complaint_id`, cc.`content`, cc.`author_display_name`, '
            . 'cc.`author_origin_type`, cc.`is_synced`, c.`complaint_number`, c.`ticket_no` '
            . "FROM `{$commentsTbl}` cc INNER JOIN `{$complaintsTbl}` c ON c.`id` = cc.`complaint_id` "
            . 'WHERE cc.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $cmsCommentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $compId = (int) $row['complaint_id'];
        $tno = trim((string) (($row['ticket_no'] ?? '') ?: ($row['complaint_number'] ?? '')));
        $row['workspace_comment_id'] = $this->repo->resolveMappedTargetId(
            'cms', 'cms_complaint_comments', $cmsCommentId, 'workspace', 'comments'
        );
        $row['workspace_ticket_id'] = $this->repo->resolveMappedTargetId(
            'cms', 'cms_complaints', $compId, 'workspace', 'tickets'
        ) ?? $this->findWorkspaceTicketIdByNumber($pdo, $tno);

        return $row;
    }

    public function persistTicketCommentAcrossTiers(
        int $cmsCommentId, int $wsTicketId, string $content, string $author
    ): int {
        $pdo = $this->repo->getPdo();
        $wsCommentsTbl = AppTier::workspace()->moduleTable('comments');
        $cmsCommentsTbl = AppTier::cms()->moduleTable('complaint_comments');
        $wsCommentId = 0;
        if ($wsTicketId > 0 && $this->repo->tableExists($wsCommentsTbl)) {
            $pdo->prepare(
                "INSERT INTO `{$wsCommentsTbl}` (`content`, `target_module`, `target_record_id`, `ticket_id`, "
                . '`author_display_name`, `author_origin_type`, `is_sync_enabled`, `created_by`, `owner`, '
                . "`special_access`) VALUES (:cnt, 'tickets', :tid1, :tid2, :auth, 'cms_contact', 1, 1, 1, 1)"
            )->execute([':cnt' => $content, ':tid1' => $wsTicketId, ':tid2' => $wsTicketId, ':auth' => $author]);
            $wsCommentId = (int) $pdo->lastInsertId();
        }
        if ($wsCommentId > 0 && $this->repo->tableExists($cmsCommentsTbl)) {
            $pdo->prepare("UPDATE `{$cmsCommentsTbl}` SET `is_synced` = 1 WHERE `id` = :id")
                ->execute([':id' => $cmsCommentId]);
            $this->repo->recordIdentityMapping('comments', $wsCommentId, 'cms_complaint_comments', $cmsCommentId);
        }

        return $wsCommentId;
    }

    private function findWorkspaceTicketIdByNumber(PDO $pdo, string $ticketNo): ?int
    {
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        if ($ticketNo === '' || !$this->repo->tableExists($wsTicketsTbl)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT `id` FROM `{$wsTicketsTbl}` WHERE `ticket_no` = :tno LIMIT 1");
        $stmt->execute([':tno' => $ticketNo]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /** @param array<int, int> $complaintByTicketId */
    public function syncPublicTicketCommentsBatch(PDO $wsPdo, PDO $cmsPdo, array $complaintByTicketId): int
    {
        $wsCommentsTbl = AppTier::workspace()->moduleTable('comments');
        $cmsCommentsTbl = AppTier::cms()->moduleTable('complaint_comments');
        if (
            $complaintByTicketId === []
            || !$this->repo->tableExists($wsCommentsTbl)
            || !$this->repo->tableExists($cmsCommentsTbl)
        ) {
            return 0;
        }
        $wsCols = SqlTableSchemaHelper::getTableColumns($wsPdo, $wsCommentsTbl);
        [$existingByWsId, $existingBySignature] = $this->preloadExistingComplaintComments(
            $cmsPdo, $cmsCommentsTbl, array_values($complaintByTicketId)
        );
        if (!isset($wsCols['is_sync_enabled']) && $existingByWsId === [] && $existingBySignature === []) {
            return 0;
        }

        $wsComments = $this->fetchCandidateRmaComments(
            $wsPdo,
            $wsCommentsTbl,
            $wsCols,
            array_keys($complaintByTicketId),
            array_keys($existingByWsId),
            $existingBySignature !== []
        );
        $touched = 0;
        foreach ($wsComments as $cm) {
            $wsCid = (int) $cm['id'];
            $complaintId = $complaintByTicketId[(int) $cm['target_record_id']] ?? 0;
            $sig = $complaintId . '|' . trim((string) ($cm['content'] ?? ''));
            $existingCmsId = $existingByWsId[$wsCid] ?? ($existingBySignature[$sig] ?? 0);
            $savedId = $this->applySingleCommentRow($cmsPdo, $cmsCommentsTbl, $cm, $complaintId, $existingCmsId);
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('comments', $wsCid, 'cms_complaint_comments', $savedId);
                $existingByWsId[$wsCid] = $savedId;
                $existingBySignature[$sig] = $savedId;
                $touched++;
            }
        }

        return $touched;
    }

    /** @param array<string, mixed> $cm */
    private function applySingleCommentRow(
        PDO $cmsPdo, string $cmsCommentsTbl, array $cm, int $complaintId, int $existingCmsId
    ): ?int {
        $isPublic = $this->isPublicComment($cm);
        if ($existingCmsId > 0) {
            if (!$isPublic) {
                $cmsPdo->prepare("UPDATE `{$cmsCommentsTbl}` SET `special_access` = 3 WHERE `id` = :id")
                    ->execute([':id' => $existingCmsId]);
            }

            return !$isPublic ? $existingCmsId : null;
        }
        if (!$isPublic || $complaintId <= 0) {
            return null;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsCommentsTbl}` (`complaint_id`, `content`, `author_display_name`, "
            . '`author_origin_type`, `is_synced`, `special_access`, `created_at`) '
            . 'VALUES (:cmp, :cnt, :auth, :orig, 1, 1, :cat)'
        )->execute([
            ':cmp'  => $complaintId,
            ':cnt'  => (string) $cm['content'],
            ':auth' => (string) ($cm['author_display_name'] ?? 'Support'),
            ':orig' => (string) ($cm['author_origin_type'] ?? 'workspace_user'),
            ':cat'  => (string) ($cm['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);

        return (int) $cmsPdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $wsCols
     * @param list<int>            $wsTicketIds
     * @param list<int>            $existingWsCommentIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateRmaComments(
        PDO $wsPdo,
        string $wsCommentsTbl,
        array $wsCols,
        array $wsTicketIds,
        array $existingWsCommentIds,
        bool $includeAllTicketCommentsForRevocation
    ): array {
        $tPh = implode(',', array_fill(0, count($wsTicketIds), '?'));
        $syncCol = isset($wsCols['is_sync_enabled']) ? '`is_sync_enabled`' : '0 AS `is_sync_enabled`';
        $intCol = isset($wsCols['is_internal']) ? ', `is_internal`' : ', 0 AS `is_internal`';
        $prvCol = isset($wsCols['is_private']) ? ', `is_private`' : ', 0 AS `is_private`';
        $visCol = isset($wsCols['visibility']) ? ', `visibility`' : ", 'public' AS `visibility`";

        $bind = array_values(array_map('intval', $wsTicketIds));
        $scopeSql = '';
        if (!$includeAllTicketCommentsForRevocation) {
            $publicConds = [
                isset($wsCols['is_sync_enabled']) ? 'COALESCE(`is_sync_enabled`, 0) = 1' : '0 = 1',
                'COALESCE(`special_access`, 1) = 1',
            ];
            if (isset($wsCols['is_internal'])) {
                $publicConds[] = 'COALESCE(`is_internal`, 0) = 0';
            }
            if (isset($wsCols['is_private'])) {
                $publicConds[] = 'COALESCE(`is_private`, 0) = 0';
            }
            if (isset($wsCols['visibility'])) {
                $publicConds[] = "LOWER(COALESCE(`visibility`, 'public')) NOT IN ('private', 'internal')";
            }
            $clause = '(' . implode(' AND ', $publicConds) . ')';
            if ($existingWsCommentIds !== []) {
                $exIds = array_values(array_map('intval', $existingWsCommentIds));
                $exPh = implode(',', array_fill(0, count($exIds), '?'));
                $clause = "({$clause} OR `id` IN ({$exPh}))";
                $bind = array_merge($bind, $exIds);
            }
            $scopeSql = " AND {$clause}";
        }

        $stmt = $wsPdo->prepare(
            'SELECT `id`, `target_record_id`, `content`, `author_display_name`, `author_origin_type`, '
            . "`special_access`, `created_at`, {$syncCol}{$intCol}{$prvCol}{$visCol} "
            . "FROM `{$wsCommentsTbl}` WHERE `target_module` = 'tickets' "
            . "AND `target_record_id` IN ({$tPh}){$scopeSql} ORDER BY `id` ASC"
        );
        $stmt->execute($bind);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $cm */
    private function isPublicComment(array $cm): bool
    {
        $visibility = strtolower(trim((string) ($cm['visibility'] ?? 'public')));

        return (int) ($cm['is_sync_enabled'] ?? 0) === 1
            && (int) ($cm['special_access'] ?? 1) === 1
            && (int) ($cm['is_internal'] ?? 0) === 0
            && (int) ($cm['is_private'] ?? 0) === 0
            && !in_array($visibility, ['private', 'internal'], true);
    }

    /**
     * @param list<int> $complaintIds
     * @return array{0: array<int, int>, 1: array<string, int>}
     */
    private function preloadExistingComplaintComments(PDO $cmsPdo, string $cmsCommentsTbl, array $complaintIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $complaintIds))));
        if ($ids === []) {
            return [[], []];
        }
        $byWsId = $this->repo->preloadIdentityMapPairs('comments', 'cms_complaint_comments');
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $cmsPdo->prepare(
            "SELECT `id`, `complaint_id`, `content` FROM `{$cmsCommentsTbl}` WHERE `complaint_id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $bySig = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sig = ((int) $row['complaint_id']) . '|' . trim((string) ($row['content'] ?? ''));
            $bySig[$sig] = (int) $row['id'];
        }

        return [$byWsId, $bySig];
    }
}
