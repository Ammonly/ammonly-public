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
 * Projects shared CRM commercial & knowledge read models (`#66 Quotes`, `#51 Contracts`,
 * `#75 Projects`, `#101 KnowledgeBase`) into Tier 4 `s_*` storefront mirror tables with
 * strict `is_shared = 1` enforcement, unshare revocation, and batch mirror preloading.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopErpMirrorReadProjector
{
    private const array PRIVATE_KB_SCOPES = ['internal', 'internal_crm', 'private'];

    private SqlShopAftersalesAndAssetProjector $aftersalesProjector;
    private SqlShopCompanyAndInvoiceProjector $companyInvoiceProjector;
    private SqlShopQuoteMirrorProjector $quoteProjector;

    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo,
        ?SqlShopAftersalesAndAssetProjector $aftersalesProjector = null,
        ?SqlShopCompanyAndInvoiceProjector $companyInvoiceProjector = null,
        ?SqlShopQuoteMirrorProjector $quoteProjector = null
    ) {
        $this->aftersalesProjector = $aftersalesProjector ?? new SqlShopAftersalesAndAssetProjector($repo);
        $this->companyInvoiceProjector = $companyInvoiceProjector ?? new SqlShopCompanyAndInvoiceProjector($repo);
        $this->quoteProjector = $quoteProjector ?? new SqlShopQuoteMirrorProjector($repo);
    }

    public function projectCrmCompaniesAndContactsToShop(int $limit = 100): int
    {
        return $this->companyInvoiceProjector->projectCrmCompaniesAndContactsToShop($limit);
    }

    public function projectCrmInvoicesToShop(int $limit = 100): int
    {
        return $this->companyInvoiceProjector->projectCrmInvoicesToShop($limit);
    }

    public function projectCrmQuotesToShop(int $limit = 100): int
    {
        return $this->quoteProjector->projectCrmQuotesToShop($limit);
    }

    public function projectCrmContractsAndProjectsToShop(int $limit = 100): int
    {
        return SyncExecutionContext::runSuppressed(function () use ($limit): int {
            $compMap = $this->preloadShopCatalogByCrmId(AppTier::shop()->moduleTable('companies'), 'crm_company_id');

            return $this->syncContracts($compMap, $limit) + $this->syncProjects($compMap, $limit);
        });
    }

    public function projectSoldItemsAndDigitalsToShop(int $limit = 100): int
    {
        return $this->aftersalesProjector->projectSoldItemsAndDigitalsToShop($limit);
    }

    public function projectRmaTicketsAndCommentsToShop(int $limit = 100): int
    {
        return $this->aftersalesProjector->projectRmaTicketsAndCommentsToShop($limit);
    }

    public function projectKnowledgeBaseToShop(int $limit = 100): int
    {
        $crmKnowledgeBaseTable = AppTier::crm()->moduleTable('knowledge_base');
        $shopKbArticlesTable = AppTier::shop()->moduleTable('kb_articles');
        if (!$this->hasPair($crmKnowledgeBaseTable, $shopKbArticlesTable)) {
            return 0;
        }

        return SyncExecutionContext::runSuppressed(fn(): int => $this->syncKnowledgeBaseBatch($limit));
    }

    private function syncKnowledgeBaseBatch(int $limit): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        $kbCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('knowledge_base'));
        if (!isset($kbCols['is_shared'])) {
            return 0;
        }

        $prodMap = $this->preloadShopCatalogByCrmId(AppTier::shop()->moduleTable('products'), 'crm_product_id');
        $srvMap = $this->preloadShopCatalogByCrmId(AppTier::shop()->moduleTable('services'), 'crm_service_id');
        $existingKb = $this->preloadShopCatalogByCrmId(AppTier::shop()->moduleTable('kb_articles'), 'crm_article_id');
        $visCol = isset($kbCols['visibility_scope'])
            ? ', `visibility_scope`'
            : ", 'public_helpdesk' AS `visibility_scope`";
        $activeCol = isset($kbCols['is_active']) ? '`is_active`' : '1 AS `is_active`';
        $where = $this->buildSharedOrExistingWhere(array_keys($existingKb));

        $stmt = $crmPdo->prepare(
            'SELECT `id`, `article_no`, `title`, `summary`, `solution_content`, `product_id`, '
            . "`service_id`, `language_code`, {$activeCol}, `article_status`, `is_shared`, `special_access`{$visCol} "
            . "FROM `{$crmPrefix}mod_knowledge_base_records` WHERE {$where} ORDER BY `id` DESC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id'];
            if ($this->upsertSingleKbArticleMirror($shopPdo, $r, $prodMap, $srvMap, isset($existingKb[$id]))) {
                $existingKb[$id] = 1;
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, int>      $prodMap
     * @param array<int, int>      $srvMap
     */
    private function upsertSingleKbArticleMirror(
        PDO $shopPdo,
        array $r,
        array $prodMap,
        array $srvMap,
        bool $exists
    ): bool {
        $shopPrefix = AppTier::shop()->prefix();
        $crmId = (int) $r['id'];
        $visScope = strtolower(trim((string) ($r['visibility_scope'] ?? 'public_helpdesk')));
        $isPublicScope = !in_array($visScope, self::PRIVATE_KB_SCOPES, true);
        $active = (int) ($r['is_shared'] ?? 0) === 1
            && $isPublicScope
            && (int) ($r['is_active'] ?? 1) === 1
            && (string) ($r['article_status'] ?? 'published') === 'published'
            && (int) ($r['special_access'] ?? 1) === 1;
        if (!$exists && !$active) {
            return false;
        }

        $crmPid = !empty($r['product_id']) ? (int) $r['product_id'] : null;
        $crmSid = !empty($r['service_id']) ? (int) $r['service_id'] : null;
        $params = [
            ':c' => $crmId, ':ano' => (string) $r['article_no'], ':ttl' => (string) $r['title'],
            ':sum' => $r['summary'] ?? null, ':htm' => $r['solution_content'] ?? null,
            ':spid' => $crmPid !== null ? ($prodMap[$crmPid] ?? null) : null, ':cpid' => $crmPid,
            ':sid' => $crmSid !== null ? ($srvMap[$crmSid] ?? null) : null,
            ':lng' => (string) ($r['language_code'] ?? '*'), ':sa' => $active ? 1 : 0,
        ];
        $sql = $exists
            ? "UPDATE `{$shopPrefix}mod_kb_articles_records` SET `article_no` = :ano, `title` = :ttl, `summary` = "
                . ":sum, "
            . '`content_html` = :htm, `product_id` = :spid, `crm_product_id` = :cpid, `service_id` = :sid, '
            . '`language_code` = :lng, `special_access` = :sa WHERE `crm_article_id` = :c'
            : "INSERT INTO `{$shopPrefix}mod_kb_articles_records` (`crm_article_id`, `article_no`, `title`, `summary`, "
            . '`content_html`, `product_id`, `crm_product_id`, `service_id`, `language_code`, `special_access`) '
            . 'VALUES (:c, :ano, :ttl, :sum, :htm, :spid, :cpid, :sid, :lng, :sa)';
        $shopPdo->prepare($sql)->execute($params);

        return true;
    }

    /** @param array<int, int> $compMap */
    private function syncContracts(array $compMap, int $limit): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $shopContractsTable = AppTier::shop()->moduleTable('contracts');
        if (!$this->hasPair(AppTier::crm()->moduleTable('contracts'), AppTier::shop()->moduleTable('contracts'))) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $cCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('contracts'));
        if (!isset($cCols['is_shared'])) {
            return 0;
        }
        $existingContracts = $this->preloadShopCatalogByCrmId($shopContractsTable, 'crm_contract_id');
        $where = $this->buildSharedOrExistingWhere(array_keys($existingContracts));
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `contract_no`, `contract_name`, `contract_type`, `sla_level`, `contract_status`, '
            . '`company_id`, `contract_value_net`, `currency`, `payment_terms_days`, `included_hours`, '
            . '`used_hours_current_cycle`, `remaining_hours_current_cycle`, `start_date`, `end_date`, '
            . "`is_shared`, `special_access` FROM `{$crmPrefix}mod_contracts_records` WHERE {$where} "
            . 'ORDER BY `id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $shopPdo = $pool->shop();
        $cnt = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id'];
            if ($this->upsertSingleContractMirror($shopPdo, $r, $compMap, isset($existingContracts[$id]))) {
                $existingContracts[$id] = 1;
                $cnt++;
            }
        }

        return $cnt;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, int>      $compMap
     */
    private function upsertSingleContractMirror(PDO $shopPdo, array $r, array $compMap, bool $exists): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cid = (int) $r['id'];
        $ccmp = (int) $r['company_id'];
        $shopCompId = $compMap[$ccmp] ?? null;
        $crmAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $crmAccess === 1;
        if (!$exists && (!$isActiveShared || $shopCompId === null)) {
            return false;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $crmAccess);
        $params = [
            ':c' => $cid, ':no' => (string) $r['contract_no'], ':nm' => (string) $r['contract_name'],
            ':tp' => (string) ($r['contract_type'] ?? 'sla_support'), ':sla' => (string) ($r['sla_level'] ?? 'std'),
            ':st' => (string) ($r['contract_status'] ?? 'active'), ':sc' => $shopCompId, ':cc' => $ccmp,
            ':vn' => $r['contract_value_net'] ?? null, ':cur' => (string) ($r['currency'] ?? 'EUR'),
            ':pt' => (int) ($r['payment_terms_days'] ?? 14), ':ih' => (float) ($r['included_hours'] ?? 0),
            ':uh' => (float) ($r['used_hours_current_cycle'] ?? 0),
            ':rh' => (float) ($r['remaining_hours_current_cycle'] ?? 0),
            ':sd' => $r['start_date'] ?? null, ':ed' => $r['end_date'] ?? null, ':sa' => $targetAccess,
        ];
        $sql = $exists
            ? "UPDATE `{$shopPrefix}mod_contracts_records` SET `contract_no` = :no, `contract_name` = :nm, "
            . '`contract_type` = :tp, `sla_level` = :sla, `contract_status` = :st, `company_id` = :sc, '
            . '`crm_company_id` = :cc, `contract_value_net` = :vn, `currency` = :cur, `payment_terms_days` = :pt, '
            . '`included_hours` = :ih, `used_hours_current_cycle` = :uh, `remaining_hours_current_cycle` = :rh, '
            . '`start_date` = :sd, `end_date` = :ed, `special_access` = :sa WHERE `crm_contract_id` = :c'
            : "INSERT INTO `{$shopPrefix}mod_contracts_records` (`crm_contract_id`, `contract_no`, `contract_name`, "
            . '`contract_type`, `sla_level`, `contract_status`, `company_id`, `crm_company_id`, '
            . '`contract_value_net`, `currency`, `payment_terms_days`, `included_hours`, '
            . '`used_hours_current_cycle`, `remaining_hours_current_cycle`, `start_date`, `end_date`, '
            . '`special_access`) VALUES (:c, :no, :nm, :tp, :sla, :st, :sc, :cc, :vn, :cur, :pt, :ih, :uh, :rh, '
            . ':sd, :ed, :sa)';
        $shopPdo->prepare($sql)->execute($params);

        return true;
    }

    /** @param array<int, int> $compMap */
    private function syncProjects(array $compMap, int $limit): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $shopProjectsTable = AppTier::shop()->moduleTable('projects');
        if (!$this->hasPair(AppTier::crm()->moduleTable('projects'), AppTier::shop()->moduleTable('projects'))) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $pCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('projects'));
        if (!isset($pCols['is_shared'])) {
            return 0;
        }
        $ctrMap = $this->preloadShopCatalogByCrmId(AppTier::shop()->moduleTable('contracts'), 'crm_contract_id');
        $existingProjects = $this->preloadShopCatalogByCrmId($shopProjectsTable, 'crm_project_id');
        $where = $this->buildSharedOrExistingWhere(array_keys($existingProjects));
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `project_name`, `project_status`, `company_id`, `contract_id`, `progress`, '
            . "`start_date`, `target_end_date`, `is_shared`, `special_access` FROM `{$crmPrefix}mod_projects_records` "
            . "WHERE {$where} ORDER BY `id` DESC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $cnt = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id'];
            if (
                $this->upsertSingleProjectMirror(
                    $pool->shop(),
                    $r,
                    $compMap,
                    $ctrMap,
                    isset($existingProjects[$id])
                )
            ) {
                $existingProjects[$id] = 1;
                $cnt++;
            }
        }

        return $cnt;
    }

    private function hasPair(string $crmTable, string $shopTable): bool
    {
        return $this->repo->tableExists($crmTable) && $this->repo->tableExists($shopTable);
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, int>      $compMap
     * @param array<int, int>      $ctrMap
     */
    private function upsertSingleProjectMirror(
        PDO $shopPdo,
        array $r,
        array $compMap,
        array $ctrMap,
        bool $exists
    ): bool {
        $shopPrefix = AppTier::shop()->prefix();
        $pid = (int) $r['id'];
        $ccmp = !empty($r['company_id']) ? (int) $r['company_id'] : null;
        $cctr = !empty($r['contract_id']) ? (int) $r['contract_id'] : null;
        $shopCompId = $ccmp !== null ? ($compMap[$ccmp] ?? null) : null;
        $shopCtrId = $cctr !== null ? ($ctrMap[$cctr] ?? null) : null;
        $crmAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $crmAccess === 1;
        if (!$exists && (!$isActiveShared || ($shopCompId === null && $shopCtrId === null))) {
            return false;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $crmAccess);
        $params = [
            ':p' => $pid, ':nm' => (string) $r['project_name'], ':st' => (string) $r['project_status'],
            ':sc' => $shopCompId, ':cc' => $ccmp, ':sctr' => $shopCtrId, ':cctr' => $cctr,
            ':prg' => (float) ($r['progress'] ?? 0), ':sd' => $r['start_date'] ?? null,
            ':ed' => $r['target_end_date'] ?? null, ':sa' => $targetAccess,
        ];
        $sql = $exists
            ? "UPDATE `{$shopPrefix}mod_projects_records` SET `project_name` = :nm, `project_status` = :st, "
                . "`company_id` = :sc, "
            . '`crm_company_id` = :cc, `contract_id` = :sctr, `crm_contract_id` = :cctr, `progress` = :prg, '
            . '`start_date` = :sd, `target_end_date` = :ed, `special_access` = :sa WHERE `crm_project_id` = :p'
            : "INSERT INTO `{$shopPrefix}mod_projects_records` (`crm_contract_id`, `crm_project_id`, `project_name`, "
            . '`project_status`, `company_id`, `crm_company_id`, `contract_id`, `progress`, `start_date`, '
            . '`target_end_date`, `special_access`) VALUES (:cctr, :p, :nm, :st, :sc, :cc, :sctr, :prg, :sd, :ed, :sa)';
        $shopPdo->prepare($sql)->execute($params);

        return true;
    }

    private function resolveTargetAccess(bool $isActiveShared, int $crmAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $crmAccess !== 1 ? $crmAccess : 0;
    }

    /** @param list<int> $existingCrmIds */
    private function buildSharedOrExistingWhere(array $existingCrmIds): string
    {
        $base = '(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)';
        if ($existingCrmIds === []) {
            return $base;
        }
        $idsSql = implode(',', array_map('intval', array_slice($existingCrmIds, 0, 500)));

        return "({$base} OR `id` IN ({$idsSql}))";
    }

    /** @return array<int, int> */
    private function preloadShopCatalogByCrmId(string $table, string $crmCol): array
    {
        if (!$this->repo->tableExists($table)) {
            return [];
        }
        $map = [];
        $stmt = $this->repo->getPool()->shop()->query(
            "SELECT `id`, `{$crmCol}` FROM `{$table}` WHERE `{$crmCol}` IS NOT NULL"
        );
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r[$crmCol]] = (int) $r['id'];
        }

        return $map;
    }
}
