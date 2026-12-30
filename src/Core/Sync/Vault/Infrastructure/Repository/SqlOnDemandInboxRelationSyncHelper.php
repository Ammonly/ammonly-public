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
 * Relational sub-entity writer for On-Demand Vault inbox projections.
 */
final class SqlOnDemandInboxRelationSyncHelper
{
    private bool $batchScopeActive = false;

    /** @var array<string, int> */
    private array $positiveLookupCache = [];

    public function __construct(private readonly PDO $pdo) {}

    public function beginBatchScope(): void
    {
        $this->batchScopeActive = true;
        $this->positiveLookupCache = [];
    }

    public function endBatchScope(): void
    {
        $this->batchScopeActive = false;
        $this->positiveLookupCache = [];
    }

    /** @param array<string, mixed> $record */
    public function resolveAndLinkLocalCompanyId(AppTier $tier, array $record): ?int
    {
        $vat = trim((string) ($record['_company_vat_id'] ?? ''));
        $name = trim((string) ($record['_company_name'] ?? ''));
        $compTable = $tier->moduleTable('companies');
        if (($vat === '' && $name === '') || !SqlTableSchemaHelper::tableExists($this->pdo, $compTable)) {
            return null;
        }
        $companyId = $vat !== '' ? $this->findLocalIdByColumn($compTable, 'vat_id', $vat) : null;
        if ($companyId === null && $name !== '') {
            $companyId = $this->findLocalIdByColumn($compTable, 'company_name', $name);
        }
        return ($companyId !== null && $companyId > 0) ? $companyId : null;
    }

    /** @param array<string, mixed> $record */
    public function resolveOrCreateOrderContactId(
        AppTier $tier,
        string $ordersTable,
        array $record,
        string $expSec,
    ): int {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $contactsTable = $tier->moduleTable('contacts');
        if (
            !isset($cols['contact_id']) || !empty($record['contact_id'])
            || !SqlTableSchemaHelper::tableExists($this->pdo, $contactsTable)
        ) {
            return 0;
        }
        $email = strtolower(trim((string) ($record['contact_email'] ?? ''))) ?: 'ephemeral-lease@invalid.local';
        $cacheKey = $contactsTable . '|lower_email|' . $email;
        if ($this->batchScopeActive && isset($this->positiveLookupCache[$cacheKey])) {
            return $this->positiveLookupCache[$cacheKey];
        }
        $qContacts = SqlIdentifierValidator::quote($contactsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$qContacts} WHERE LOWER(`email`) = :em LIMIT 1");
        $stmt->execute([':em' => $email]);
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();
        $cCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        $resolved = $found !== false
            ? (int) $found
            : $this->insertVerifiedCustomerContact($qContacts, $cCols, [
                'first_name' => 'Customer', 'last_name' => 'Lease',
            ], $email, 0, $expSec);
        if ($resolved > 0 && $this->batchScopeActive) {
            $this->positiveLookupCache[$cacheKey] = $resolved;
        }
        return $resolved;
    }

