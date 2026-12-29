<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persistence adapter reading and writing CMS product reviews and Workspace Reviews records.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsReviewSyncRepository
{
    private const string SELECT_ID_PREFIX = 'SELECT `id` FROM `';

    public function __construct(
        PDO $pdo,
        private SqlCmsSalesSyncSchemaInspector $schema,
    ) {
        unset($pdo);
    }

    private static function shopReviewsTable(): string
    {
        return AppTier::cms()->moduleTable('reviews');
    }

    private static function crmReviewsTable(): string
    {
        return AppTier::workspace()->moduleTable('reviews');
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
            'id', 'product_id', 'service_id', 'customer_id', 'order_id',
            'author_name', 'rating', 'title', 'headline', 'content', 'pros', 'cons',
            'verified_purchase', 'is_verified_buyer', 'is_approved', 'status',
            'seller_reply', 'seller_reply_at', 'special_access', 'created_at', 'updated_at',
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
            'author_name', 'author_email', 'content', 'pros', 'cons',
            'seller_reply', 'seller_reply_at', 'is_verified_purchase', 'contact_id', 'company_id',
            'product_id', 'service_id', 'order_id', 'shared_with',
            'is_shared', 'special_access', 'status', 'owner', 'created_by',
        ];

        return $this->fetchSingleRow(self::crmReviewsTable(), $wanted, '`id` = :id', [':id' => $crmReviewId]);
    }

    public function findCrmReviewIdByShopId(int $shopReviewId): ?int
    {
        if ($shopReviewId <= 0 || !$this->canAccessCrm()) {
            return null;
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->resolveTargetId('cms', 'cms_reviews', $shopReviewId, 'workspace', 'reviews');
    }

    public function findShopReviewIdByCrmId(int $crmReviewId): ?int
    {
        if ($crmReviewId <= 0 || !$this->canAccessShop()) {
            return null;
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->resolveTargetId('workspace', 'reviews', $crmReviewId, 'cms', 'cms_reviews');
    }

    /** @param array<string, mixed> $data */
    public function upsertCrmReview(array $data, ?int $existingCrmId = null): int
    {
        return $this->schema->upsertRow(self::crmReviewsTable(), $data, $existingCrmId);
    }

    /** @param array<string, mixed> $data */
    public function upsertShopReview(array $data, ?int $existingShopId = null): int
    {
        return $data !== []
            ? $this->schema->upsertRow(self::shopReviewsTable(), $data, $existingShopId)
            : (int) $existingShopId;
    }

    /** @return list<int> */
    public function findUnsyncedShopReviewIds(int $limit = 50): array
    {
        if (!$this->canAccessShop()) {
            return [];
        }
        $table = self::shopReviewsTable();
        $conds = ['COALESCE(`special_access`, 1) = 1'];
        $map = (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->buildUnmappedSourceClause("`{$table}`.`id`", 'cms', 'cms_reviews', 'workspace', 'reviews');
        if ($map !== null) {
            $conds[] = $map['sql'];
        }
        $stmt = $this->schema->getPdo()->prepare(
            self::SELECT_ID_PREFIX . $table . '` WHERE ' . implode(' AND ', $conds)
            . ' ORDER BY `id` ASC LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute($map['params'] ?? []);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> */
    public function findLinkedCrmReviewIds(int $limit = 50): array
    {
        if (!$this->canAccessShop()) {
            return [];
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->findLinkedTargetIds('cms', 'cms_reviews', 'workspace', 'reviews', max(1, min(200, $limit)));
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
        $stmt = $this->schema->getPdo()->prepare("SELECT {$cols} FROM `{$table}` WHERE {$where} LIMIT 1");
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
