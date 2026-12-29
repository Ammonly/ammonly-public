<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Reviews\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Reviews\Application\DTO\CmsSubmitReviewDto;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL repository for Tier 4 product reviews (`s_mod_reviews_records`).
 *
 * Enforces single-review uniqueness inside a transaction, rejects refunded/cancelled/blocked orders,
 * and clamps pagination limits safely.
 */
final readonly class SqlCmsReviewRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function hasCustomerReviewed(int $productId, int $customerId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM ' . $this->quotedReviewsTable()
            . ' WHERE `product_id` = :pid AND `customer_id` = :cid LIMIT 1'
        );
        $stmt->execute([':pid' => $productId, ':cid' => $customerId]);

        return $stmt->fetch() !== false;
    }

    public function findVerifiedOrderIdForReview(int $productId, int $customerId): ?int
    {
        $ordersTable = $this->tablePrefix . 'mod_orders_records';
        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $ownerCol = isset($ordCols['customer_id']) && !isset($ordCols['user_id']) ? '`customer_id`' : '`user_id`';
        $accessCond = isset($ordCols['special_access']) ? ' AND o.`special_access` = 1' : '';

        $sql = 'SELECT o.`id` AS order_id '
            . "FROM `{$ordersTable}` o "
            . "JOIN `{$this->tablePrefix}mod_order_items_records` oi ON oi.`order_id` = o.`id` "
            . "WHERE o.{$ownerCol} = :cid "
            . 'AND oi.`product_id` = :pid '
            . "AND COALESCE(o.`status`, '') NOT IN ('cancelled', 'refunded') "
            . "AND (o.`payment_status` = 'paid' OR o.`status` IN ('completed', 'delivered', 'shipped'))"
            . $accessCond . ' '
            . 'ORDER BY o.`id` DESC LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $customerId, ':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (int) $row['order_id'] : null;
    }

    /**
     * @return array<int, int>
     */
    public function fetchRatingDistribution(int $productId): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->reviewsTable());
        $accessCond = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `rating`, COUNT(*) AS cnt FROM ' . $this->quotedReviewsTable()
            . " WHERE `product_id` = :pid AND `status` = 'approved'{$accessCond} GROUP BY `rating`"
        );
        $stmt->execute([':pid' => $productId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($rows as $row) {
            $rating = (int) $row['rating'];
            if (isset($distribution[$rating])) {
                $distribution[$rating] = (int) $row['cnt'];
            }
        }

        return $distribution;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchApprovedReviews(int $productId, int $limit = 20, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->reviewsTable());
        $accessCond = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';

        $stmt = $this->pdo->prepare(
            'SELECT `id`, `rating`, `author_name`, `title`, `content`, `pros`, `cons`, '
            . '`seller_reply`, `seller_reply_at`, `verified_purchase`, `created_at` '
            . 'FROM ' . $this->quotedReviewsTable()
            . " WHERE `product_id` = :pid AND `status` = 'approved'{$accessCond} "
            . 'ORDER BY `id` DESC LIMIT :lim OFFSET :off'
        );
        $stmt->bindValue(':pid', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array{first_name?: mixed, last_name?: mixed, email?: mixed}|null
     */
    public function findCustomerProfile(int $customerId): ?array
    {
        $usersTable = $this->tablePrefix . 'mod_users_records';
        $table = SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) !== []
            ? "`{$usersTable}`"
            : "`{$this->tablePrefix}mod_customer_records`";
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `first_name`, `last_name`, `email` FROM {$table} WHERE `id` = :cid LIMIT 1"
            );
            $stmt->execute([':cid' => $customerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('SqlCmsReviewRepository::findCustomerProfile failed: ' . $e->getMessage());
            return null;
        }
    }

    public function insertReviewTransactionally(
        CmsSubmitReviewDto $dto,
        int $orderId,
        string $author,
        string $initialStatus = 'pending'
    ): int {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $cleanTitle = $this->sanitizeOptionalText($dto->title, 190);
        $cleanPros = $this->sanitizeOptionalText($dto->pros, 255);
        $cleanCons = $this->sanitizeOptionalText($dto->cons, 255);
        $effStatus = in_array($initialStatus, ['approved', 'pending', 'rejected', 'hidden'], true)
            ? $initialStatus
            : 'pending';
        $isAppr = $effStatus === 'approved' ? 1 : 0;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_reviews_records');
        $apprCol = isset($cols['is_approved']) ? ', `is_approved`' : '';
        $apprVal = isset($cols['is_approved']) ? ', :is_appr' : '';

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($this->hasCustomerReviewed($dto->productId, $dto->customerId)) {
                throw new InvalidArgumentException('You have already submitted a review for this product.');
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO ' . $this->quotedReviewsTable() . ' '
                . '(`product_id`, `customer_id`, `order_id`, `rating`, `author_name`, `title`, '
                . '`content`, `pros`, `cons`, `status`, `verified_purchase`, `created_at`, `updated_at`'
                . $apprCol . ') '
                . 'VALUES (:pid, :cid, :oid, :rating, :author, :title, :content, :pros, :cons, '
                . ':status, 1, :created, :updated' . $apprVal . ')'
            );
            $params = [
                ':pid'     => $dto->productId,
                ':cid'     => $dto->customerId,
                ':oid'     => $orderId,
                ':rating'  => $dto->rating,
                ':author'  => $author,
                ':title'   => $cleanTitle,
                ':content' => trim($dto->content),
                ':pros'    => $cleanPros,
                ':cons'    => $cleanCons,
                ':status'  => $effStatus,
                ':created' => $now,
                ':updated' => $now,
            ];
            if (isset($cols['is_approved'])) {
                $params[':is_appr'] = $isAppr;
            }
            $stmt->execute($params);
            $id = (int) $this->pdo->lastInsertId();
            if ($startedTx) {
                $this->pdo->commit();
            }

            return $id;
        } catch (PDOException $e) {
            $this->rollbackIfStarted($startedTx);
            if ((string) $e->getCode() === '23000') {
                throw new InvalidArgumentException('You have already submitted a review for this product.', 0, $e);
            }
            throw $e;
        } catch (\Exception $e) {
            $this->rollbackIfStarted($startedTx);
            throw $e;
        }
    }

    private function sanitizeOptionalText(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLength) : null;
    }

    private function rollbackIfStarted(bool $startedTx): void
    {
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function reviewsTable(): string
    {
        return $this->tablePrefix . 'mod_reviews_records';
    }

    private function quotedReviewsTable(): string
    {
        return '`' . $this->reviewsTable() . '`';
    }
}
