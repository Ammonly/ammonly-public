<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persistence adapter reading and writing Storefront product reviews and CRM Marketing `#104 reviews` records.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopReviewSyncRepository
{
    private const string SELECT_ID_PREFIX = 'SELECT `id` FROM `';

    public function __construct(
        PDO $pdo,
        private SqlShopSalesSyncSchemaInspector $schema,
    ) {
        unset($pdo);
    }

    private static function shopReviewsTable(): string
    {
        return AppTier::shop()->moduleTable('reviews');
    }

    private static function crmReviewsTable(): string
    {
        return AppTier::crm()->moduleTable('reviews');
    }

    public function canAccessShop(): bool
    {
        return $this->schema->tableExists(self::shopReviewsTable());
    }

    public function canAccessCrm(): bool
    {
        return $this->schema->tableExists(self::crmReviewsTable());
    }

    /** @return array<string, mixed>|null */
    public function findShopReviewById(int $reviewId): ?array
    {
        if ($reviewId <= 0 || !$this->canAccessShop()) {
            return null;
        }
        $wanted = [
            'id', 'product_id', 'service_id', 'customer_id', 'order_id', 'crm_review_id',
            'author_name', 'rating', 'title', 'headline', 'content', 'pros', 'cons',
            'status', 'seller_reply', 'seller_reply_at', 'verified_purchase',
            'is_approved', 'is_verified_buyer', 'special_access', 'created_at', 'updated_at',
        ];

        return $this->fetchSingleRow(self::shopReviewsTable(), $wanted, '`id` = :id', [':id' => $reviewId]);
    }

    /** @return array<string, mixed>|null */
    public function findCrmReviewById(int $crmReviewId): ?array
    {
        if ($crmReviewId <= 0 || !$this->canAccessCrm()) {
            return null;
        }
        $wanted = [
            'id', 'review_number', 'title', 'review_status', 'review_source', 'rating',
            'author_name', 'author_email', 'content', 'pros', 'cons', 'seller_reply',
            'seller_reply_at', 'is_verified_purchase', 'contact_id', 'company_id',
            'product_id', 'service_id', 'order_id', 'shop_review_id', 'shared_with',
            'is_shared', 'special_access', 'status', 'owner', 'created_by', 'created_at', 'updated_at',
        ];

        return $this->fetchSingleRow(self::crmReviewsTable(), $wanted, '`id` = :id', [':id' => $crmReviewId]);
    }

    public function findCrmReviewIdByShopId(int $shopReviewId): ?int
    {
        if (
            $shopReviewId <= 0
            || !$this->canAccessCrm()
            || !$this->schema->hasColumn(self::crmReviewsTable(), 'shop_review_id')
        ) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::crmReviewsTable())->prepare(
            self::SELECT_ID_PREFIX . self::crmReviewsTable() . '` WHERE `shop_review_id` = :sid LIMIT 1'
        );
        $stmt->execute([':sid' => $shopReviewId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    public function findShopReviewIdByCrmId(int $crmReviewId): ?int
    {
        if (
            $crmReviewId <= 0
            || !$this->canAccessShop()
            || !$this->schema->hasColumn(self::shopReviewsTable(), 'crm_review_id')
        ) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::shopReviewsTable())->prepare(
            self::SELECT_ID_PREFIX . self::shopReviewsTable() . '` WHERE `crm_review_id` = :cid LIMIT 1'
        );
        $stmt->execute([':cid' => $crmReviewId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /** @param array<string, mixed> $data */
    public function upsertCrmReview(array $data, ?int $existingCrmId = null): int
    {
        return $this->schema->upsertRow(self::crmReviewsTable(), $data, $existingCrmId);
    }

    /** @param array<string, mixed> $data */
    public function upsertShopReview(array $data, ?int $existingShopId = null): int
    {
        return $this->schema->upsertRow(self::shopReviewsTable(), $data, $existingShopId);
    }

    /** @return list<int> */
    public function findUnsyncedShopReviewIds(int $limit = 50): array
    {
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopReviewsTable(), 'crm_review_id')) {
            return [];
        }
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->schema->pdoForTable(self::shopReviewsTable())->query(
            self::SELECT_ID_PREFIX . self::shopReviewsTable() . '`'
            . ' WHERE (`crm_review_id` IS NULL OR `crm_review_id` = 0)'
            . ' AND COALESCE(`special_access`, 1) = 1'
            . ' ORDER BY `id` ASC LIMIT ' . $safeLimit
        );

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /** @return list<int> */
    public function findLinkedCrmReviewIds(int $limit = 50): array
    {
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopReviewsTable(), 'crm_review_id')) {
            return [];
        }
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->schema->pdoForTable(self::shopReviewsTable())->query(
            'SELECT `crm_review_id` FROM `' . self::shopReviewsTable() . '`'
            . ' WHERE `crm_review_id` IS NOT NULL AND `crm_review_id` > 0'
            . ' GROUP BY `crm_review_id` ORDER BY MAX(`id`) DESC LIMIT ' . $safeLimit
        );

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /**
     * @param list<string>         $wanted
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchSingleRow(string $table, array $wanted, string $where, array $params): ?array
    {
        $cols = $this->intersectColumnSql($table, $wanted);
        if ($cols === '') {
            return null;
        }
        $stmt = $this->schema->pdoForTable($table)->prepare("SELECT {$cols} FROM `{$table}` WHERE {$where} LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $wanted */
    private function intersectColumnSql(string $table, array $wanted): string
    {
        $existing = array_values(array_intersect($wanted, $this->schema->getColumns($table)));

        return implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $existing));
    }
}
