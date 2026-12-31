<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * Read-side CQRS repository loading candidate Sales Orders (`orders`), Purchase Orders (`purchase_orders`),
 * line items, and existing cost allocations for Cost Invoice (`#72`) allocation modals.
 */
final readonly class SqlCostInvoiceOrderAllocationReadRepository
{
    public const array TARGET_SPECS = [
        'orders' => [
            'table' => 'mod_orders_records', 'line_table' => 'mod_orders_line_items',
            'number_col' => 'order_number', 'status_col' => 'order_status', 'date_col' => 'order_date',
            'party_table' => 'mod_companies_records', 'party_fk' => 'company_id',
        ],
        'purchase_orders' => [
            'table' => 'mod_purchase_orders_records', 'line_table' => 'mod_purchase_orders_line_items',
            'number_col' => 'po_number', 'status_col' => 'po_status', 'date_col' => 'order_date',
            'party_table' => 'mod_suppliers_records', 'party_fk' => 'supplier_id',
        ],
    ];

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->prefix = TierRegistry::isValidPrefix($raw) ? $raw : AppTier::workspace()->prefix();
    }

    public function prefix(): string { return $this->prefix; }

    public function resolveDefaultCurrency(): string
    {
        return DefaultCurrencyResolver::resolve($this->pdo, $this->prefix, '');
    }

    /**
     * @param list<int> $pinnedIds
     * @return list<array<string, mixed>>
     */
    public function searchCandidateOrders(
        string $targetModule,
        string $search,
        int $limit,
        array $pinnedIds = [],
    ): array {
        $spec = self::TARGET_SPECS[$targetModule] ?? null;
        $docRaw = $spec !== null ? ($this->prefix . $spec['table']) : '';
        if ($spec === null || !SqlTableSchemaHelper::tableExists($this->pdo, $docRaw)) {
            return [];
        }
        $docCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $docRaw);
        $docTbl = SqlIdentifierValidator::quote($docRaw);
        $numCol = SqlIdentifierValidator::quote($spec['number_col']);
        $stCol = SqlIdentifierValidator::quote($spec['status_col']);
        $dtExpr = match (true) {
            isset($docCols[$spec['date_col']]) => 'd.' . SqlIdentifierValidator::quote($spec['date_col']),
            isset($docCols['created_at'])      => 'DATE(d.`created_at`)',
            default                            => 'NULL',
        };
        [$partySel, $partyJoin, $partyExpr] = $this->buildPartyJoin($spec['party_table'], $spec['party_fk']);
        [$where, $params] = $this->buildCandidateWhere($numCol, $partyExpr, $search, $pinnedIds);

        $safeLimit = min(80, max(1, $limit + count($pinnedIds)));
        $sql = "SELECT d.`id`, d.{$numCol} AS `document_number`, d.`subject`, d.{$stCol} AS `document_status`, "
            . "{$dtExpr} AS `order_date`, d.`currency`, d.`exchange_rate`, d.`subtotal`, d.`grand_total`, "
            . "d.`owner`, d.`created_by`, d.`is_shared`, d.`shared_with`, d.`special_access`{$partySel} "
            . "FROM {$docTbl} d{$partyJoin} WHERE {$where} ORDER BY d.`id` DESC LIMIT {$safeLimit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return array_values($this->attachCoOwners($docRaw . '_co_owners', $byId));
    }

    /**
     * @param list<int> $recordIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchOrderLinesBatch(string $targetModule, array $recordIds): array
    {
        $spec = self::TARGET_SPECS[$targetModule] ?? null;
        $lineRaw = $spec !== null ? ($this->prefix . $spec['line_table']) : '';
        $cleanIds = array_values(array_unique(array_filter($recordIds, static fn(int $id): bool => $id > 0)));
        if ($spec === null || $cleanIds === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $lineRaw)) {
            return [];
        }
        $lineCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $lineRaw);
        $skuSel = isset($lineCols['sku']) ? '`sku`' : "'' AS `sku`";
        $lineTbl = SqlIdentifierValidator::quote($lineRaw);
        [$inSql, $params] = $this->buildInBindings($cleanIds, 'lid_');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `record_id`, `line_uuid`, `group_name`, `item_name`, {$skuSel}, `quantity`, `unit`, "
            . "`price_after_discount`, `net_amount`, `gross_amount`, `sort_order` "
            . "FROM {$lineTbl} WHERE `record_id` IN ({$inSql}) ORDER BY `record_id` ASC, `sort_order` ASC, `id` ASC"
        );
        $stmt->execute($params);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['record_id'];
            $uuid = trim((string) ($row['line_uuid'] ?? ''));
            $row['line_uuid'] = $uuid !== '' ? $uuid : ('legacy-line-' . (int) $row['id']);
            $grouped[$rid][] = $row;
        }

        return $grouped;
    }

    /**
     * @return array{
     *     headers: array<string, array<string, mixed>>,
     *     lines: array<string, list<array<string, mixed>>>
     * }
     */
    public function fetchAllocationsForCostInvoice(int $costInvoiceId): array
    {
        $hdrRaw = $this->prefix . 'rel_cost_invoice_order_allocations';
        $lnRaw = $this->prefix . 'rel_cost_invoice_line_allocations';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $hdrRaw)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $lnRaw)
        ) {
            return ['headers' => [], 'lines' => []];
        }
        $hdrTbl = SqlIdentifierValidator::quote($hdrRaw);
        $lnTbl = SqlIdentifierValidator::quote($lnRaw);

        $hStmt = $this->pdo->prepare(
            'SELECT `cost_invoice_id`, `target_module`, `target_record_id`, `allocated_net`, '
            . "`allocated_gross`, `target_currency_net`, `exchange_rate_used` FROM {$hdrTbl} "
            . 'WHERE `cost_invoice_id` = :cid'
        );
        $hStmt->execute([':cid' => $costInvoiceId]);
        $headers = [];
        foreach ($hStmt->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $headers[$h['target_module'] . ':' . (int) $h['target_record_id']] = $h;
        }

        $lStmt = $this->pdo->prepare(
            'SELECT `id`, `cost_invoice_id`, `target_module`, `target_record_id`, `target_line_id`, '
            . "`target_line_uuid`, `allocated_net`, `allocated_gross`, `target_currency_net` FROM {$lnTbl} "
            . 'WHERE `cost_invoice_id` = :cid ORDER BY `id` ASC'
        );
        $lStmt->execute([':cid' => $costInvoiceId]);
        $lines = [];
        foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $lines[$l['target_module'] . ':' . (int) $l['target_record_id']][] = $l;
        }

        return ['headers' => $headers, 'lines' => $lines];
    }

    /**
     * @param list<int> $recordIds
     * @return array<string, string>
     */
    public function fetchOtherCostAllocationsForTargets(
        string $targetModule,
        array $recordIds,
        int $excludeCostInvoiceId,
    ): array {
        $lnRaw = $this->prefix . 'rel_cost_invoice_line_allocations';
        $cleanIds = array_values(array_unique(array_filter($recordIds, static fn(int $id): bool => $id > 0)));
        if ($cleanIds === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $lnRaw)) {
            return [];
        }
        $lnTbl = SqlIdentifierValidator::quote($lnRaw);
        [$inSql, $params] = $this->buildInBindings($cleanIds, 'oid_');
        $params[':mod'] = $targetModule;
        $params[':excl'] = $excludeCostInvoiceId;
        $stmt = $this->pdo->prepare(
            "SELECT `target_record_id`, `target_line_id`, `target_line_uuid`, "
            . "COALESCE(SUM(`target_currency_net`), 0) AS `other_net` "
            . "FROM {$lnTbl} WHERE `target_module` = :mod AND `target_record_id` IN ({$inSql}) "
            . "AND `cost_invoice_id` <> :excl GROUP BY `target_record_id`, `target_line_id`, `target_line_uuid`"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rid = (int) $r['target_record_id'];
            $uuid = trim((string) ($r['target_line_uuid'] ?? ''));
            $key = $uuid !== '' ? "{$rid}:{$uuid}" : ($rid . ':id:' . (int) $r['target_line_id']);
            $out[$key] = BigDecimal::of((string) ($out[$key] ?? '0.00'))
                ->plus(BigDecimal::of((string) ($r['other_net'] ?? '0.00')))
                ->toScale(2, RoundingMode::HalfUp)
                ->__toString();
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function attachCoOwners(string $coRaw, array $rows): array
    {
        if ($rows === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $coRaw)) {
            return $rows;
        }
        $coTbl = SqlIdentifierValidator::quote($coRaw);
        [$inSql, $params] = $this->buildInBindings(array_keys($rows), 'co_');
        $stmt = $this->pdo->prepare(
            "SELECT `record_id`, `owner_type`, `user_id`, `structure_id` FROM {$coTbl} WHERE `record_id` IN ({$inSql})"
        );
        $stmt->execute($params);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $co) {
            $rid = (int) ($co['record_id'] ?? 0);
            $map[$rid][] = ($co['owner_type'] ?? 'user') === 'structure'
                ? 'structure:' . (int) ($co['structure_id'] ?? 0)
                : 'user:' . (int) ($co['user_id'] ?? 0);
        }
        foreach ($rows as $id => &$row) {
            $row['co_owners'] = $map[$id] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<int> $pinnedIds
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildCandidateWhere(string $numCol, string $partyExpr, string $search, array $pinnedIds): array
    {
        $params = [];
        $searchCond = '';
        if ($search !== '') {
            $like = SqlParameterSanitizer::likeContains($search);
            $esc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
            $params[':q_num'] = $like;
            $params[':q_sub'] = $like;
            $params[':q_pty'] = $like;
            $searchCond = "(COALESCE(d.{$numCol}, '') LIKE :q_num{$esc} "
                . "OR COALESCE(d.`subject`, '') LIKE :q_sub{$esc} OR {$partyExpr} LIKE :q_pty{$esc})";
        }
        $pinClean = array_values(array_unique(array_filter($pinnedIds, static fn(int $id): bool => $id > 0)));
        if ($pinClean !== [] && $searchCond !== '') {
            [$inSql, $pinParams] = $this->buildInBindings($pinClean, 'pin_');
            return ["d.`special_access` = 1 AND (d.`id` IN ({$inSql}) OR {$searchCond})", $params + $pinParams];
        }
        if ($searchCond !== '') {
            return ["d.`special_access` = 1 AND {$searchCond}", $params];
        }

        return ['d.`special_access` = 1', []];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function buildPartyJoin(string $partySuffix, string $fkCol): array
    {
        $partyRaw = $this->prefix . $partySuffix;
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $partyRaw)) {
            return [", '' AS `counterparty_name`", '', "''"];
        }
        $pTbl = SqlIdentifierValidator::quote($partyRaw);
        $fk = SqlIdentifierValidator::quote($fkCol);

        return [
            ", COALESCE(p.`name`, '') AS `counterparty_name`",
            " LEFT JOIN {$pTbl} p ON p.`id` = d.{$fk} AND p.`special_access` = 1",
            "COALESCE(p.`name`, '')",
        ];
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private function buildInBindings(array $ids, string $prefix): array
    {
        $ph = [];
        $params = [];
        foreach (array_values($ids) as $idx => $id) {
            $k = ':' . $prefix . $idx;
            $ph[] = $k;
            $params[$k] = $id;
        }

        return [implode(', ', $ph), $params];
    }
}
