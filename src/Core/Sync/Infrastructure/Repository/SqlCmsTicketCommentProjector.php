<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Batch `Workspace -> CMS` comment read-model projector synchronizing strictly public,
 * explicitly shared (`is_sync_enabled = 1`, non-internal, non-private) `mod_comments_records`
 * into CMS `mod_ticket_comments_records` and revoking mirrors when comments turn private.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsTicketCommentProjector
{
    private const int CMS_SYNC_PROFILE_ID = 2;

    public function __construct(
        private SqlCmsCustomerTicketSyncRepository $repo
    ) {
    }

    /** @param array<int, int> $cmsTicketIdsByWsId */
    public function projectPublicCommentsBatch(PDO $wsPdo, PDO $cmsPdo, array $cmsTicketIdsByWsId): int
    {
        $wsCommentsTbl = AppTier::workspace()->moduleTable('comments');
        $cmsCommentsTbl = AppTier::cms()->moduleTable('ticket_comments');
        if (
            $cmsTicketIdsByWsId === []
            || !$this->repo->hasTable($wsCommentsTbl)
            || !$this->repo->hasTable($cmsCommentsTbl)
        ) {
            return 0;
        }

        $cCols = SqlTableSchemaHelper::getTableColumns($wsPdo, $wsCommentsTbl);
        [$existingByWsId, $existingBySig] = $this->preloadExistingCmsComments(
            $cmsPdo, $cmsCommentsTbl, array_values($cmsTicketIdsByWsId)
        );
        if (!isset($cCols['is_sync_enabled']) && $existingByWsId === [] && $existingBySig === []) {
            return 0;
        }

        $wsComments = $this->fetchCandidateWorkspaceComments(
            $wsPdo,
            $wsCommentsTbl,
            $cCols,
            array_keys($cmsTicketIdsByWsId),
            array_keys($existingByWsId),
            $existingBySig !== []
        );

        $touched = 0;
        foreach ($wsComments as $cm) {
            $wsCid = (int) $cm['id'];
            $cmsTid = $cmsTicketIdsByWsId[(int) $cm['target_record_id']] ?? 0;
            $sig = $cmsTid . '|' . trim((string) ($cm['content'] ?? ''));
            $existing = $existingByWsId[$wsCid] ?? ($existingBySig[$sig] ?? null);
            $savedId = $this->upsertProjectedComment($cmsPdo, $cmsCommentsTbl, $cm, $cmsTid, $existing);
            if ($savedId !== null) {
                $this->repo->identityMap()->recordMapping(new SyncIdentityMapPayloadDto(
                    self::CMS_SYNC_PROFILE_ID, 'workspace', 'comments', $wsCid, 'cms', 'cms_ticket_comments', $savedId
                ));
                $existingByWsId[$wsCid] = ['id' => $savedId];
                $existingBySig[$sig] = ['id' => $savedId];
                $touched++;
            }
        }

        return $touched;
    }

    /**
     * @param array<string, mixed> $cCols
     * @param list<int>            $wsTicketIds
     * @param list<int>            $existingWsCommentIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateWorkspaceComments(
        PDO $wsPdo,
        string $wsCommentsTbl,
        array $cCols,
        array $wsTicketIds,
        array $existingWsCommentIds,
        bool $includeAllTicketCommentsForRevocation
    ): array {
        $wsUsersTbl = AppTier::workspace()->moduleTable('users');
        $ph = implode(',', array_fill(0, count($wsTicketIds), '?'));
        $syncCol = isset($cCols['is_sync_enabled']) ? 'c.`is_sync_enabled`' : '0 AS `is_sync_enabled`';
        $intCol = isset($cCols['is_internal']) ? ', c.`is_internal`' : ', 0 AS `is_internal`';
        $prvCol = isset($cCols['is_private']) ? ', c.`is_private`' : ', 0 AS `is_private`';
        $visCol = isset($cCols['visibility']) ? ', c.`visibility`' : ", 'public' AS `visibility`";
        $hasUsers = $this->repo->hasTable($wsUsersTbl);
        $joinUsers = $hasUsers ? "LEFT JOIN `{$wsUsersTbl}` u ON u.`id` = c.`owner` " : '';
        $userSel = $hasUsers
            ? ', u.`first_name` AS `u_first`, u.`last_name` AS `u_last`, u.`username` AS `u_login`'
            : '';

        $bind = array_values(array_map('intval', $wsTicketIds));
        $scopeSql = $includeAllTicketCommentsForRevocation
            ? ''
            : $this->buildPublicVisibilityScopeSql($cCols, $existingWsCommentIds, $bind);

        $stmt = $wsPdo->prepare(
            'SELECT c.`id`, c.`target_record_id`, c.`content`, c.`author_display_name`, c.`author_origin_type`, '
            . "c.`special_access`, c.`created_at`, {$syncCol}{$intCol}{$prvCol}{$visCol}{$userSel} "
            . "FROM `{$wsCommentsTbl}` c {$joinUsers}"
            . "WHERE c.`target_module` = 'tickets' AND c.`target_record_id` IN ({$ph}){$scopeSql} ORDER BY c.`id` ASC"
        );
        $stmt->execute($bind);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $cCols
     * @param list<int>            $existingWsCommentIds
     * @param list<int>            $bind
     */
    private function buildPublicVisibilityScopeSql(array $cCols, array $existingWsCommentIds, array &$bind): string
    {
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
        $clause = '(' . implode(' AND ', $publicConds) . ')';
        if ($existingWsCommentIds !== []) {
            $exIds = array_values(array_map('intval', $existingWsCommentIds));
            $exPh = implode(',', array_fill(0, count($exIds), '?'));
            $clause = "({$clause} OR c.`id` IN ({$exPh}))";
            $bind = array_merge($bind, $exIds);
        }

        return " AND {$clause}";
    }

    /**
     * @param list<int> $cmsTicketIds
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function preloadExistingCmsComments(PDO $cmsPdo, string $cmsCommentsTbl, array $cmsTicketIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cmsTicketIds))));
        if ($ids === []) {
            return [[], []];
        }
        $wsToCms = (new SqlCmsErpMirrorSyncRepository($cmsPdo))
            ->preloadIdentityMapPairs('comments', 'cms_ticket_comments');
        $sPh = implode(',', array_fill(0, count($ids), '?'));
        $exStmt = $cmsPdo->prepare(
            "SELECT `id`, `ticket_id`, `content`, `special_access` FROM `{$cmsCommentsTbl}` "
            . "WHERE `ticket_id` IN ({$sPh})"
        );
        $exStmt->execute($ids);
        $byCmsId = [];
        $bySig = [];
        foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $cid = (int) $ex['id'];
            $byCmsId[$cid] = $ex;
            $sig = ((int) $ex['ticket_id']) . '|' . trim((string) ($ex['content'] ?? ''));
            $bySig[$sig] = $ex;
        }
        $byWsId = [];
        foreach ($wsToCms as $wsId => $cmsId) {
            if (isset($byCmsId[$cmsId])) {
                $byWsId[$wsId] = $byCmsId[$cmsId];
            }
        }

        return [$byWsId, $bySig];
    }

    /**
     * @param array<string, mixed>      $cm
     * @param array<string, mixed>|null $ex
     */
    private function upsertProjectedComment(
        PDO $cmsPdo, string $cmsCommentsTbl, array $cm, int $cmsTid, ?array $ex
    ): ?int {
        $isPublic = $this->isPublicComment($cm);
        if ($ex === null && (!$isPublic || $cmsTid <= 0)) {
            return null;
        }
        $author = $this->resolveCommentAuthor($cm);
        if ($ex !== null) {
            $existingId = (int) $ex['id'];
            $cmsPdo->prepare(
                "UPDATE `{$cmsCommentsTbl}` SET `content` = :cnt, `author_display_name` = :auth, "
                . '`special_access` = :sa, `is_synced` = 1 WHERE `id` = :id'
            )->execute([
                ':cnt'  => (string) $cm['content'],
                ':auth' => $author,
                ':sa'   => $isPublic ? 1 : 3,
                ':id'   => $existingId,
            ]);

            return $existingId;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsCommentsTbl}` (`ticket_id`, `content`, `author_display_name`, "
            . '`author_origin_type`, `is_synced`, `special_access`, `created_at`) '
            . 'VALUES (:tid, :cnt, :auth, :orig, 1, 1, :cat)'
        )->execute([
            ':tid'  => $cmsTid,
            ':cnt'  => (string) $cm['content'],
            ':auth' => $author,
            ':orig' => trim((string) ($cm['author_origin_type'] ?? '')) ?: 'workspace_user',
            ':cat'  => (string) ($cm['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);

        return (int) $cmsPdo->lastInsertId();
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
