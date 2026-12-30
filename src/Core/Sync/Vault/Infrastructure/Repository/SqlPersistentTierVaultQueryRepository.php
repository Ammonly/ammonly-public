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
 * Scoped Customer Data Extractor on `Persistent` Tiers (`POST /api/v1/system/vault/query`).
 */
final readonly class SqlPersistentTierVaultQueryRepository
{
    private SqlPersistentVaultRelationExtractor $relationExtractor;

    public function __construct(
        private PDO $pdo,
        ?SqlPersistentVaultRelationExtractor $relationExtractor = null,
    ) {
        $this->relationExtractor = $relationExtractor ?? new SqlPersistentVaultRelationExtractor($this->pdo);
    }

    /**
     * @param list<string> $requestedModules
     * @return list<array{
     *     target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     * }>
     */
    public function extractCustomerScopedProjections(
        AppTier $persistentTier,
        string $actorEmail,
        int $sourceActorId,
        int $perModuleLimit = 25,
        array $requestedModules = [],
        int $offset = 0,
    ): array {
        $cleanEmail = strtolower(trim($actorEmail));
        if ($cleanEmail === '') {
            return [];
        }
        $cap = max(1, min(50, $perModuleLimit));
        $safeOffset = max(0, min(10000, $offset));
        $identity = $this->resolvePersistentContactAndCompanyIds($persistentTier, $cleanEmail);
        $filter = $requestedModules !== []
            ? array_flip(array_map(static fn(string $m): string => strtolower(trim($m)), $requestedModules))
            : null;
        $companyPack = $this->relationExtractor->extractVerifiedCompanies(
            $persistentTier, $identity['company_ids'], $sourceActorId
        );
        $projections = ($safeOffset === 0 && self::matchesFilter($filter, ['companies', 'cms_companies']))
            ? $companyPack['projections'] : [];
        [$moduleProjections, $sourceOrderIds, $orderNoById] = $this->collectScopedModuleProjections([
            'tier' => $persistentTier, 'email' => $cleanEmail, 'actor_id' => $sourceActorId,
            'identity' => $identity, 'filter' => $filter, 'company_meta' => $companyPack['meta_by_id'],
            'cap' => $cap, 'offset' => $safeOffset,
        ]);
        $projections = array_merge($projections, $moduleProjections);
        $digitalAliases = ['digital_deliveries', 'cms_digital_deliveries', 'digitals'];
        if ($safeOffset === 0 && self::matchesFilter($filter, $digitalAliases)) {
            $projections = array_merge(
                $projections,
                $this->relationExtractor->extractDigitalDeliveries(
                    $persistentTier, $cleanEmail, $sourceActorId, $sourceOrderIds, $orderNoById, $cap
                )
            );
        }

        return $projections;
    }

    /** @param array<string, int>|null $filter @param list<string> $candidates */
    private static function matchesFilter(?array $filter, array $candidates): bool
    {
        if ($filter === null) {
            return true;
        }
        foreach ($candidates as $slug) {
            if (isset($filter[$slug])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{0: list<array<string, mixed>>, 1: list<int>, 2: array<int, string>}
     */
    private function collectScopedModuleProjections(array $scope): array
    {
        [$projections, $sourceOrderIds, $orderNoById, $contractNoById, $soldNoById] = [[], [], [], [], []];
        $specs = [
            ['orders', ['contact_email', 'email']], ['quotes', ['contact_email', 'email']],
            ['invoices', ['buyer_email', 'contact_email', 'email']], ['contracts', ['contact_email', 'email']],
            ['projects', ['contact_email', 'email']], ['sold_items', ['contact_email', 'email']],
            ['tickets', ['requester_email', 'contact_email', 'email']], ['inquiries', ['requester_email', 'email']],
            ['newsletter', ['email']],
        ];
        foreach ($specs as [$mod, $emailCols]) {
            if (!self::matchesFilter($scope['filter'], [$mod, 'cms_' . $mod])) {
                continue;
            }
            $rows = $this->fetchScopedModuleRows(
                $scope['tier'], $mod, $scope['email'], $scope['identity'], $emailCols, $scope['cap'], $scope['offset']
            );
            foreach ($rows as $row) {
                $srcId = (int) ($row['id'] ?? 0);
                if ($srcId <= 0) {
                    continue;
                }
                if ($mod === 'orders') {
                    $sourceOrderIds[] = $srcId;
                    $orderNoById[$srcId] = trim((string) ($row['order_number'] ?? ''));
                } elseif ($mod === 'contracts') {
                    $contractNoById[$srcId] = trim((string) ($row['contract_no'] ?? ''));
                } elseif ($mod === 'sold_items') {
                    $soldNoById[$srcId] = trim((string) ($row['sold_item_no'] ?? ''));
                }
                $correlations = [
                    'companies' => $scope['company_meta'], 'orders' => $orderNoById,
                    'contracts' => $contractNoById, 'sold_items' => $soldNoById,
                ];
                $projections[] = [
                    'target_module' => $mod, 'source_module' => $mod, 'source_record_id' => $srcId,
                    'record' => $this->normalizeProjectedRecord(
                        $scope['tier'], $mod, $row, $scope['actor_id'], $scope['email'], $correlations
                    ),
                ];
            }
        }
        return [$projections, $sourceOrderIds, $orderNoById];
    }

    /** @return array{contact_ids: list<int>, company_ids: list<int>} */
    private function resolvePersistentContactAndCompanyIds(AppTier $tier, string $email): array
    {
        $contactsTable = $tier->moduleTable('contacts');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        if (!isset($cols['email'])) {
            return ['contact_ids' => [], 'company_ids' => []];
        }
        $quoted = SqlIdentifierValidator::quote($contactsTable);
        $compSelect = (isset($cols['company_id']) ? ', `company_id`' : '')
            . (isset($cols['organizations']) ? ', `organizations`' : '');
        $stmt = $this->pdo->prepare(
            "SELECT `id`{$compSelect} FROM {$quoted} WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 20"
        );
        $stmt->execute([':em' => $email]);
        $contactRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $contactIds = [];
        foreach ($contactRows as $row) {
            if ((int) ($row['id'] ?? 0) > 0) {
                $contactIds[] = (int) $row['id'];
            }
        }
        $uniqueContacts = array_values(array_unique($contactIds));
        return [
            'contact_ids' => $uniqueContacts,
            'company_ids' => $this->relationExtractor->resolveLinkedCompanyIds($tier, $uniqueContacts, $contactRows),
        ];
    }

    /**
     * @param array{contact_ids: list<int>, company_ids: list<int>} $identity
     * @param list<string>                                          $emailCols
     * @return list<array<string, mixed>>
     */
    private function fetchScopedModuleRows(
        AppTier $tier, string $module, string $email, array $identity, array $emailCols, int $limit, int $offset = 0,
    ): array {
        $table = $module === 'newsletter' ? $tier->moduleTable('form_submissions') : $tier->moduleTable($module);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        [$predicates, $params] = $cols !== []
            ? $this->buildOwnershipPredicates($tier, $cols, $email, $identity, $emailCols, $module) : [[], []];
        if ($predicates === []) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $whereSa = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $whereExtra = match (true) {
            $module === 'newsletter' && isset($cols['form_type']) => "`form_type` = 'newsletter' AND ",
            $module === 'sold_items' && isset($cols['item_type'])
                => "COALESCE(`item_type`, 'product') <> 'digital' AND ",
            default => '',
        };
        $orClause = implode(' OR ', $predicates);
        $orderSql = ($module === 'newsletter' && isset($cols['occurred_at']))
            ? '`occurred_at` DESC, `id` DESC' : '`id` DESC';
        $fetchLim = $module === 'newsletter' ? max(100, $limit) : $limit;
        $offsetSql = ($offset > 0 && $module !== 'newsletter') ? ' OFFSET ' . max(0, $offset) : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quoted} WHERE {$whereSa}{$whereExtra}({$orClause}) "
            . "ORDER BY {$orderSql} LIMIT {$fetchLim}{$offsetSql}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $module === 'newsletter' ? $this->deduplicateLatestNewsletterEvents($rows, $limit) : $rows;
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private function deduplicateLatestNewsletterEvents(array $rows, int $limit): array
    {
        $latestByCampaign = [];
        foreach ($rows as $row) {
            $status = (string) ($row['newsletter_status'] ?? ($row['submission_status'] ?? ''));
            $cmp = mb_strtolower(trim((string) ($row['campaign_public_name'] ?? '')), 'UTF-8');
            if ($status !== 'error' && $cmp !== '' && !isset($latestByCampaign[$cmp])) {
                $latestByCampaign[$cmp] = $row;
                if (count($latestByCampaign) >= $limit) {
                    break;
                }
            }
        }
        return array_values($latestByCampaign);
    }

    /**
     * @param array<string, mixed>                                  $cols
     * @param array{contact_ids: list<int>, company_ids: list<int>} $identity
     * @param list<string>                                          $emailCols
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function buildOwnershipPredicates(
        AppTier $tier, array $cols, string $email, array $identity, array $emailCols, string $module = '',
    ): array {
        [$predicates, $params] = [[], []];
        foreach ($emailCols as $emCol) {
            if (isset($cols[$emCol])) {
                $predicates[] = 'LOWER(' . SqlIdentifierValidator::quote($emCol) . ') = ?';
                $params[] = $email;
            }
        }
        if (isset($cols['contact_id']) && $identity['contact_ids'] !== []) {
            $ph = implode(', ', array_fill(0, count($identity['contact_ids']), '?'));
            $predicates[] = "`contact_id` IN ({$ph})";
            $params = array_merge($params, $identity['contact_ids']);
        } elseif ($module === 'tickets' && $identity['contact_ids'] !== [] && isset($cols['id'])) {
            $this->appendTicketContactsRelationPredicate($tier, $identity['contact_ids'], $predicates, $params);
        }
        if (isset($cols['company_id']) && $identity['company_ids'] !== []) {
            $ph = implode(', ', array_fill(0, count($identity['company_ids']), '?'));
            $predicates[] = "`company_id` IN ({$ph})";
            $params = array_merge($params, $identity['company_ids']);
        }
        if ($module === 'invoices' && isset($cols['invoice_status'])) {
            return $predicates === []
                ? [[], []]
                : [["`invoice_status` = 'accepted' AND (" . implode(' OR ', $predicates) . ')'], $params];
        }
        return [$predicates, $params];
    }

    /**
     * @param list<int>    $contactIds
     * @param list<string> $predicates
     * @param list<mixed>  $params
     */
    private function appendTicketContactsRelationPredicate(
        AppTier $tier, array $contactIds, array &$predicates, array &$params,
    ): void {
        $relTable = SqlTableSchemaHelper::tableExists($this->pdo, $tier->relationTable('tickets_contacts_records'))
            ? $tier->relationTable('tickets_contacts_records')
            : $tier->relationTable('tickets_contacts');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $relTable)) {
            return;
        }
        $qRel = SqlIdentifierValidator::quote($relTable);
        $ph = implode(', ', array_fill(0, count($contactIds), '?'));
        $predicates[] = "`id` IN (SELECT `ticket_id` FROM {$qRel} WHERE `contact_id` IN ({$ph}))";
        $params = array_merge($params, $contactIds);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $correlations
     * @return array<string, mixed>
     */
    private function normalizeProjectedRecord(
        AppTier $persistentTier,
        string $module,
        array $row,
        int $sourceActorId,
        string $email,
        array $correlations = [],
    ): array {
        $srcId = (int) ($row['id'] ?? 0);
        $sourceProdId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
        $row = $this->stripAndCorrelateForeignKeys($row, $correlations);
        if (isset($row['currency']) && trim((string) $row['currency']) === '') {
            unset($row['currency']);
        }
        $row = $this->applyModuleSpecificNormalization(
            $persistentTier, $module, $row, $srcId, $sourceProdId, $sourceActorId, $email
        );
        $row['user_id'] = $sourceActorId;
        $row['customer_user_id'] = $sourceActorId;
        $row['contact_email'] ??= $email;
        $row['owner'] = $sourceActorId > 1 ? $sourceActorId : 1;
        $row['created_by'] = $sourceActorId > 1 ? $sourceActorId : 1;

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $correlations
     * @return array<string, mixed>
     */
    private function stripAndCorrelateForeignKeys(array $row, array $correlations): array
    {
        $srcCompId = (int) ($row['company_id'] ?? 0);
        $srcOrdId = (int) ($row['order_id'] ?? 0);
        $srcCtrId = (int) ($row['contract_id'] ?? 0);
        $srcSoldId = (int) ($row['sold_item_id'] ?? 0);
        unset(
            $row['id'], $row['contact_id'], $row['company_id'], $row['order_id'],
            $row['contract_id'], $row['sold_item_id'], $row['password_hash'], $row['api_key_hash'], $row['mfa_secret']
        );
        if ($srcCompId > 0 && isset($correlations['companies'][$srcCompId])) {
            $row['_company_vat_id'] = $correlations['companies'][$srcCompId]['vat_id'];
            $row['_company_name'] = $correlations['companies'][$srcCompId]['company_name'];
        }
        if ($srcOrdId > 0 && !empty($correlations['orders'][$srcOrdId])) {
            $row['_order_number'] = $correlations['orders'][$srcOrdId];
        }
        if ($srcCtrId > 0 && !empty($correlations['contracts'][$srcCtrId])) {
            $row['_contract_no'] = $correlations['contracts'][$srcCtrId];
        }
        if ($srcSoldId > 0 && !empty($correlations['sold_items'][$srcSoldId])) {
            $row['_sold_item_no'] = $correlations['sold_items'][$srcSoldId];
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function applyModuleSpecificNormalization(
        AppTier $tier, string $module, array $row, int $srcId, int $srcProdId, int $actorId, string $email,
    ): array {
        if ($module === 'orders') {
            $row = $this->normalizeProjectedOrderFields($row);
            $row['_order_items'] = $this->relationExtractor->fetchOrderLineItems($tier, $srcId);
        } elseif ($module === 'quotes' && empty($row['items_json'])) {
            $qItems = $this->relationExtractor->fetchQuoteLineItems($tier, $srcId);
            if ($qItems !== []) {
                $row['items_json'] = json_encode($qItems, JSON_UNESCAPED_UNICODE) ?: '[]';
            }
        } elseif ($module === 'tickets') {
            $row['customer_id'] = $actorId;
            $row['requester_email'] ??= $email;
            $row['is_shared'] = 1;
            $row['_ticket_comments'] = $this->relationExtractor->fetchPublicTicketComments($tier, $srcId);
        } elseif ($module === 'inquiries') {
            $row = $this->relationExtractor->normalizeInquiryProjection(
                $tier, $row, $srcId, $srcProdId, $actorId, $email
            );
        } elseif ($module === 'newsletter') {
            $row['form_key'] ??= 'newsletter';
            $row['form_type'] ??= 'newsletter';
            $row['submission_status'] ??= $row['newsletter_status'] ?? 'subscribed';
            $row['newsletter_status'] ??= $row['submission_status'];
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function normalizeProjectedOrderFields(array $row): array
    {
        $rawStage = strtolower(trim((string) ($row['order_status'] ?? ($row['status'] ?? 'confirmed'))));
        $allowedOrderStatuses = ['new', 'confirmed', 'paid', 'processing', 'shipped', 'delivered', 'cancelled'];
        $row['status'] = in_array($rawStage, $allowedOrderStatuses, true) ? $rawStage : 'confirmed';
        $rawPay = strtolower(trim((string) ($row['payment_status'] ?? 'pending')));
        $row['payment_status'] = in_array($rawPay, ['pending', 'paid', 'failed', 'refunded'], true)
            ? $rawPay : 'pending';
        $row['total_net'] ??= $row['subtotal'] ?? 0.0;
        $row['total_tax'] ??= $row['tax_total'] ?? 0.0;
        $row['total_gross'] ??= $row['grand_total'] ?? 0.0;
        $row['paid_amount_gross'] ??= $row['paid_amount'] ?? 0.0;
        $row['billing_address'] ??= $row['buyer_snapshot_json'] ?? '{}';
        $row['shipping_address'] ??= $row['recipient_snapshot_json'] ?? '{}';

        return $row;
    }
}
