<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Authoritative CRM/Panel correlation ownership guard for outbound `Shop -> CRM` synchronization (`#149`).
 *
 * Ensures untrusted `s_*` correlation keys (`crm_order_id`, `order_number`, `crm_quote_id`, `quote_number`,
 * `crm_ticket_id`, `ticket_no`) cannot retarget outbound synchronization onto unrelated, unshared, or deleted
 * CRM orders, quotes, or tickets.
 *
 * @package App\Core\Sync\Infrastructure\Security
 */
final readonly class ShopToCrmCorrelationOwnershipGuard
{
    /**
     * Resolves and verifies the authoritative CRM quote target for a `Shop -> CRM` quote upsert.
     *
     * @param array<string, mixed> $quoteRow
     * @return array{0: bool, 1: int, 2: bool} `[allowed, existingCrmId, isCrmOriginated]`
     */
    public static function resolveQuoteTarget(
        PDO $crmPdo,
        array $quoteRow,
        string $quoteNo,
        int $shopQuoteId,
        ?int $crmCompanyId,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
    ): array {
        $quotesTable = AppTier::crm()->moduleTable('quotes');
        $qCols = SqlTableSchemaHelper::getTableColumns($crmPdo, $quotesTable);
        $hasShopQid = isset($qCols['shop_quote_id']);
        $claimedId = !empty($quoteRow['crm_quote_id']) ? (int) $quoteRow['crm_quote_id'] : 0;
        $boundId = self::resolveBoundCrmQuoteId($crmPdo, $quotesTable, $shopQuoteId, $hasShopQid, $identityMap);
        if ($boundId > 0) {
            return self::verifyBoundQuoteTarget($crmPdo, $quotesTable, $boundId, $claimedId);
        }

        $candId = $claimedId > 0 ? $claimedId : self::findCrmQuoteIdByNumber($crmPdo, $quotesTable, $quoteNo);
        if ($candId <= 0) {
            return [true, 0, false];
        }
        $otherShopId = $identityMap?->resolveTargetId('crm', 'quotes', $candId, 'shop', 'shop_quotes');
        $foreignMapped = $otherShopId !== null && ($shopQuoteId <= 0 || $otherShopId !== $shopQuoteId);

        return $foreignMapped
            ? [false, 0, false]
            : self::verifyUnboundQuoteCandidate(
                $crmPdo,
                $quotesTable,
                $candId,
                $quoteNo,
                $shopQuoteId,
                $crmCompanyId,
                $hasShopQid
            );
    }

    /**
     * Verifies whether a candidate CRM ticket ID is legitimately owned by the given Shop ticket/return source.
     */
    public static function isCrmTicketOwnedByShopSource(
        PDO $crmPdo,
        int $crmTicketId,
        int $shopTicketId,
        string $ticketNo,
        int $crmCompanyId,
        bool $alreadyMapped,
    ): bool {
        $ticketsTable = AppTier::crm()->moduleTable('tickets');
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, $ticketsTable);
        if ($crmTicketId <= 0 || $cols === []) {
            return false;
        }
        $sqCol = isset($cols['shop_ticket_id']) ? ', `shop_ticket_id`' : '';
        $shCol = isset($cols['is_shared']) ? ', `is_shared`' : '';
        $stmt = $crmPdo->prepare(
            "SELECT `id`, `ticket_no`, `company_id`, `special_access`{$sqCol}{$shCol} "
            . "FROM `{$ticketsTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $crmTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['special_access'] ?? 0) !== 1) {
            return false;
        }
        if ($alreadyMapped) {
            $owned = true;
        } elseif (isset($cols['shop_ticket_id']) && $row['shop_ticket_id'] !== null) {
            $owned = $shopTicketId > 0 && (int) $row['shop_ticket_id'] === $shopTicketId;
        } else {
            $owned = (int) ($row['is_shared'] ?? 0) === 1
                && (string) ($row['ticket_no'] ?? '') === $ticketNo
                && (int) ($row['company_id'] ?? 0) === $crmCompanyId;
        }

        return $owned;
    }

    public static function findCrmTicketIdByShopTicketId(PDO $crmPdo, int $shopTicketId): ?int
    {
        $ticketsTable = AppTier::crm()->moduleTable('tickets');
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, $ticketsTable);
        if ($shopTicketId <= 0 || !isset($cols['shop_ticket_id'])) {
            return null;
        }
        $stmt = $crmPdo->prepare("SELECT `id` FROM `{$ticketsTable}` WHERE `shop_ticket_id` = :stid LIMIT 1");
        $stmt->execute([':stid' => $shopTicketId]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    public static function findCrmOrderIdByShopOrderId(PDO $crmPdo, array $crmOrderCols, int $shopOrderId): ?int
    {
        $crmOrdersTable = AppTier::crm()->moduleTable('orders');
        if ($shopOrderId <= 0 || !in_array('shop_order_id', $crmOrderCols, true)) {
            return null;
        }
        $stmt = $crmPdo->prepare("SELECT `id` FROM `{$crmOrdersTable}` WHERE `shop_order_id` = :sid LIMIT 1");
        $stmt->execute([':sid' => $shopOrderId]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    private static function resolveBoundCrmQuoteId(
        PDO $crmPdo,
        string $quotesTable,
        int $shopQuoteId,
        bool $hasShopQid,
        ?SyncIdentityMapRepositoryInterface $identityMap,
    ): int {
        if ($shopQuoteId <= 0) {
            return 0;
        }
        $boundId = (int) ($identityMap?->resolveTargetId('shop', 'shop_quotes', $shopQuoteId, 'crm', 'quotes') ?? 0);
        if ($boundId <= 0 && $hasShopQid) {
            $bStmt = $crmPdo->prepare("SELECT `id` FROM `{$quotesTable}` WHERE `shop_quote_id` = :sqid LIMIT 1");
            $bStmt->execute([':sqid' => $shopQuoteId]);
            $boundId = (int) ($bStmt->fetchColumn() ?: 0);
        }

        return $boundId;
    }

    /** @return array{0: bool, 1: int, 2: bool} */
    private static function verifyBoundQuoteTarget(
        PDO $crmPdo,
        string $quotesTable,
        int $boundId,
        int $claimedId,
    ): array {
        if ($claimedId > 0 && $claimedId !== $boundId) {
            return [false, 0, false];
        }
        $saStmt = $crmPdo->prepare("SELECT `special_access` FROM `{$quotesTable}` WHERE `id` = :id");
        $saStmt->execute([':id' => $boundId]);

        return (int) ($saStmt->fetchColumn() ?: 0) === 1 ? [true, $boundId, false] : [false, 0, false];
    }

    private static function findCrmQuoteIdByNumber(PDO $crmPdo, string $quotesTable, string $quoteNo): int
    {
        $chk = $crmPdo->prepare("SELECT `id` FROM `{$quotesTable}` WHERE `quote_number` = :qno LIMIT 1");
        $chk->execute([':qno' => $quoteNo]);
        $found = $chk->fetchColumn();

        return $found !== false ? (int) $found : 0;
    }

    /** @return array{0: bool, 1: int, 2: bool} */
    private static function verifyUnboundQuoteCandidate(
        PDO $crmPdo,
        string $quotesTable,
        int $candId,
        string $quoteNo,
        int $shopQuoteId,
        ?int $crmCompanyId,
        bool $hasShopQid,
    ): array {
        $sqCol = $hasShopQid ? ', `shop_quote_id`' : '';
        $stmt = $crmPdo->prepare(
            "SELECT `id`, `quote_number`, `company_id`, `is_shared`, `special_access`{$sqCol} "
            . "FROM `{$quotesTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $candId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['special_access'] ?? 0) !== 1) {
            return [false, 0, false];
        }
        if ($hasShopQid && $row['shop_quote_id'] !== null) {
            return ($shopQuoteId > 0 && (int) $row['shop_quote_id'] === $shopQuoteId)
                ? [true, $candId, false]
                : [false, 0, false];
        }
        $companyOk = $crmCompanyId === null || (int) ($row['company_id'] ?? 0) === $crmCompanyId;
        $sharedMatch = (int) ($row['is_shared'] ?? 0) === 1
            && (string) ($row['quote_number'] ?? '') === $quoteNo
            && $companyOk;

        return $sharedMatch ? [true, $candId, true] : [false, 0, false];
    }
}
