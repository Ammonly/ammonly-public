<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Relational sub-entity extractor for On-Demand customer vault queries (`companies`,
 * `order_items`, `quote_items`, `ticket_comments`, `sold_items`, `inquiries`, and `digital_deliveries`).
 */
final readonly class SqlPersistentVaultRelationExtractor
{
    public function __construct(private PDO $pdo) {}

    /**
     * @param list<int>                  $contactIds
     * @param list<array<string, mixed>> $contactRows
     * @return list<int>
     */
    public function resolveLinkedCompanyIds(AppTier $persistentTier, array $contactIds, array $contactRows): array
    {
        $companyIds = [];
        foreach ($contactRows as $row) {
            if ((int) ($row['company_id'] ?? 0) > 0) {
                $companyIds[] = (int) $row['company_id'];
            }
            $org = trim((string) ($row['organizations'] ?? ''));
            if (preg_match('/^companies:(\d+)$/', $org, $m) === 1 && (int) $m[1] > 0) {
                $companyIds[] = (int) $m[1];
            }
        }
        $relTable = $this->resolveRelationTableName($persistentTier, 'companies_contacts');
        if ($contactIds !== [] && $relTable !== null) {
            $qRel = SqlIdentifierValidator::quote($relTable);
            $ph = implode(', ', array_fill(0, count($contactIds), '?'));
            $stmt = $this->pdo->prepare("SELECT `company_id` FROM {$qRel} WHERE `contact_id` IN ({$ph}) LIMIT 50");
            $stmt->execute($contactIds);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                if ((int) $cid > 0) {
                    $companyIds[] = (int) $cid;
                }
            }
        }

        return array_values(array_unique($companyIds));
    }

    private function resolveRelationTableName(AppTier $tier, string $baseName): ?string
    {
        foreach ([$tier->relationTable($baseName . '_records'), $tier->relationTable($baseName)] as $candidate) {
            if (SqlTableSchemaHelper::tableExists($this->pdo, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<int> $companyIds
     * @return array{
     *     projections: list<array{
     *         target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     *     }>,
     *     meta_by_id: array<int, array{vat_id: string, company_name: string}>
     * }
     */
    public function extractVerifiedCompanies(AppTier $persistentTier, array $companyIds, int $sourceActorId): array
    {
        $table = $persistentTier->moduleTable('companies');
        $cleanIds = array_values(array_unique(array_filter($companyIds, static fn(int $id): bool => $id > 0)));
        $cols = $cleanIds !== [] ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if ($cols === []) {
            return ['projections' => [], 'meta_by_id' => []];
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $ph = implode(', ', array_fill(0, count($cleanIds), '?'));
        $sa = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $stmt = $this->pdo->prepare("SELECT {$colList} FROM {$quoted} WHERE {$sa}`id` IN ({$ph}) LIMIT 20");
        $stmt->execute($cleanIds);

        [$projections, $metaById] = [[], []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $name = trim((string) ($row['company_name'] ?? ($row['name'] ?? '')));
            $vat = trim((string) ($row['vat_id'] ?? ($row['tax_identifier'] ?? '')));
            $effVat = mb_substr($vat !== '' ? $vat : ('WS-' . $cid), 0, 32);
            $metaById[$cid] = ['vat_id' => $effVat, 'company_name' => $name];
            $rec = $this->normalizeCompanyProjection($persistentTier, $cid, $row, $name, $effVat, $sourceActorId);
            $projections[] = [
                'target_module' => 'companies', 'source_module' => 'companies',
                'source_record_id' => $cid, 'record' => $rec,
            ];
        }

        return ['projections' => $projections, 'meta_by_id' => $metaById];
    }

    /** @return list<array<string, mixed>> */
    public function fetchOrderLineItems(AppTier $persistentTier, int $sourceOrderId): array
    {
        return $this->fetchDocumentLineItems($persistentTier, $sourceOrderId, 'orders_line_items', 'order_items');
    }

    /** @return list<array<string, mixed>> */
    public function fetchQuoteLineItems(AppTier $persistentTier, int $sourceQuoteId): array
    {
        return $this->fetchDocumentLineItems($persistentTier, $sourceQuoteId, 'quotes_line_items', 'quote_items');
    }

    /** @return list<array<string, mixed>> */
    private function fetchDocumentLineItems(AppTier $tier, int $srcId, string $subKey, string $modKey): array
    {
        $lineTable = $tier->moduleSubTable($subKey);
        $cols = $srcId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $lineTable) : [];
        if ($srcId > 0 && $cols === []) {
            $lineTable = $tier->moduleTable($modKey);
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $lineTable);
        }
        $fkCol = array_find(
            ['record_id', 'parent_record_id', 'order_id', 'quote_id'],
            static fn(string $c): bool => isset($cols[$c])
        );
        if ($cols === [] || $fkCol === null) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($lineTable);
        $qFk = SqlIdentifierValidator::quote($fkCol);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $stmt = $this->pdo->prepare("SELECT {$colList} FROM {$quoted} WHERE {$qFk} = :oid ORDER BY `id` ASC LIMIT 100");
        $stmt->execute([':oid' => $srcId]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $r): array => $this->normalizeOrderItemRow($tier, $r), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function fetchPublicTicketComments(AppTier $persistentTier, int $sourceTicketId): array
    {
        $commentsTable = $persistentTier->moduleTable('comments');
        $cols = $sourceTicketId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $commentsTable) : [];
        $clauses = $cols !== [] ? $this->buildTicketCommentClauses($cols) : [];
        if ($clauses === []) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($commentsTable);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $where = implode(' AND ', $clauses);
        $stmt = $this->pdo->prepare("SELECT {$colList} FROM {$quoted} WHERE {$where} ORDER BY `id` ASC LIMIT 100");
        $stmt->execute([':tid' => $sourceTicketId]);

        $comments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $content = trim((string) ($row['content'] ?? ($row['comment_body'] ?? '')));
            if ($content !== '') {
                $comments[] = [
                    'content' => $content,
                    'author_display_name' => trim((string) ($row['author_display_name'] ?? 'Support')) ?: 'Support',
                    'author_origin_type' => trim((string) ($row['author_origin_type'] ?? 'workspace_agent')),
                    'created_at' => (string) ($row['created_at'] ?? gmdate('Y-m-d H:i:s')),
                ];
            }
        }

        return $comments;
    }

    /**
     * @param list<int>          $sourceOrderIds
     * @param array<int, string> $orderNoById
     * @return list<array{
     *     target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     * }>
     */
    public function extractDigitalDeliveries(
        AppTier $persistentTier,
        string $cleanEmail,
        int $sourceActorId,
        array $sourceOrderIds,
        array $orderNoById,
        int $limit,
    ): array {
        return (new SqlPersistentVaultDigitalDeliveryExtractor($this->pdo))->extractDigitalDeliveries(
            $persistentTier,
            $cleanEmail,
            $sourceActorId,
            $sourceOrderIds,
            $orderNoById,
            $limit
        );
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function normalizeCompanyProjection(
        AppTier $persistentTier, int $companyId, array $row, string $name, string $vat, int $actorId,
    ): array {
        unset($row['id'], $row['password_hash'], $row['api_key_hash']);
        $row['company_name'] = $name !== '' ? $name : 'Verified B2B Company';
        $row['vat_id'] = $vat;
        $row['street'] ??= $row['address_street'] ?? null;
        $row['building_number'] ??= $row['address_building_number'] ?? null;
        $row['apartment_number'] ??= $row['address_apartment_number'] ?? null;
        $row['postal_code'] ??= $row['address_postal_code'] ?? null;
        $row['city'] ??= $row['address_city'] ?? null;
        if (!isset($row['country_code']) && isset($row['address_country'])) {
            $cc = (string) $row['address_country'];
            $row['country_code'] = \App\Shared\Domain\Country\IsoCountryCatalog::normalizeToCode($cc);
        }
        if (!isset($row['credit_limit_gross'])) {
            $row += $this->deriveCorporateTradeCredit($persistentTier, $companyId);
        }
        [$row['is_verified'], $row['is_shared'], $row['special_access']] = [1, 1, 1];
        $effOwner = $actorId > 1 ? $actorId : 1;
        [$row['owner'], $row['created_by'], $row['_actor_id']] = [$effOwner, $effOwner, $actorId];

        return $row;
    }

    /** @return array<string, float|int> */
    private function deriveCorporateTradeCredit(AppTier $tier, int $companyId): array
    {
        $cTbl = $tier->moduleTable('contracts');
        $cCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $cTbl);
        if (!isset($cCols['company_id'], $cCols['contract_value_net'])) {
            return [];
        }
        $qC = SqlIdentifierValidator::quote($cTbl);
        $termExpr = isset($cCols['payment_terms_days']) ? 'MAX(`payment_terms_days`)' : '30';
        $where = '`company_id` = :cid'
            . (isset($cCols['contract_status']) ? " AND `contract_status` = 'active'" : '')
            . (isset($cCols['special_access']) ? ' AND `special_access` = 1' : '');
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`contract_value_net`), 0) AS `v`, COALESCE({$termExpr}, 0) AS `t` "
            . "FROM {$qC} WHERE {$where}"
        );
        $stmt->execute([':cid' => $companyId]);
        $agg = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $limit = round((float) ($agg['v'] ?? 0.0), 2);
        return $limit <= 0.0 ? [] : [
            'credit_limit_gross' => $limit, 'credit_used_gross' => $this->sumUnpaidCompanyInvoices($tier, $companyId),
            'buyer_spend_limit_gross' => round(min(50000.0, max(10000.0, $limit * 0.1)), 2),
            'payment_term_days' => max(14, (int) ($agg['t'] ?? 30)),
        ];
    }

    private function sumUnpaidCompanyInvoices(AppTier $tier, int $companyId): float
    {
        $iTbl = $tier->moduleTable('invoices');
        $iCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $iTbl);
        if (!isset($iCols['company_id'], $iCols['remaining_amount'])) {
            return 0.0;
        }
        $qI = SqlIdentifierValidator::quote($iTbl);
        $where = '`company_id` = :cid'
            . (isset($iCols['invoice_status']) ? " AND `invoice_status` = 'accepted'" : '')
            . (isset($iCols['special_access']) ? ' AND `special_access` = 1' : '');
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN `remaining_amount` > 0 THEN `remaining_amount` ELSE 0 END), 0) "
            . "FROM {$qI} WHERE {$where}"
        );
        $stmt->execute([':cid' => $companyId]);
        return round((float) ($stmt->fetchColumn() ?: 0.0), 2);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function normalizeOrderItemRow(AppTier $tier, array $row): array
    {
        $itemType = strtolower(trim((string) ($row['item_type'] ?? 'product'))) === 'service' ? 'service' : 'product';
        $fkIdKey = $itemType === 'service' ? 'service_id' : 'product_id';
        $rawItemId = (int) ($row['item_id'] ?? ($row[$fkIdKey] ?? 0));
        $sku = trim((string) ($row['sku'] ?? ''));
        if ($sku === '' && $rawItemId > 0) {
            $sku = $this->lookupCatalogItemSku($tier, $itemType === 'service' ? 'services' : 'products', $rawItemId);
        }
        $qty = max(1, (int) round((float) ($row['quantity'] ?? 1)));
        $discUnit = (float) ($row['price_after_discount'] ?? 0.0);
        $unitNet = $discUnit > 0.0 ? $discUnit : (float) ($row['unit_price_net'] ?? ($row['unit_price'] ?? 0.0));
        $taxRate = (float) ($row['tax_rate'] ?? ($row['tax_percent'] ?? 0.0));
        $unitGross = isset($row['unit_price_gross'])
            ? (float) $row['unit_price_gross'] : round($unitNet * (1.0 + ($taxRate / 100.0)), 2);
        $rawTotal = $row['total_gross'] ?? ($row['gross_amount'] ?? ($row['line_total_gross'] ?? null));
        $totalGross = ($rawTotal !== null && (float) $rawTotal > 0.0) ? (float) $rawTotal : round($unitGross * $qty, 2);

        return [
            'item_type' => $itemType, 'sku' => $sku !== '' ? $sku : null,
            'name' => trim((string) ($row['name'] ?? ($row['item_name'] ?? 'Item'))) ?: 'Item',
            'unit_price_net' => $unitNet, 'unit_price_gross' => $unitGross, 'tax_rate' => $taxRate,
            'quantity' => $qty, 'total_gross' => $totalGross,
            'attributes_snapshot' => is_string($row['attributes_snapshot'] ?? null)
                ? $row['attributes_snapshot'] : null,
        ];
    }

    private function lookupCatalogItemSku(AppTier $tier, string $mod, int $itemId): string
    {
        $table = $tier->moduleTable($mod);
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'sku')) {
            return '';
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare("SELECT `sku` FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $itemId]);
        $val = trim((string) ($stmt->fetchColumn() ?: ''));
        $stmt->closeCursor();

        return $val;
    }

    /** @param array<string, mixed> $cols @return list<string> */
    private function buildTicketCommentClauses(array $cols): array
    {
        $fkSql = match (true) {
            isset($cols['ticket_id']) => '`ticket_id` = :tid',
            isset($cols['target_record_id'], $cols['target_module'])
                => "`target_module` = 'tickets' AND `target_record_id` = :tid",
            isset($cols['record_id'], $cols['target_module']) => "`target_module` = 'tickets' AND `record_id` = :tid",
            default => '',
        };
        if ($fkSql === '') {
            return [];
        }
        $clauses = [$fkSql];
        isset($cols['special_access']) && ($clauses[] = '`special_access` = 1');
        isset($cols['is_internal']) && ($clauses[] = '(`is_internal` = 0 OR `is_internal` IS NULL)');
        isset($cols['is_private']) && ($clauses[] = '(`is_private` = 0 OR `is_private` IS NULL)');
        if (isset($cols['visibility'])) {
            $clauses[] = "(`visibility` IS NULL OR LOWER(TRIM(`visibility`)) NOT IN ('private', 'internal'))";
        }

        return $clauses;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public function normalizeInquiryProjection(
        AppTier $persistentTier, array $row, int $srcId, int $sourceProductId, int $sourceActorId, string $email,
    ): array {
        $fn = trim((string) ($row['requester_first_name'] ?? ''));
        $ln = trim((string) ($row['requester_last_name'] ?? ''));
        $fullName = trim($fn . ' ' . $ln);
        $rawSt = strtolower(trim((string) ($row['inquiry_status'] ?? 'open')));
        $mappedSt = match (true) {
            in_array($rawSt, ['answered', 'resolved'], true) => 'answered',
            $rawSt === 'closed' => 'closed',
            default => 'open',
        };
        unset($row['product_id']);
        $sku = $sourceProductId > 0 ? $this->lookupCatalogItemSku($persistentTier, 'products', $sourceProductId) : '';
        $row['customer_id'] = $sourceActorId;
        $row['customer_email'] = $email;
        $row['customer_first_name'] = $fn !== '' ? $fn : null;
        $row['customer_last_name'] = $ln !== '' ? $ln : null;
        $row['customer_name'] = $fullName !== '' ? $fullName : $email;
        $row['customer_phone'] = $row['requester_phone'] ?? null;
        $row['source'] = trim((string) ($row['inquiry_source'] ?? 'cms_pdp')) ?: 'cms_pdp';
        $row['status'] = $mappedSt;
        $row['last_message_at'] = substr((string) ($row['updated_at'] ?? gmdate('Y-m-d H:i:s')), 0, 19);
        $row['_product_sku'] = $sku !== '' ? $sku : null;
        $row['_messages'] = $this->resolveInquiryThreadMessages($persistentTier, $srcId, $row);

        return $row;
    }

    /** @param array<string, mixed> $row @return list<array<string, mixed>> */
    private function resolveInquiryThreadMessages(AppTier $persistentTier, int $srcId, array $row): array
    {
        $messages = (new SqlPersistentShareGrantRepository($this->pdo))
            ->fetchPublicInquiryMessages($persistentTier, $srcId);
        $question = trim((string) ($row['question_body'] ?? ''));
        if ($messages !== [] || $question === '') {
            return $messages;
        }
        $messages[] = [
            'id' => 0, 'sender_type' => 'customer', 'sender_name' => (string) ($row['customer_name'] ?? ''),
            'message' => $question, 'created_at' => (string) ($row['created_at'] ?? ''),
        ];
        $answer = trim((string) ($row['public_answer'] ?? ''));
        if ($answer !== '') {
            $messages[] = [
                'id' => 0, 'sender_type' => 'agent', 'sender_name' => 'Support',
                'message' => $answer, 'created_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }

        return $messages;
    }
}
