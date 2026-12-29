<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Scoped Customer Data Extractor on `Persistent` Tiers (`POST /api/v1/system/vault/query`).
 *
 * Extracts ONLY active (`special_access = 1`) business records belonging to a single verified
 * customer principal (`actorEmail`) and formats them for On-Demand ephemeral projection.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlPersistentTierVaultQueryRepository
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * Queries all active customer-scoped projections on `$persistentTier` for `$actorEmail`.
     *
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
    ): array {
        $cleanEmail = strtolower(trim($actorEmail));
        if ($cleanEmail === '') {
            return [];
        }
        $cap = max(1, min(50, $perModuleLimit));
        $identity = $this->resolvePersistentContactAndCompanyIds($persistentTier, $cleanEmail);
        $filter = $requestedModules !== []
            ? array_flip(array_map(static fn(string $m): string => strtolower(trim($m)), $requestedModules))
            : null;

        $projections = [];
        $specs = [
            ['orders', ['contact_email', 'email']],
            ['quotes', ['contact_email', 'email']],
            ['invoices', ['buyer_email', 'contact_email', 'email']],
            ['contracts', ['contact_email', 'email']],
            ['projects', ['contact_email', 'email']],
            ['tickets', ['requester_email', 'contact_email', 'email']],
            ['inquiries', ['requester_email', 'email']],
            ['newsletter', ['email']],
        ];
        foreach ($specs as [$mod, $emailCols]) {
            if ($filter !== null && !isset($filter[$mod]) && !isset($filter['cms_' . $mod])) {
                continue;
            }
            $rows = $this->fetchScopedModuleRows($persistentTier, $mod, $cleanEmail, $identity, $emailCols, $cap);
            foreach ($rows as $row) {
                $srcId = (int) ($row['id'] ?? 0);
                if ($srcId <= 0) {
                    continue;
                }
                $projections[] = [
                    'target_module'    => $mod,
                    'source_module'    => $mod,
                    'source_record_id' => $srcId,
                    'record'           => $this->normalizeProjectedRecord(
                        $persistentTier,
                        $mod,
                        $row,
                        $sourceActorId,
                        $cleanEmail
                    ),
                ];
            }
        }

        return $projections;
    }

    /**
     * @return array{contact_ids: list<int>, company_ids: list<int>}
     */
    private function resolvePersistentContactAndCompanyIds(AppTier $tier, string $email): array
    {
        $contactsTable = $tier->moduleTable('contacts');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        if (!isset($cols['email'])) {
            return ['contact_ids' => [], 'company_ids' => []];
        }
        $quoted = SqlIdentifierValidator::quote($contactsTable);
        $compSelect = isset($cols['company_id']) ? ', `company_id`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`{$compSelect} FROM {$quoted} "
            . 'WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 20'
        );
        $stmt->execute([':em' => $email]);
        $contactIds = [];
        $companyIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid > 0) {
                $contactIds[] = $cid;
            }
            $compId = (int) ($row['company_id'] ?? 0);
            if ($compId > 0) {
                $companyIds[] = $compId;
            }
        }

        return [
            'contact_ids' => array_values(array_unique($contactIds)),
            'company_ids' => array_values(array_unique($companyIds)),
        ];
    }

    /**
     * @param array{contact_ids: list<int>, company_ids: list<int>} $identity
     * @param list<string>                                          $emailCols
     * @return list<array<string, mixed>>
     */
    private function fetchScopedModuleRows(
        AppTier $tier,
        string $module,
        string $email,
        array $identity,
        array $emailCols,
        int $limit,
    ): array {
        $table = $module === 'newsletter' ? $tier->moduleTable('form_submissions') : $tier->moduleTable($module);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols === []) {
            return [];
        }
        [$predicates, $params] = $this->buildOwnershipPredicates($cols, $email, $identity, $emailCols);
        if ($predicates === []) {
            return [];
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $whereSa = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $whereFormType = ($module === 'newsletter' && isset($cols['form_type']))
            ? "`form_type` = 'newsletter' AND "
            : '';
        $orClause = implode(' OR ', $predicates);
        $orderSql = ($module === 'newsletter' && isset($cols['occurred_at']))
            ? '`occurred_at` DESC, `id` DESC'
            : '`id` DESC';
        $fetchLim = $module === 'newsletter' ? max(100, $limit) : $limit;
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quoted} WHERE {$whereSa}{$whereFormType}({$orClause}) "
            . "ORDER BY {$orderSql} LIMIT {$fetchLim}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $module === 'newsletter' ? $this->deduplicateLatestNewsletterEvents($rows, $limit) : $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function deduplicateLatestNewsletterEvents(array $rows, int $limit): array
    {
        $latestByCampaign = [];
        foreach ($rows as $row) {
            $status = (string) ($row['newsletter_status'] ?? ($row['submission_status'] ?? ''));
            if ($status === 'error') {
                continue;
            }
            $cmp = mb_strtolower(trim((string) ($row['campaign_public_name'] ?? '')), 'UTF-8');
            if ($cmp !== '' && !isset($latestByCampaign[$cmp])) {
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
        array $cols,
        string $email,
        array $identity,
        array $emailCols,
    ): array {
        $predicates = [];
        $params = [];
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
        }
        if (isset($cols['company_id']) && $identity['company_ids'] !== []) {
            $ph = implode(', ', array_fill(0, count($identity['company_ids']), '?'));
            $predicates[] = "`company_id` IN ({$ph})";
            $params = array_merge($params, $identity['company_ids']);
        }

        return [$predicates, $params];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeProjectedRecord(
        AppTier $persistentTier,
        string $module,
        array $row,
        int $sourceActorId,
        string $email,
    ): array {
        $srcId = (int) ($row['id'] ?? 0);
        $sourceProdId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
        unset(
            $row['id'],
            $row['contact_id'],
            $row['company_id'],
            $row['password_hash'],
            $row['api_key_hash'],
            $row['mfa_secret']
        );
        if (isset($row['currency']) && trim((string) $row['currency']) === '') {
            unset($row['currency']);
        }
        if ($module === 'orders') {
            $row = $this->normalizeProjectedOrderFields($row);
        } elseif ($module === 'inquiries') {
            $row = $this->normalizeProjectedInquiryFields(
                $persistentTier, $row, $srcId, $sourceProdId, $sourceActorId, $email
            );
        } elseif ($module === 'newsletter') {
            $row['form_key'] ??= 'newsletter';
            $row['form_type'] ??= 'newsletter';
            $row['submission_status'] ??= $row['newsletter_status'] ?? 'subscribed';
            $row['newsletter_status'] ??= $row['submission_status'];
        }
        $row['user_id'] = $sourceActorId;
        $row['customer_user_id'] = $sourceActorId;
        $row['contact_email'] ??= $email;
        $row['owner'] = $sourceActorId > 1 ? $sourceActorId : 1;
        $row['created_by'] = $sourceActorId > 1 ? $sourceActorId : 1;

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeProjectedInquiryFields(
        AppTier $persistentTier,
        array $row,
        int $srcId,
        int $sourceProductId,
        int $sourceActorId,
        string $email,
    ): array {
        $fn = trim((string) ($row['requester_first_name'] ?? ''));
        $ln = trim((string) ($row['requester_last_name'] ?? ''));
        $fullName = trim($fn . ' ' . $ln);
        $rawSt = strtolower(trim((string) ($row['inquiry_status'] ?? 'open')));
        $mappedSt = 'open';
        if (in_array($rawSt, ['answered', 'resolved'], true)) {
            $mappedSt = 'answered';
        } elseif ($rawSt === 'closed') {
            $mappedSt = 'closed';
        }
        unset($row['product_id']);
        $row['customer_id'] = $sourceActorId;
        $row['customer_email'] = $email;
        $row['customer_first_name'] = $fn !== '' ? $fn : null;
        $row['customer_last_name'] = $ln !== '' ? $ln : null;
        $row['customer_name'] = $fullName !== '' ? $fullName : $email;
        $row['customer_phone'] = $row['requester_phone'] ?? null;
        $row['source'] = trim((string) ($row['inquiry_source'] ?? 'cms_pdp')) ?: 'cms_pdp';
        $row['status'] = $mappedSt;
        $row['last_message_at'] = substr((string) ($row['updated_at'] ?? gmdate('Y-m-d H:i:s')), 0, 19);
        $row['_product_sku'] = $this->resolvePersistentProductSku($persistentTier, $sourceProductId);
        $messages = (new SqlPersistentShareGrantRepository($this->pdo))
            ->fetchPublicInquiryMessages($persistentTier, $srcId);
        if ($messages === [] && trim((string) ($row['question_body'] ?? '')) !== '') {
            $messages[] = [
                'id' => 0, 'sender_type' => 'customer', 'sender_name' => $row['customer_name'],
                'message' => (string) $row['question_body'], 'created_at' => (string) ($row['created_at'] ?? ''),
            ];
            if (trim((string) ($row['public_answer'] ?? '')) !== '') {
                $messages[] = [
                    'id' => 0, 'sender_type' => 'agent', 'sender_name' => 'Support',
                    'message' => (string) $row['public_answer'], 'created_at' => (string) ($row['updated_at'] ?? ''),
                ];
            }
        }
        $row['_messages'] = $messages;

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeProjectedOrderFields(array $row): array
    {
        $rawStage = strtolower(trim((string) ($row['order_status'] ?? ($row['status'] ?? 'confirmed'))));
        $allowedOrderStatuses = ['new', 'confirmed', 'paid', 'processing', 'shipped', 'delivered', 'cancelled'];
        $row['status'] = in_array($rawStage, $allowedOrderStatuses, true) ? $rawStage : 'confirmed';

        $rawPay = strtolower(trim((string) ($row['payment_status'] ?? 'pending')));
        $row['payment_status'] = in_array($rawPay, ['pending', 'paid', 'failed', 'refunded'], true)
            ? $rawPay
            : 'pending';

        $row['total_net'] ??= $row['subtotal'] ?? 0.0;
        $row['total_tax'] ??= $row['tax_total'] ?? 0.0;
        $row['total_gross'] ??= $row['grand_total'] ?? 0.0;
        $row['paid_amount_gross'] ??= $row['paid_amount'] ?? 0.0;
        $row['billing_address'] ??= $row['buyer_snapshot_json'] ?? '{}';
        $row['shipping_address'] ??= $row['recipient_snapshot_json'] ?? '{}';

        return $row;
    }

    private function resolvePersistentProductSku(AppTier $persistentTier, int $productId): ?string
    {
        $prodTbl = $persistentTier->moduleTable('products');
        if ($productId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $prodTbl, 'sku')) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($prodTbl);
        $stmt = $this->pdo->prepare("SELECT `sku` FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $productId]);
        $sku = trim((string) ($stmt->fetchColumn() ?: ''));
        $stmt->closeCursor();

        return $sku !== '' ? $sku : null;
    }
}
