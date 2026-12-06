<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `CRM -> Shop` RMA complaint comment projector enforcing `is_sync_enabled = 1`,
 * `is_internal = 0`, `is_private = 0`, and `visibility NOT IN ('private', 'internal')`
 * with batch preloading and revocation of previously projected comments that turn private.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopRmaCommentProjector
{
    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo
    ) {
    }

    /** @param array<int, int> $complaintByTicketId */
    public function syncPublicTicketCommentsBatch(PDO $crmPdo, PDO $shopPdo, array $complaintByTicketId): int
    {
        if (
            $complaintByTicketId === []
            || !$this->repo->tableExists(AppTier::crm()->moduleTable('comments'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('complaint_comments'))
        ) {
            return 0;
        }
        $crmCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('comments'));
        $existingByCrmId = $this->preloadExistingComplaintComments($shopPdo, array_values($complaintByTicketId));
        if (!isset($crmCols['is_sync_enabled']) && $existingByCrmId === []) {
            return 0;
        }

        $crmComments = $this->fetchCandidateRmaComments(
            $crmPdo,
            $crmCols,
            array_keys($complaintByTicketId),
            array_keys($existingByCrmId)
        );
        $touched = 0;
        foreach ($crmComments as $cm) {
            $cid = (int) $cm['id'];
            $complaintId = $complaintByTicketId[(int) $cm['target_record_id']] ?? 0;
            $savedId = $this->applySingleCommentRow($shopPdo, $cm, $complaintId, $existingByCrmId[$cid] ?? 0);
            if ($savedId !== null) {
                $existingByCrmId[$cid] = $savedId;
                $touched++;
            }
        }

        return $touched;
    }

    /** @param array<string, mixed> $cm */
    private function applySingleCommentRow(PDO $shopPdo, array $cm, int $complaintId, int $existingShopId): ?int
    {
        $shopPrefix = AppTier::shop()->prefix();
        $isPublic = $this->isPublicComment($cm);
        if ($existingShopId > 0) {
            if (!$isPublic) {
                $shopPdo->prepare(
                    "UPDATE `{$shopPrefix}mod_complaint_comments_records` SET `special_access` = 3 WHERE `id` = :id"
                )->execute([':id' => $existingShopId]);
            }
            return !$isPublic ? $existingShopId : null;
        }
        if (!$isPublic || $complaintId <= 0) {
            return null;
        }
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_complaint_comments_records` (`complaint_id`, `crm_comment_id`, `content`, "
            . '`author_display_name`, `author_origin_type`, `is_synced`, `special_access`, `created_at`) '
            . 'VALUES (:cmp, :cid, :cnt, :auth, :orig, 1, 1, :cat)'
        )->execute([
            ':cmp'  => $complaintId,
            ':cid'  => (int) $cm['id'],
            ':cnt'  => (string) $cm['content'],
            ':auth' => (string) ($cm['author_display_name'] ?? 'Support'),
            ':orig' => (string) ($cm['author_origin_type'] ?? 'crm_user'),
            ':cat'  => (string) ($cm['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);

        return (int) $shopPdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $crmCols
     * @param list<int>            $crmTicketIds
     * @param list<int>            $existingCrmCommentIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateRmaComments(
        PDO $crmPdo,
        array $crmCols,
        array $crmTicketIds,
        array $existingCrmCommentIds
    ): array {
        $crmPrefix = AppTier::crm()->prefix();
        $tPh = implode(',', array_fill(0, count($crmTicketIds), '?'));
        $syncCol = isset($crmCols['is_sync_enabled']) ? '`is_sync_enabled`' : '0 AS `is_sync_enabled`';
        $intCol = isset($crmCols['is_internal']) ? ', `is_internal`' : ', 0 AS `is_internal`';
        $prvCol = isset($crmCols['is_private']) ? ', `is_private`' : ', 0 AS `is_private`';
        $visCol = isset($crmCols['visibility']) ? ', `visibility`' : ", 'public' AS `visibility`";

        $publicConds = [
            isset($crmCols['is_sync_enabled']) ? 'COALESCE(`is_sync_enabled`, 0) = 1' : '0 = 1',
            'COALESCE(`special_access`, 1) = 1',
        ];
        if (isset($crmCols['is_internal'])) {
            $publicConds[] = 'COALESCE(`is_internal`, 0) = 0';
        }
        if (isset($crmCols['is_private'])) {
            $publicConds[] = 'COALESCE(`is_private`, 0) = 0';
        }
        if (isset($crmCols['visibility'])) {
            $publicConds[] = "LOWER(COALESCE(`visibility`, 'public')) NOT IN ('private', 'internal')";
        }

        $scopeClause = '(' . implode(' AND ', $publicConds) . ')';
        $bind = array_values(array_map('intval', $crmTicketIds));
        if ($existingCrmCommentIds !== []) {
            $exIds = array_values(array_map('intval', $existingCrmCommentIds));
            $exPh = implode(',', array_fill(0, count($exIds), '?'));
            $scopeClause = "({$scopeClause} OR `id` IN ({$exPh}))";
            $bind = array_merge($bind, $exIds);
        }

        $stmt = $crmPdo->prepare(
            'SELECT `id`, `target_record_id`, `content`, `author_display_name`, `author_origin_type`, '
            . "`special_access`, `created_at`, {$syncCol}{$intCol}{$prvCol}{$visCol} "
            . "FROM `{$crmPrefix}mod_comments_records` WHERE `target_module` = 'tickets' "
            . "AND `target_record_id` IN ({$tPh}) AND {$scopeClause} ORDER BY `id` ASC"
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
     * @return array<int, int>
     */
    private function preloadExistingComplaintComments(PDO $shopPdo, array $complaintIds): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $ids = array_values(array_unique(array_filter(array_map('intval', $complaintIds))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $shopPdo->prepare(
            "SELECT `id`, `crm_comment_id` FROM `{$shopPrefix}mod_complaint_comments_records` "
            . "WHERE `complaint_id` IN ({$ph}) AND `crm_comment_id` IS NOT NULL"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['crm_comment_id']] = (int) $row['id'];
        }

        return $map;
    }
}
