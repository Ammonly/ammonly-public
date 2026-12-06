<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `CRM -> Shop` comment read-model projector synchronizing strictly public,
 * explicitly shared (`is_sync_enabled = 1`, non-internal, non-private) `c_mod_comments_records`
 * into Tier 4 `s_mod_ticket_comments_records` and revoking mirrors when comments turn private.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopTicketCommentProjector
{
    public function __construct(
        private SqlShopCustomerTicketSyncRepository $repo
    ) {
    }

    /** @param array<int, int> $shopTicketIdsByCrmId */
    public function projectPublicCommentsBatch(PDO $crmPdo, PDO $shopPdo, array $shopTicketIdsByCrmId): int
    {
        if (
            $shopTicketIdsByCrmId === []
            || !$this->repo->hasTable(AppTier::crm()->moduleTable('comments'))
            || !$this->repo->hasTable(AppTier::shop()->moduleTable('ticket_comments'))
        ) {
            return 0;
        }

        $cCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('comments'));
        $existingMap = $this->preloadExistingShopComments($shopPdo, array_values($shopTicketIdsByCrmId));
        if (!isset($cCols['is_sync_enabled']) && $existingMap === []) {
            return 0;
        }

        $crmComments = $this->fetchCandidateCrmComments(
            $crmPdo,
            $cCols,
            array_keys($shopTicketIdsByCrmId),
            array_keys($existingMap)
        );

        $touched = 0;
        foreach ($crmComments as $cm) {
            $shopTid = $shopTicketIdsByCrmId[(int) $cm['target_record_id']] ?? 0;
            if ($this->upsertProjectedComment($shopPdo, $cm, $shopTid, $existingMap[(int) $cm['id']] ?? null)) {
                $touched++;
            }
        }

        return $touched;
    }

    /**
     * @param array<string, mixed> $cCols
     * @param list<int>            $crmTicketIds
     * @param list<int>            $existingCrmCommentIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateCrmComments(
        PDO $crmPdo,
        array $cCols,
        array $crmTicketIds,
        array $existingCrmCommentIds
    ): array {
        $crmPrefix = AppTier::crm()->prefix();
        $ph = implode(',', array_fill(0, count($crmTicketIds), '?'));
        $syncCol = isset($cCols['is_sync_enabled']) ? 'c.`is_sync_enabled`' : '0 AS `is_sync_enabled`';
        $intCol = isset($cCols['is_internal']) ? ', c.`is_internal`' : ', 0 AS `is_internal`';
        $prvCol = isset($cCols['is_private']) ? ', c.`is_private`' : ', 0 AS `is_private`';
        $visCol = isset($cCols['visibility']) ? ', c.`visibility`' : ", 'public' AS `visibility`";
        $hasUsers = $this->repo->hasTable(AppTier::crm()->moduleTable('users'));
        $joinUsers = $hasUsers ? "LEFT JOIN `{$crmPrefix}mod_users_records` u ON u.`id` = c.`owner` " : '';
        $userSel = $hasUsers
            ? ', u.`first_name` AS `u_first`, u.`last_name` AS `u_last`, u.`username` AS `u_login`' : '';

        $publicConds = [
            isset($cCols['is_sync_enabled']) ? 'COALESCE(c.`is_sync_enabled`, 0) = 1' : '0 = 1',
            'COALESCE(c.`special_access`, 1) = 1',
        ];
        if (isset($cCols['is_internal'])) {
            $publicConds[] = 'COALESCE(c.`is_internal`, 0) = 0';
        }
        if (isset($cCols['is_private'])) {
            $publicConds[] = 'COALESCE(c.`is_private`, 0) = 0';
        }
        if (isset($cCols['visibility'])) {
            $publicConds[] = "LOWER(COALESCE(c.`visibility`, 'public')) NOT IN ('private', 'internal')";
        }

        $scopeClause = '(' . implode(' AND ', $publicConds) . ')';
        $bind = array_values(array_map('intval', $crmTicketIds));
        if ($existingCrmCommentIds !== []) {
            $exIds = array_values(array_map('intval', $existingCrmCommentIds));
            $exPh = implode(',', array_fill(0, count($exIds), '?'));
            $scopeClause = "({$scopeClause} OR c.`id` IN ({$exPh}))";
            $bind = array_merge($bind, $exIds);
        }

        $stmt = $crmPdo->prepare(
            'SELECT c.`id`, c.`target_record_id`, c.`content`, c.`author_display_name`, c.`author_origin_type`, '
            . "c.`special_access`, c.`created_at`, {$syncCol}{$intCol}{$prvCol}{$visCol}{$userSel} "
            . "FROM `{$crmPrefix}mod_comments_records` c {$joinUsers}"
            . "WHERE c.`target_module` = 'tickets' AND c.`target_record_id` IN ({$ph}) "
            . "AND {$scopeClause} ORDER BY c.`id` ASC"
        );
        $stmt->execute($bind);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<int> $shopTicketIds
     * @return array<int, array<string, mixed>>
     */
    private function preloadExistingShopComments(PDO $shopPdo, array $shopTicketIds): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $ids = array_values(array_unique(array_filter(array_map('intval', $shopTicketIds))));
        if ($ids === []) {
            return [];
        }
        $sPh = implode(',', array_fill(0, count($ids), '?'));
        $exStmt = $shopPdo->prepare(
            "SELECT `id`, `crm_comment_id`, `special_access` FROM `{$shopPrefix}mod_ticket_comments_records` "
            . "WHERE `ticket_id` IN ({$sPh}) AND `crm_comment_id` IS NOT NULL"
        );
        $exStmt->execute($ids);
        $map = [];
        foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $map[(int) $ex['crm_comment_id']] = $ex;
        }

        return $map;
    }

    /**
     * @param array<string, mixed>      $cm
     * @param array<string, mixed>|null $ex
     */
    private function upsertProjectedComment(PDO $shopPdo, array $cm, int $shopTid, ?array $ex): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        $isPublic = $this->isPublicComment($cm);
        if ($ex === null && (!$isPublic || $shopTid <= 0)) {
            return false;
        }
        $author = $this->resolveCommentAuthor($cm);
        if ($ex !== null) {
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_ticket_comments_records` "
                    . "SET `content` = :cnt, `author_display_name` = :auth, "
                . '`special_access` = :sa, `is_synced` = 1 WHERE `id` = :id'
            )->execute([
                ':cnt'  => (string) $cm['content'],
                ':auth' => $author,
                ':sa'   => $isPublic ? 1 : 3,
                ':id'   => $ex['id'],
            ]);
            return true;
        }
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_ticket_comments_records` (`ticket_id`, `crm_comment_id`, `content`, "
            . '`author_display_name`, `author_origin_type`, `is_synced`, `special_access`, `created_at`) '
            . 'VALUES (:tid, :cid, :cnt, :auth, :orig, 1, 1, :cat)'
        )->execute([
            ':tid'  => $shopTid,
            ':cid'  => (int) $cm['id'],
            ':cnt'  => (string) $cm['content'],
            ':auth' => $author,
            ':orig' => trim((string) ($cm['author_origin_type'] ?? '')) ?: 'crm_user',
            ':cat'  => (string) ($cm['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);

        return true;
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

    /** @param array<string, mixed> $cm */
    private function resolveCommentAuthor(array $cm): string
    {
        $explicit = trim((string) ($cm['author_display_name'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $full = trim(trim((string) ($cm['u_first'] ?? '')) . ' ' . trim((string) ($cm['u_last'] ?? '')));
        if ($full !== '') {
            return $full;
        }

        return trim((string) ($cm['u_login'] ?? '')) ?: 'Support Specialist';
    }
}
