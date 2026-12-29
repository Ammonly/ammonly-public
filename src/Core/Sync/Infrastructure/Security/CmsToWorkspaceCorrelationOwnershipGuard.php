<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Authoritative Workspace/Panel correlation ownership guard for outbound `CMS -> Workspace` synchronization (`#149`).
 *
 * Ensures untrusted `t3_*` natural keys (`order_number`, `quote_number`, `ticket_no`) cannot retarget outbound
 * synchronization onto unrelated, unshared, or deleted Workspace orders, quotes, or tickets.
 *
 * @package App\Core\Sync\Infrastructure\Security
 */
final readonly class CmsToWorkspaceCorrelationOwnershipGuard
{
    /**
     * Resolves and verifies the authoritative Workspace quote target for a `CMS -> Workspace` quote upsert.
     *
     * @param array<string, mixed> $quoteRow
     * @return array{0: bool, 1: int, 2: bool} `[allowed, existingWorkspaceId, isWorkspaceOriginated]`
     */
    public static function resolveQuoteTarget(
        PDO $crmPdo,
        array $quoteRow,
        string $quoteNo,
        int $shopQuoteId,
        ?int $crmCompanyId,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
    ): array {
        unset($quoteRow);
        $quotesTable = AppTier::workspace()->moduleTable('quotes');
        $boundId = self::resolveBoundQuoteId($shopQuoteId, $identityMap);
        if ($boundId > 0) {
            return self::verifyBoundQuoteTarget($crmPdo, $quotesTable, $boundId);
        }

        $candId = self::findCrmQuoteIdByNumber($crmPdo, $quotesTable, $quoteNo);
        if ($candId <= 0) {
            return [true, 0, false];
        }
        $otherShopId = $identityMap?->resolveTargetId('workspace', 'quotes', $candId, 'cms', 'cms_quotes')
            ?? $identityMap?->resolveTargetId('workspace', 'quotes', $candId, 'cms', 'quotes');
        $foreignMapped = $otherShopId !== null && ($shopQuoteId <= 0 || $otherShopId !== $shopQuoteId);

        return $foreignMapped
            ? [false, 0, false]
            : self::verifyUnboundQuoteCandidate($crmPdo, $quotesTable, $candId, $quoteNo, $crmCompanyId);
    }

    /**
     * Verifies whether a candidate Workspace ticket ID is legitimately owned by the given CMS ticket/return source.
     */
    public static function isCrmTicketOwnedByShopSource(
        PDO $crmPdo,
        int $crmTicketId,
        int $shopTicketId,
        string $ticketNo,
        int $crmCompanyId,
        bool $alreadyMapped,
    ): bool {
        unset($shopTicketId);
        $ticketsTable = AppTier::workspace()->moduleTable('tickets');
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, $ticketsTable);
        if ($crmTicketId <= 0 || $cols === []) {
            return false;
        }
        $shCol = isset($cols['is_shared']) ? ', `is_shared`' : '';
        $stmt = $crmPdo->prepare(
            "SELECT `id`, `ticket_no`, `company_id`, `special_access`{$shCol} "
            . "FROM `{$ticketsTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $crmTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['special_access'] ?? 0) !== 1) {
            return false;
        }

        return $alreadyMapped || (
            (int) ($row['is_shared'] ?? 0) === 1
            && (string) ($row['ticket_no'] ?? '') === $ticketNo
            && (int) ($row['company_id'] ?? 0) === $crmCompanyId
        );
    }

    public static function findCrmTicketIdByShopTicketId(PDO $crmPdo, int $shopTicketId): ?int
    {
        if ($shopTicketId <= 0) {
            return null;
        }
        $idMap = new SqlSyncIdentityMapRepository($crmPdo);

        return $idMap->resolveTargetId('cms', 'cms_tickets', $shopTicketId, 'workspace', 'tickets')
            ?? $idMap->resolveTargetId('cms', 'tickets', $shopTicketId, 'workspace', 'tickets');
    }

    /** @param list<string> $crmOrderCols */
    public static function findCrmOrderIdByShopOrderId(PDO $crmPdo, array $crmOrderCols, int $shopOrderId): ?int
    {
        unset($crmOrderCols);
        if ($shopOrderId <= 0) {
            return null;
        }
        $idMap = new SqlSyncIdentityMapRepository($crmPdo);

        return $idMap->resolveTargetId('cms', 'cms_orders', $shopOrderId, 'workspace', 'orders')
            ?? $idMap->resolveTargetId('cms', 'orders', $shopOrderId, 'workspace', 'orders');
    }

    private static function resolveBoundQuoteId(
        int $shopQuoteId,
        ?SyncIdentityMapRepositoryInterface $identityMap,
    ): int {
        if ($shopQuoteId <= 0) {
            return 0;
        }

        return (int) (
            $identityMap?->resolveTargetId('cms', 'cms_quotes', $shopQuoteId, 'workspace', 'quotes')
            ?? $identityMap?->resolveTargetId('cms', 'quotes', $shopQuoteId, 'workspace', 'quotes')
            ?? 0
        );
    }

    /** @return array{0: bool, 1: int, 2: bool} */
    private static function verifyBoundQuoteTarget(PDO $crmPdo, string $quotesTable, int $boundId): array
    {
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
        ?int $crmCompanyId,
    ): array {
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `quote_number`, `company_id`, `is_shared`, `special_access` '
            . "FROM `{$quotesTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $candId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['special_access'] ?? 0) !== 1) {
            return [false, 0, false];
        }
        $companyOk = $crmCompanyId === null || (int) ($row['company_id'] ?? 0) === $crmCompanyId;
        $sharedMatch = (int) ($row['is_shared'] ?? 0) === 1
            && (string) ($row['quote_number'] ?? '') === $quoteNo
            && $companyOk;

        return $sharedMatch ? [true, $candId, true] : [false, 0, false];
    }
}