    public function bindVerifiedCompanyToLocalCustomer(
        AppTier $tier, int $localCompanyId, ?int $actorId, ?string $expSec = null,
    ): ?int {
        $usersTable = $tier->moduleTable('users');
        $uCols = ($localCompanyId > 0 && $actorId !== null && $actorId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) : [];
        if ($uCols === []) {
            return null;
        }
        $qUsers = SqlIdentifierValidator::quote($usersTable);
        [$sets, $params] = [[], [':uid' => $actorId]];
        if (isset($uCols['company_id'])) {
            $sets[] = '`company_id` = :cid';
            $params[':cid'] = $localCompanyId;
        }
        if (isset($uCols['b2b_membership_verified'])) {
            $sets[] = '`b2b_membership_verified` = 1';
        }
        if ($sets !== []) {
            $this->pdo->prepare("UPDATE {$qUsers} SET " . implode(', ', $sets) . ' WHERE `id` = :uid')
                ->execute($params);
        }
        $approvalsTable = $tier->moduleTable('b2b_cart_approvals');
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $approvalsTable, 'requester_user_id')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $approvalsTable, 'company_id')
        ) {
            $qApp = SqlIdentifierValidator::quote($approvalsTable);
            $this->pdo->prepare("UPDATE {$qApp} SET `company_id` = :cid WHERE `requester_user_id` = :uid")
                ->execute([':cid' => $localCompanyId, ':uid' => $actorId]);
        }
        return isset($uCols['email'])
            ? $this->upsertVerifiedCustomerContactLink($tier, $qUsers, $uCols, (int) $actorId, $localCompanyId, $expSec)
            : null;
    }

    /** @param array<string, mixed> $uCols */
    private function upsertVerifiedCustomerContactLink(
        AppTier $tier, string $qUsers, array $uCols, int $actorId, int $localCompanyId, ?string $expSec,
    ): ?int {
        $contactsTable = $tier->moduleTable('contacts');
        $cCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        $fnSel = isset($uCols['first_name']) ? ', `first_name`' : '';
        $lnSel = isset($uCols['last_name']) ? ', `last_name`' : '';
        $uRow = null;
        if (isset($cCols['email'], $cCols['company_id'])) {
            $uStmt = $this->pdo->prepare("SELECT `email`{$fnSel}{$lnSel} FROM {$qUsers} WHERE `id` = :uid LIMIT 1");
            $uStmt->execute([':uid' => $actorId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            $uStmt->closeCursor();
        }
        $email = is_array($uRow) ? strtolower(trim((string) ($uRow['email'] ?? ''))) : '';
        if ($email === '') {
            return null;
        }
        $qContacts = SqlIdentifierValidator::quote($contactsTable);
        $cStmt = $this->pdo->prepare("SELECT `id` FROM {$qContacts} WHERE LOWER(`email`) = :em LIMIT 1");
        $cStmt->execute([':em' => $email]);
        $existingContact = $cStmt->fetchColumn();
        $cStmt->closeCursor();
        if ($existingContact !== false) {
            $verSet = isset($cCols['is_b2b_verified']) ? ', `is_b2b_verified` = 1' : '';
            $saSet = isset($cCols['special_access']) ? ', `special_access` = 1' : '';
            $this->pdo->prepare("UPDATE {$qContacts} SET `company_id` = :cid{$verSet}{$saSet} WHERE `id` = :id")
                ->execute([':cid' => $localCompanyId, ':id' => (int) $existingContact]);

            return (int) $existingContact;
        }

        return $this->insertVerifiedCustomerContact($qContacts, $cCols, $uRow, $email, $localCompanyId, $expSec);
    }

    /** @param array<string, mixed> $cCols @param array<string, mixed> $uRow */
    private function insertVerifiedCustomerContact(
        string $qContacts, array $cCols, array $uRow, string $email, int $localCompanyId, ?string $expSec,
    ): int {
        $fn = trim((string) ($uRow['first_name'] ?? 'Customer')) ?: 'Customer';
        $ln = trim((string) ($uRow['last_name'] ?? 'B2B')) ?: 'B2B';
        $candidate = [
            'first_name' => mb_substr($fn, 0, 64), 'last_name' => mb_substr($ln, 0, 64),
            'email' => $email, 'is_ephemeral' => 1, 'ephemeral_expires_at' => $expSec, 'special_access' => 1,
        ];
        if ($localCompanyId > 0) {
            $candidate['company_id'] = $localCompanyId;
            $candidate['is_b2b_verified'] = 1;
        }
        [$colSql, $phSql, $insParams] = [[], [], []];
        foreach ($candidate as $col => $val) {
            if (isset($cCols[$col])) {
                $colSql[] = SqlIdentifierValidator::quote($col);
                $phSql[] = ':' . $col;
                $insParams[':' . $col] = $val;
            }
        }
        $this->pdo->prepare(
            "INSERT INTO {$qContacts} (" . implode(', ', $colSql) . ') VALUES (' . implode(', ', $phSql) . ')'
        )->execute($insParams);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function attachCorrelatedParentForeignKeys(AppTier $tier, string $targetModule, array $record): array
    {
        $record = $this->attachCorrelatedOrderKey($tier, $targetModule, $record);
        $contractNo = trim((string) ($record['_contract_no'] ?? ''));
        $isContractMod = in_array($targetModule, ['projects', 'tickets'], true);
        if ($contractNo !== '' && empty($record['contract_id']) && $isContractMod) {
            $record['contract_id'] = $this->findLocalIdByColumn(
                $tier->moduleTable('contracts'), 'contract_no', $contractNo
            );
        }
        $soldNo = trim((string) ($record['_sold_item_no'] ?? ''));
        if ($soldNo !== '' && empty($record['sold_item_id']) && $targetModule === 'tickets') {
            $record['sold_item_id'] = $this->findLocalIdByColumn(
                $tier->moduleTable('sold_items'), 'sold_item_no', $soldNo
            );
        }
        return $record;
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function attachCorrelatedOrderKey(AppTier $tier, string $targetModule, array $record): array
    {
        $orderModules = ['digital_deliveries', 'sold_items', 'tickets', 'invoices', 'complaints', 'returns'];
        $orderNo = trim((string) ($record['_order_number'] ?? ($record['order_number'] ?? '')));
        if ($orderNo !== '' && empty($record['order_id']) && in_array($targetModule, $orderModules, true)) {
            $ordId = $this->findLocalIdByColumn($tier->moduleTable('orders'), 'order_number', $orderNo);
            if ($ordId !== null) {
                $record['order_id'] = $ordId;
            }
        }
        if ($targetModule === 'digital_deliveries' && !empty($record['order_id']) && empty($record['download_url'])) {
            $record['download_url'] = '/cms/account/orders/' . (int) $record['order_id'] . '/pdf';
        }
        return $record;
    }

    /** @param list<array<string, mixed>> $items */
    public function syncHydratedOrderItems(AppTier $tier, int $localOrderId, array $items): void
    {
        $itemsTable = $tier->moduleTable('order_items');
        $cols = ($localOrderId > 0 && $items !== [])
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTable) : [];
        if ($cols === []) {
            return;
        }
        $qItems = SqlIdentifierValidator::quote($itemsTable);
        $this->pdo->prepare("DELETE FROM {$qItems} WHERE `order_id` = :oid")->execute([':oid' => $localOrderId]);
        foreach ($items as $item) {
            if (is_array($item)) {
                $this->insertSingleOrderItem($tier, $qItems, $cols, $localOrderId, $item);
            }
        }
    }

    /** @param list<array<string, mixed>> $comments */
    public function syncHydratedTicketComments(AppTier $tier, int $localTicketId, array $comments): void
    {
        $table = $tier->moduleTable('ticket_comments');
        $cols = ($localTicketId > 0 && $comments !== [])
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if ($cols === []) {
            return;
        }
        $qTbl = SqlIdentifierValidator::quote($table);
        $this->pdo->prepare("DELETE FROM {$qTbl} WHERE `ticket_id` = :tid")->execute([':tid' => $localTicketId]);
        $ins = $this->prepareTicketCommentInsert($qTbl, $cols);
        $hasOrigin = isset($cols['author_origin_type']);
        foreach ($comments as $c) {
            if (is_array($c) && trim((string) ($c['content'] ?? '')) !== '') {
                $ins->execute($this->buildTicketCommentParams($localTicketId, $c, $hasOrigin));
            }
        }
    }

    /** @param array<string, mixed> $cols */
    private function prepareTicketCommentInsert(string $qTbl, array $cols): \PDOStatement
    {
        $hasOrigin = isset($cols['author_origin_type']);
        $hasSa = isset($cols['special_access']);
        $sql = "INSERT INTO {$qTbl} (`ticket_id`, `content`, `author_display_name`"
            . ($hasOrigin ? ', `author_origin_type`' : '') . ($hasSa ? ', `special_access`' : '')
            . ', `created_at`) VALUES (:tid, :cnt, :auth'
            . ($hasOrigin ? ', :orig' : '') . ($hasSa ? ', 1' : '') . ', :cat)';
        return $this->pdo->prepare($sql);
    }

    /** @param array<string, mixed> $comment @return array<string, mixed> */
    private function buildTicketCommentParams(int $localTicketId, array $comment, bool $hasOrigin): array
    {
        $params = [
            ':tid'  => $localTicketId,
            ':cnt'  => (string) $comment['content'],
            ':auth' => mb_substr(trim((string) ($comment['author_display_name'] ?? 'Support')), 0, 128) ?: 'Support',
            ':cat'  => trim((string) ($comment['created_at'] ?? '')) ?: gmdate('Y-m-d H:i:s'),
        ];
        if ($hasOrigin) {
            $orig = trim((string) ($comment['author_origin_type'] ?? 'workspace_agent'));
            $params[':orig'] = $orig !== '' ? $orig : 'workspace_agent';
        }
        return $params;
    }

    /** @param array<string, mixed> $cols @param array<string, mixed> $item */
    private function insertSingleOrderItem(
        AppTier $tier, string $quotedTable, array $cols, int $localOrderId, array $item,
    ): void {
        $type = ($item['item_type'] ?? 'product') === 'service' ? 'service' : 'product';
        $sku = trim((string) ($item['sku'] ?? ''));
        $catalogModule = $type === 'service' ? 'services' : 'products';
        $localCatalogId = $sku !== ''
            ? $this->findLocalIdByColumn($tier->moduleTable($catalogModule), 'sku', $sku)
            : null;
        $candidate = [
            'order_id' => $localOrderId, 'item_type' => $type,
            'product_id' => $type === 'product' ? $localCatalogId : null,
            'service_id' => $type === 'service' ? $localCatalogId : null,
            'sku' => $sku !== '' ? $sku : null,
            'name' => mb_substr(trim((string) ($item['name'] ?? 'Item')) ?: 'Item', 0, 255),
            'unit_price_net' => (float) ($item['unit_price_net'] ?? 0.0),
            'unit_price_gross' => (float) ($item['unit_price_gross'] ?? 0.0),
            'tax_rate' => (float) ($item['tax_rate'] ?? 0.0),
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            'total_gross' => (float) ($item['total_gross'] ?? 0.0),
            'attributes_snapshot' => $item['attributes_snapshot'] ?? null,
        ];
        [$colSql, $phSql, $params] = [[], [], []];
        foreach ($candidate as $col => $val) {
            if (isset($cols[$col])) {
                $colSql[] = SqlIdentifierValidator::quote($col);
                $phSql[] = ':' . $col;
                $params[':' . $col] = $val;
            }
        }
        if ($colSql !== []) {
            $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (" . implode(', ', $colSql) . ') VALUES (' . implode(', ', $phSql) . ')'
            )->execute($params);
        }
    }

    private function findLocalIdByColumn(string $table, string $column, string $value): ?int
    {
        if ($value === '' || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column)) {
            return null;
        }
        $cacheKey = $table . '|' . $column . '|' . $value;
        if ($this->batchScopeActive && isset($this->positiveLookupCache[$cacheKey])) {
            return $this->positiveLookupCache[$cacheKey];
        }
        $qTbl = SqlIdentifierValidator::quote($table);
        $qCol = SqlIdentifierValidator::quote($column);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$qTbl} WHERE {$qCol} = :v LIMIT 1");
        $stmt->execute([':v' => $value]);
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();
        $resolved = ($found !== false && (int) $found > 0) ? (int) $found : null;
        if ($resolved !== null && $this->batchScopeActive) {
            $this->positiveLookupCache[$cacheKey] = $resolved;
        }
        return $resolved;
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function prepareHydratedInquiryColumns(AppTier $tier, array $record, ?int $existingId): array
    {
        if ($existingId === null) {
            $record['thread_token'] = 'od_' . bin2hex(random_bytes(16));
        } else {
            unset($record['thread_token']);
        }
        $sku = trim((string) ($record['_product_sku'] ?? ''));
        if ($sku !== '') {
            $pid = $this->findLocalIdByColumn($tier->moduleTable('products'), 'sku', $sku);
            if ($pid !== null) {
                $record['product_id'] = $pid;
            }
        }
        return $record;
    }

    /** @param list<array<string, mixed>> $messages */
    public function syncHydratedInquiryMessages(AppTier $tier, int $chatId, array $messages): void
    {
        $msgTbl = $tier->moduleTable('product_chat_messages');
        if ($chatId <= 0 || $messages === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $msgTbl)) {
            return;
        }
        $qMsg = SqlIdentifierValidator::quote($msgTbl);
        $this->pdo->prepare("DELETE FROM {$qMsg} WHERE `chat_id` = :cid")->execute([':cid' => $chatId]);
        $ins = $this->pdo->prepare(
            "INSERT INTO {$qMsg} (`chat_id`, `sender_type`, `sender_name`, `message`, `created_at`) "
            . 'VALUES (:cid, :st, :sn, :msg, :cat)'
        );
        foreach ($messages as $m) {
            if (is_array($m)) {
                $ins->execute([
                    ':cid' => $chatId, ':st' => ($m['sender_type'] ?? '') === 'agent' ? 'agent' : 'customer',
                    ':sn' => mb_substr(trim((string) ($m['sender_name'] ?? 'Customer')), 0, 128) ?: 'Customer',
                    ':msg' => (string) ($m['message'] ?? ''),
                    ':cat' => trim((string) ($m['created_at'] ?? '')) ?: gmdate('Y-m-d H:i:s.u'),
                ]);
            }
        }
    }
}
