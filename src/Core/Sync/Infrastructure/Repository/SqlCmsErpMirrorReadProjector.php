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
 * Projects shared Workspace commercial & knowledge read models (`#66 Quotes`, `#51 Contracts`,
 * `#75 Projects`, `#101 KnowledgeBase`) into CMS mirror tables with strict `is_shared = 1`
 * enforcement, unshare revocation, and batch mirror preloading.
 */
final readonly class SqlCmsErpMirrorReadProjector
{
    private const array PRIVATE_KB_SCOPES = ['internal', 'internal_crm', 'internal_workspace', 'private'];

    private SqlCmsAftersalesAndAssetProjector $aftersalesProjector;
    private SqlCmsCompanyAndInvoiceProjector $companyInvoiceProjector;
    private SqlCmsQuoteMirrorProjector $quoteProjector;

    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo,
        ?SqlCmsAftersalesAndAssetProjector $aftersalesProjector = null,
        ?SqlCmsCompanyAndInvoiceProjector $companyInvoiceProjector = null,
        ?SqlCmsQuoteMirrorProjector $quoteProjector = null
    ) {
        $this->aftersalesProjector = $aftersalesProjector ?? new SqlCmsAftersalesAndAssetProjector($repo);
        $this->companyInvoiceProjector = $companyInvoiceProjector ?? new SqlCmsCompanyAndInvoiceProjector($repo);
        $this->quoteProjector = $quoteProjector ?? new SqlCmsQuoteMirrorProjector($repo);
    }

    public function projectWorkspaceCompaniesAndContactsToCms(int $limit = 100): int
    {
        return $this->companyInvoiceProjector->projectWorkspaceCompaniesAndContactsToCms($limit);
    }

    public function projectWorkspaceInvoicesToCms(int $limit = 100): int
    {
        return $this->companyInvoiceProjector->projectWorkspaceInvoicesToCms($limit);
    }

    public function projectWorkspaceQuotesToCms(int $limit = 100): int
    {
        return $this->quoteProjector->projectWorkspaceQuotesToCms($limit);
    }

    public function projectWorkspaceContractsAndProjectsToCms(int $limit = 100): int
    {
        return SyncExecutionContext::runSuppressed(function () use ($limit): int {
            $compMap = $this->repo->preloadCompanyIdMap();
            return $this->syncContracts($compMap, $limit) + $this->syncProjects($compMap, $limit);
        });
    }

    public function projectSoldItemsAndDigitalsToCms(int $limit = 100): int
    {
        return $this->aftersalesProjector->projectSoldItemsAndDigitalsToCms($limit);
    }

    public function projectRmaTicketsAndCommentsToCms(int $limit = 100): int
    {
        return $this->aftersalesProjector->projectRmaTicketsAndCommentsToCms($limit);
    }

    public function projectKnowledgeBaseToCms(int $limit = 100): int
    {
        $wsKbTbl = AppTier::workspace()->moduleTable('knowledge_base');
        $cmsKbTbl = AppTier::cms()->moduleTable('kb_articles');
        if (!$this->hasPair($wsKbTbl, $cmsKbTbl)) {
            return 0;
        }
        return SyncExecutionContext::runSuppressed(fn(): int => $this->syncKnowledgeBaseBatch($limit));
    }

    private function syncKnowledgeBaseBatch(int $limit): int
    {
        $wsKbTbl = AppTier::workspace()->moduleTable('knowledge_base');
        $cmsKbTbl = AppTier::cms()->moduleTable('kb_articles');
        $pdo = $this->repo->getPdo();
        $kbCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsKbTbl);
        if (!isset($kbCols['is_shared'])) {
            return 0;
        }
        $prodMap = $this->repo->preloadCatalogIdMap('products');
        $srvMap = $this->repo->preloadCatalogIdMap('services');
        [$existingByWsId, $existingByNo] = $this->preloadExistingCmsByNumber(
            $pdo, $cmsKbTbl, 'article_no', 'knowledge_base', 'cms_kb_articles'
        );
        $visCol = isset($kbCols['visibility_scope'])
            ? ', `visibility_scope`'
            : ", 'public_helpdesk' AS `visibility_scope`";
        $activeCol = isset($kbCols['is_active']) ? '`is_active`' : '1 AS `is_active`';
        [$where, $params] = $this->buildSharedOrExistingClause(
            array_keys($existingByWsId), 'article_no', array_keys($existingByNo)
        );
        $rows = $this->fetchSharedRows(
            $pdo,
            "SELECT `id`, `article_no`, `title`, `summary`, `solution_content`, `product_id`, `service_id`, "
            . "`language_code`, {$activeCol}, `article_status`, `is_shared`, `special_access`{$visCol} "
            . "FROM `{$wsKbTbl}` WHERE {$where} ORDER BY `id` DESC LIMIT :lim",
            $params,
            $limit
        );
        $count = 0;
        foreach ($rows as $r) {
            $wsId = (int) $r['id'];
            $ano = trim((string) $r['article_no']);
            $existingId = $existingByWsId[$wsId] ?? ($existingByNo[$ano] ?? 0);
            $savedId = $this->upsertSingleKbArticleMirror($pdo, $cmsKbTbl, $r, $prodMap, $srvMap, $existingId);
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('knowledge_base', $wsId, 'cms_kb_articles', $savedId);
                $existingByWsId[$wsId] = $savedId;
                $existingByNo[$ano] = $savedId;
                $count++;
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $r @param array<int, int> $prodMap @param array<int, int> $srvMap */
    private function upsertSingleKbArticleMirror(
        PDO $cmsPdo, string $cmsKbTbl, array $r, array $prodMap, array $srvMap, int $existingId
    ): ?int {
        $visScope = strtolower(trim((string) ($r['visibility_scope'] ?? 'public_helpdesk')));
        $active = (int) ($r['is_shared'] ?? 0) === 1
            && !in_array($visScope, self::PRIVATE_KB_SCOPES, true)
            && (int) ($r['is_active'] ?? 1) === 1
            && (string) ($r['article_status'] ?? 'published') === 'published'
            && (int) ($r['special_access'] ?? 1) === 1;
        if ($existingId <= 0 && !$active) {
            return null;
        }
        $wsPid = !empty($r['product_id']) ? (int) $r['product_id'] : null;
        $wsSid = !empty($r['service_id']) ? (int) $r['service_id'] : null;
        return $this->persistMirrorColumns($cmsPdo, $cmsKbTbl, [
            'article_no' => (string) $r['article_no'], 'title' => (string) $r['title'],
            'summary' => $r['summary'] ?? null, 'content_html' => $r['solution_content'] ?? null,
            'product_id' => $wsPid !== null ? ($prodMap[$wsPid] ?? null) : null,
            'service_id' => $wsSid !== null ? ($srvMap[$wsSid] ?? null) : null,
            'language_code' => (string) ($r['language_code'] ?? '*'), 'special_access' => $active ? 1 : 0,
        ], $existingId);
    }

    /** @param array<int, int> $compMap */
    private function syncContracts(array $compMap, int $limit): int
    {
        $wsContractsTbl = AppTier::workspace()->moduleTable('contracts');
        $cmsContractsTbl = AppTier::cms()->moduleTable('contracts');
        $pdo = $this->repo->getPdo();
        if (!$this->hasPair($wsContractsTbl, $cmsContractsTbl)
            || !SqlTableSchemaHelper::hasColumn($pdo, $wsContractsTbl, 'is_shared')) {
            return 0;
        }
        [$existingByWsId, $existingByNo] = $this->preloadExistingCmsByNumber(
            $pdo, $cmsContractsTbl, 'contract_no', 'contracts', 'cms_contracts'
        );
        [$where, $params] = $this->buildSharedOrExistingClause(
            array_keys($existingByWsId), 'contract_no', array_keys($existingByNo)
        );
        $rows = $this->fetchSharedRows(
            $pdo,
            'SELECT `id`, `contract_no`, `contract_name`, `contract_type`, `sla_level`, `contract_status`, '
            . '`company_id`, `contract_value_net`, `currency`, `payment_terms_days`, `included_hours`, '
            . '`used_hours_current_cycle`, `remaining_hours_current_cycle`, `start_date`, `end_date`, '
            . "`is_shared`, `special_access` FROM `{$wsContractsTbl}` WHERE {$where} ORDER BY `id` DESC LIMIT :lim",
            $params,
            $limit
        );
        $cnt = 0;
        foreach ($rows as $r) {
            $wsId = (int) $r['id'];
            $cno = trim((string) $r['contract_no']);
            $existingId = $existingByWsId[$wsId] ?? ($existingByNo[$cno] ?? 0);
            $savedId = $this->upsertSingleContractMirror($pdo, $cmsContractsTbl, $r, $compMap, $existingId);
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('contracts', $wsId, 'cms_contracts', $savedId);
                $existingByWsId[$wsId] = $savedId;
                $existingByNo[$cno] = $savedId;
                $cnt++;
            }
        }
        return $cnt;
    }

    /** @param array<string, mixed> $r @param array<int, int> $compMap */
    private function upsertSingleContractMirror(
        PDO $cmsPdo, string $cmsContractsTbl, array $r, array $compMap, int $existingId
    ): ?int {
        $cmsCompId = $compMap[(int) $r['company_id']] ?? null;
        $wsAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $wsAccess === 1;
        if ($existingId <= 0 && (!$isActiveShared || $cmsCompId === null)) {
            return null;
        }
        return $this->persistMirrorColumns($cmsPdo, $cmsContractsTbl, [
            'contract_no' => (string) $r['contract_no'], 'contract_name' => (string) $r['contract_name'],
            'contract_type' => (string) ($r['contract_type'] ?? 'sla_support'),
            'sla_level' => (string) ($r['sla_level'] ?? 'std'),
            'contract_status' => (string) ($r['contract_status'] ?? 'active'), 'company_id' => $cmsCompId,
            'contract_value_net' => $r['contract_value_net'] ?? null,
            'currency' => (string) ($r['currency'] ?? 'EUR'),
            'payment_terms_days' => (int) ($r['payment_terms_days'] ?? 14),
            'included_hours' => (float) ($r['included_hours'] ?? 0),
            'used_hours_current_cycle' => (float) ($r['used_hours_current_cycle'] ?? 0),
            'remaining_hours_current_cycle' => (float) ($r['remaining_hours_current_cycle'] ?? 0),
            'start_date' => $r['start_date'] ?? null, 'end_date' => $r['end_date'] ?? null,
            'special_access' => $this->resolveTargetAccess($isActiveShared, $wsAccess),
        ], $existingId);
    }

    /** @param array<int, int> $compMap */
    private function syncProjects(array $compMap, int $limit): int
    {
        $wsProjectsTbl = AppTier::workspace()->moduleTable('projects');
        $cmsProjectsTbl = AppTier::cms()->moduleTable('projects');
        $pdo = $this->repo->getPdo();
        if (!$this->hasPair($wsProjectsTbl, $cmsProjectsTbl)
            || !SqlTableSchemaHelper::hasColumn($pdo, $wsProjectsTbl, 'is_shared')) {
            return 0;
        }
        $ctrMap = $this->repo->preloadNaturalKeyIdMap(
            'contracts', 'cms_contracts', 'contract_no', 'contract_no', 'trim'
        );
        [$existingByWsId, $existingByKey] = $this->preloadExistingCmsProjects($pdo, $cmsProjectsTbl);
        [$where, $params] = $this->buildSharedOrExistingClause(array_keys($existingByWsId), null, []);
        $rows = $this->fetchSharedRows(
            $pdo,
            'SELECT `id`, `project_name`, `project_status`, `company_id`, `contract_id`, `progress`, '
            . "`start_date`, `target_end_date`, `is_shared`, `special_access` FROM `{$wsProjectsTbl}` "
            . "WHERE {$where} ORDER BY `id` DESC LIMIT :lim",
            $params,
            $limit
        );
        $cnt = 0;
        foreach ($rows as $r) {
            $wsId = (int) $r['id'];
            $cmsCompId = !empty($r['company_id']) ? ($compMap[(int) $r['company_id']] ?? null) : null;
            $key = ($cmsCompId ?? 0) . '|' . strtolower(trim((string) $r['project_name']));
            $existingId = $existingByWsId[$wsId] ?? ($existingByKey[$key] ?? 0);
            $savedId = $this->upsertSingleProjectMirror($pdo, $cmsProjectsTbl, $r, $compMap, $ctrMap, $existingId);
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('projects', $wsId, 'cms_projects', $savedId);
                $existingByWsId[$wsId] = $savedId;
                $existingByKey[$key] = $savedId;
                $cnt++;
            }
        }
        return $cnt;
    }

    /** @param array<string, mixed> $r @param array<int, int> $compMap @param array<int, int> $ctrMap */
    private function upsertSingleProjectMirror(
        PDO $cmsPdo, string $cmsProjectsTbl, array $r, array $compMap, array $ctrMap, int $existingId
    ): ?int {
        $cmsCompId = !empty($r['company_id']) ? ($compMap[(int) $r['company_id']] ?? null) : null;
        $cmsCtrId = !empty($r['contract_id']) ? ($ctrMap[(int) $r['contract_id']] ?? null) : null;
        $wsAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $wsAccess === 1;
        if ($existingId <= 0 && (!$isActiveShared || ($cmsCompId === null && $cmsCtrId === null))) {
            return null;
        }
        return $this->persistMirrorColumns($cmsPdo, $cmsProjectsTbl, [
            'project_name' => (string) $r['project_name'], 'project_status' => (string) $r['project_status'],
            'company_id' => $cmsCompId, 'contract_id' => $cmsCtrId,
            'progress' => (float) ($r['progress'] ?? 0), 'start_date' => $r['start_date'] ?? null,
            'target_end_date' => $r['target_end_date'] ?? null,
            'special_access' => $this->resolveTargetAccess($isActiveShared, $wsAccess),
        ], $existingId);
    }

    /** @param array<string, mixed> $values */
    private function persistMirrorColumns(PDO $cmsPdo, string $table, array $values, int $existingId): int
    {
        if ($existingId > 0) {
            [$sets, $params] = [[], [':_id' => $existingId]];
            foreach ($values as $col => $val) {
                $sets[] = "`{$col}` = :{$col}";
                $params[':' . $col] = $val;
            }
            $cmsPdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :_id')->execute($params);
            return $existingId;
        }
        $cols = '`' . implode('`, `', array_keys($values)) . '`';
        $phs = ':' . implode(', :', array_keys($values));
        $params = [];
        foreach ($values as $col => $val) {
            $params[':' . $col] = $val;
        }
        $cmsPdo->prepare("INSERT INTO `{$table}` ({$cols}) VALUES ({$phs})")->execute($params);
        return (int) $cmsPdo->lastInsertId();
    }

    /** @param array<string, string> $params @return list<array<string, mixed>> */
    private function fetchSharedRows(PDO $pdo, string $sql, array $params, int $limit): array
    {
        $stmt = $pdo->prepare($sql);
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hasPair(string $wsTable, string $cmsTable): bool
    {
        return $this->repo->tableExists($wsTable) && $this->repo->tableExists($cmsTable);
    }

    private function resolveTargetAccess(bool $isActiveShared, int $wsAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }
        return $wsAccess !== 1 ? $wsAccess : 0;
    }

    /**
     * @param list<int>    $existingWsIds
     * @param list<string> $existingKeys
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildSharedOrExistingClause(array $existingWsIds, ?string $naturalCol, array $existingKeys): array
    {
        $clauses = ['(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)'];
        $params = [];
        if ($existingWsIds !== []) {
            $clauses[] = '`id` IN (' . implode(',', array_map('intval', array_slice($existingWsIds, 0, 500))) . ')';
        }
        if ($naturalCol !== null) {
            foreach (array_slice($existingKeys, 0, 300) as $idx => $key) {
                $ph = ':nk' . $idx;
                $clauses[] = "`{$naturalCol}` = {$ph}";
                $params[$ph] = $key;
            }
        }
        return ['(' . implode(' OR ', $clauses) . ')', $params];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsByNumber(
        PDO $cmsPdo, string $table, string $numCol, string $wsMod, string $cmsMod
    ): array {
        $byWsId = $this->repo->preloadIdentityMapPairs($wsMod, $cmsMod);
        $byNo = [];
        $stmt = $cmsPdo->query("SELECT `id`, `{$numCol}` FROM `{$table}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $no = trim((string) ($r[$numCol] ?? ''));
            if ($no !== '') {
                $byNo[$no] = (int) $r['id'];
            }
        }
        return [$byWsId, $byNo];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsProjects(PDO $cmsPdo, string $cmsProjectsTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('projects', 'cms_projects');
        $byKey = [];
        $stmt = $cmsPdo->query("SELECT `id`, `company_id`, `project_name` FROM `{$cmsProjectsTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $nm = strtolower(trim((string) ($r['project_name'] ?? '')));
            if ($nm !== '') {
                $byKey[((int) ($r['company_id'] ?? 0)) . '|' . $nm] = (int) $r['id'];
            }
        }
        return [$byWsId, $byKey];
    }
}
