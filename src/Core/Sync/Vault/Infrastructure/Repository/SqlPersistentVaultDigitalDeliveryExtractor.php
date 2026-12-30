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
 * Extracts customer-scoped digital license deliveries on `Persistent` tiers either from a dedicated
 * `digitals` / `digital_deliveries` table or from `sold_items` rows (`item_type = 'digital'`).
 */
final readonly class SqlPersistentVaultDigitalDeliveryExtractor
{
    private const string SQL_SPECIAL_ACCESS_AND = '`special_access` = 1 AND ';
    private const string DEFAULT_DIGITAL_NAME = 'Digital License';

    public function __construct(private PDO $pdo) {}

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
        [$table, $srcMod, $cols] = $this->resolveDigitalDeliveriesTable($persistentTier);
        [$predicates, $params] = $this->buildDigitalOwnershipPredicates($cols, $cleanEmail, $sourceOrderIds);
        if ($cols === [] || $predicates === []) {
            return $this->extractDigitalSoldItems(
                $persistentTier,
                $sourceActorId,
                $sourceOrderIds,
                $orderNoById,
                $limit
            );
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $sa = isset($cols['special_access']) ? self::SQL_SPECIAL_ACCESS_AND : '';
        $orSql = implode(' OR ', $predicates);
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quoted} WHERE {$sa}({$orSql}) ORDER BY `id` DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute($params);

        return $this->mapDigitalDeliveryRows($stmt->fetchAll(PDO::FETCH_ASSOC), $srcMod, $sourceActorId, $orderNoById);
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private function resolveDigitalDeliveriesTable(AppTier $tier): array
    {
        $table = $tier->moduleTable('digitals');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols !== []) {
            return [$table, 'digitals', $cols];
        }
        $fallback = $tier->moduleTable('digital_deliveries');

        return [$fallback, 'digital_deliveries', SqlTableSchemaHelper::getTableColumns($this->pdo, $fallback)];
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<int>            $sourceOrderIds
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function buildDigitalOwnershipPredicates(array $cols, string $cleanEmail, array $sourceOrderIds): array
    {
        [$predicates, $params] = [[], []];
        foreach (['recipient_email', 'contact_email', 'email'] as $emCol) {
            if (isset($cols[$emCol])) {
                $predicates[] = 'LOWER(' . SqlIdentifierValidator::quote($emCol) . ') = ?';
                $params[] = $cleanEmail;
            }
        }
        if (isset($cols['order_id']) && $sourceOrderIds !== []) {
            $ph = implode(', ', array_fill(0, count($sourceOrderIds), '?'));
            $predicates[] = "`order_id` IN ({$ph})";
            $params = array_merge($params, $sourceOrderIds);
        }

        return [$predicates, $params];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, string>         $orderNoById
     * @return list<array{
     *     target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     * }>
     */
    private function mapDigitalDeliveryRows(array $rows, string $srcMod, int $actorId, array $orderNoById): array
    {
        $out = [];
        foreach ($rows as $row) {
            $srcId = (int) ($row['id'] ?? 0);
            if ($srcId <= 0) {
                continue;
            }
            $srcOrderId = (int) ($row['order_id'] ?? 0);
            unset($row['id'], $row['order_id'], $row['contact_id'], $row['company_id']);
            $row['digital_name'] ??= $row['name'] ?? ($row['title'] ?? self::DEFAULT_DIGITAL_NAME);
            $row['customer_id'] = $actorId;
            if ($srcOrderId > 0 && isset($orderNoById[$srcOrderId])) {
                $row['_order_number'] = $orderNoById[$srcOrderId];
            }
            $out[] = [
                'target_module' => 'digital_deliveries', 'source_module' => $srcMod,
                'source_record_id' => $srcId, 'record' => $row,
            ];
        }

        return $out;
    }

    /**
     * @param list<int>          $sourceOrderIds
     * @param array<int, string> $orderNoById
     * @return list<array{
     *     target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     * }>
     */
    private function extractDigitalSoldItems(
        AppTier $tier,
        int $actorId,
        array $sourceOrderIds,
        array $orderNoById,
        int $limit,
    ): array {
        $table = $tier->moduleTable('sold_items');
        $cols = $sourceOrderIds !== [] ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if (!isset($cols['id'], $cols['order_id'], $cols['item_type'])) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $ph = implode(', ', array_fill(0, count($sourceOrderIds), '?'));
        $sa = isset($cols['special_access']) ? self::SQL_SPECIAL_ACCESS_AND : '';
        $digPred = isset($cols['digital_id'])
            ? "(`item_type` = 'digital' OR `digital_id` IS NOT NULL)"
            : "`item_type` = 'digital'";
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quoted} WHERE {$sa}{$digPred} AND `order_id` IN ({$ph}) "
            . 'ORDER BY `id` DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(array_values($sourceOrderIds));

        return $this->mapSoldDigitalRows($stmt->fetchAll(PDO::FETCH_ASSOC), $actorId, $orderNoById);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, string>         $orderNoById
     * @return list<array{
     *     target_module: string, source_module: string, source_record_id: int, record: array<string, mixed>
     * }>
     */
    private function mapSoldDigitalRows(array $rows, int $actorId, array $orderNoById): array
    {
        $out = [];
        foreach ($rows as $row) {
            $srcId = (int) ($row['id'] ?? 0);
            $ordId = (int) ($row['order_id'] ?? 0);
            if ($srcId <= 0 || $ordId <= 0 || empty($orderNoById[$ordId])) {
                continue;
            }
            $exp = trim((string) ($row['expiry_date'] ?? ''));
            $expiresAt = null;
            if ($exp !== '') {
                $expiresAt = strlen($exp) === 10 ? $exp . ' 23:59:59' : $exp;
            }
            $name = trim((string) ($row['sold_item_name'] ?? self::DEFAULT_DIGITAL_NAME)) ?: self::DEFAULT_DIGITAL_NAME;
            $out[] = [
                'target_module' => 'digital_deliveries', 'source_module' => 'sold_items', 'source_record_id' => $srcId,
                'record' => [
                    'customer_id' => $actorId, 'digital_name' => $name,
                    'license_key' => isset($row['identifier']) ? trim((string) $row['identifier']) : null,
                    'expires_at' => $expiresAt, '_order_number' => $orderNoById[$ordId],
                ],
            ];
        }

        return $out;
    }
}
