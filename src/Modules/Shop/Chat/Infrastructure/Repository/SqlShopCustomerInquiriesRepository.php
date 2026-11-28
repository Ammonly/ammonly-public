<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Chat\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Tier 4 (`s_*`) SQL persistence and BOLA-scoped queries for Shop customer inquiries.
 */
final readonly class SqlShopCustomerInquiriesRepository
{
    private const string TABLE_CHATS = 's_mod_product_chats_records';
    private const string TABLE_MESSAGES = 's_mod_product_chat_messages_records';
    private const string TABLE_PRODUCTS = 's_mod_products_records';
    private const string TABLE_VARIANTS = 's_mod_product_variants_records';
    private const string SELECT_PREFIX = 'SELECT ';
    private const string FROM_CHATS = 'FROM `' . self::TABLE_CHATS . '` ';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function countCustomerInquiries(int $customerId): int
    {
        if ($customerId <= 0 || !$this->tableExists(self::TABLE_CHATS)) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            self::SELECT_PREFIX . 'COUNT(*) ' . self::FROM_CHATS
            . 'WHERE `customer_id` = :cid' . $this->specialAccessFilterSql('')
        );
        $stmt->execute([':cid' => $customerId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchCustomerStatusCounts(int $customerId): array
    {
        if ($customerId <= 0 || !$this->tableExists(self::TABLE_CHATS)) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            self::SELECT_PREFIX . '`status`, COUNT(*) AS `cnt` ' . self::FROM_CHATS
            . 'WHERE `customer_id` = :cid' . $this->specialAccessFilterSql('') . ' '
            . 'GROUP BY `status`'
        );
        $stmt->execute([':cid' => $customerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchCustomerInquiries(int $customerId, int $safeLimit, int $safeOffset): array
    {
        if ($customerId <= 0 || !$this->tableExists(self::TABLE_CHATS)) {
            return [];
        }

        $hasProducts = $this->tableExists(self::TABLE_PRODUCTS);
        $hasVariants = $this->tableExists(self::TABLE_VARIANTS);
        $hasMessages = $this->tableExists(self::TABLE_MESSAGES);

        $selectCols = $this->buildInquirySelectColumns('c', $hasProducts, $hasVariants, $hasMessages);
        $joins = $this->buildInquiryJoins($hasProducts, $hasVariants);

        $sql = self::SELECT_PREFIX . implode(', ', $selectCols) . ' '
            . self::FROM_CHATS . 'c '
            . $joins
            . 'WHERE c.`customer_id` = :cid' . $this->specialAccessFilterSql('c.') . ' '
            . 'ORDER BY COALESCE(c.`last_message_at`, c.`created_at`) DESC, c.`id` DESC '
            . 'LIMIT ' . $safeLimit . ' OFFSET ' . $safeOffset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $customerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchCustomerInquiryDetail(int $customerId, int $inquiryId): ?array
    {
        if ($customerId <= 0 || $inquiryId <= 0 || !$this->tableExists(self::TABLE_CHATS)) {
            return null;
        }

        $hasProducts = $this->tableExists(self::TABLE_PRODUCTS);
        $hasVariants = $this->tableExists(self::TABLE_VARIANTS);
        $hasMessages = $this->tableExists(self::TABLE_MESSAGES);

        $selectCols = $this->buildInquirySelectColumns('c', $hasProducts, $hasVariants, $hasMessages);
        $joins = $this->buildInquiryJoins($hasProducts, $hasVariants);

        $sql = self::SELECT_PREFIX . implode(', ', $selectCols) . ' '
            . self::FROM_CHATS . 'c '
            . $joins
            . 'WHERE c.`id` = :id AND c.`customer_id` = :cid'
            . $this->specialAccessFilterSql('c.') . ' LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $inquiryId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $row['messages'] = $hasMessages ? $this->fetchThreadMessages($inquiryId) : [];

        return $row;
    }

    public function updateThreadStatusAndActivity(
        int $customerId,
        int $inquiryId,
        string $status,
        string $timestamp
    ): void {
        $setParts = ['`status` = :st', '`last_message_at` = :now'];
        $params = [':st' => $status, ':now' => $timestamp, ':id' => $inquiryId, ':cid' => $customerId];
        if ($this->hasChatColumn('updated_at')) {
            $setParts[] = '`updated_at` = :upd';
            $params[':upd'] = $timestamp;
        }

        $upd = $this->pdo->prepare(
            'UPDATE `' . self::TABLE_CHATS . '` SET ' . implode(', ', $setParts)
            . ' WHERE `id` = :id AND `customer_id` = :cid'
        );
        $upd->execute($params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchThreadMessages(int $inquiryId): array
    {
        $stmt = $this->pdo->prepare(
            self::SELECT_PREFIX . '`id`, `chat_id`, `sender_type`, `sender_name`, `sender_user_id`, '
            . '`message`, `is_public_faq`, `created_at` '
            . 'FROM `' . self::TABLE_MESSAGES . '` '
            . 'WHERE `chat_id` = :cid ORDER BY `id` ASC'
        );
        $stmt->execute([':cid' => $inquiryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function tableExists(string $table): bool
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }

        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name LIMIT 1"
        );
        $stmt->execute([':name' => $table]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<string>
     */
    private function buildInquirySelectColumns(
        string $alias,
        bool $hasProducts,
        bool $hasVariants,
        bool $hasMessages
    ): array {
        return array_merge(
            $this->buildCoreSelectColumns($alias),
            $this->buildProductSelectColumns($hasProducts),
            $this->buildVariantSelectColumns($hasVariants),
            $this->buildMessageSelectColumns($alias, $hasMessages)
        );
    }

    /**
     * @return list<string>
     */
    private function buildCoreSelectColumns(string $alias): array
    {
        return [
            $alias . '.`id`',
            $this->hasChatColumn('inquiry_number') ? $alias . '.`inquiry_number`' : 'NULL AS `inquiry_number`',
            $alias . '.`thread_token`',
            $alias . '.`product_id`',
            $this->hasChatColumn('variant_id') ? $alias . '.`variant_id`' : 'NULL AS `variant_id`',
            $alias . '.`customer_id`',
            $alias . '.`customer_email`',
            $alias . '.`customer_name`',
            $alias . '.`subject`',
            $this->hasChatColumn('source') ? $alias . '.`source`' : "'shop_pdp' AS `source`",
            $alias . '.`status`',
            $alias . '.`last_message_at`',
            $alias . '.`created_at`',
        ];
    }

    /**
     * @return list<string>
     */
    private function buildProductSelectColumns(bool $hasProducts): array
    {
        $slugExpr = $hasProducts && $this->hasColumn(self::TABLE_PRODUCTS, 'slug')
            ? 'p.`slug` AS `product_slug`'
            : 'NULL AS `product_slug`';
        $thumbExpr = $hasProducts && $this->hasColumn(self::TABLE_PRODUCTS, 'thumbnail_url')
            ? 'p.`thumbnail_url` AS `product_thumbnail`'
            : 'NULL AS `product_thumbnail`';

        return [
            $hasProducts ? 'p.`product_name` AS `product_name`' : 'NULL AS `product_name`',
            $slugExpr,
            $thumbExpr,
        ];
    }

    /**
     * @return list<string>
     */
    private function buildVariantSelectColumns(bool $hasVariants): array
    {
        $variantCol = 'NULL';
        if ($hasVariants && $this->hasColumn(self::TABLE_VARIANTS, 'variant_name')) {
            $variantCol = 'v.`variant_name`';
        } elseif ($hasVariants && $this->hasColumn(self::TABLE_VARIANTS, 'name')) {
            $variantCol = 'v.`name`';
        }

        $skuExpr = 'NULL AS `variant_sku`';
        if ($hasVariants && $this->hasColumn(self::TABLE_VARIANTS, 'variant_sku')) {
            $skuExpr = 'v.`variant_sku` AS `variant_sku`';
        } elseif ($hasVariants && $this->hasColumn(self::TABLE_VARIANTS, 'sku')) {
            $skuExpr = 'v.`sku` AS `variant_sku`';
        }

        return [$variantCol . ' AS `variant_name`', $skuExpr];
    }

    /**
     * @return list<string>
     */
    private function buildMessageSelectColumns(string $alias, bool $hasMessages): array
    {
        if (!$hasMessages) {
            return ['0 AS `message_count`', 'NULL AS `last_message_preview`'];
        }

        return [
            '(SELECT COUNT(*) FROM `' . self::TABLE_MESSAGES . '` m '
                . 'WHERE m.`chat_id` = ' . $alias . '.`id`) AS `message_count`',
            '(SELECT m2.`message` FROM `' . self::TABLE_MESSAGES . '` m2 '
                . 'WHERE m2.`chat_id` = ' . $alias . '.`id` ORDER BY m2.`id` DESC LIMIT 1) AS `last_message_preview`',
        ];
    }

    private function buildInquiryJoins(bool $hasProducts, bool $hasVariants): string
    {
        $joins = '';
        if ($hasProducts) {
            $joins .= 'LEFT JOIN `' . self::TABLE_PRODUCTS . '` p ON p.`id` = c.`product_id` ';
        }
        if ($hasVariants && $this->hasChatColumn('variant_id')) {
            $joins .= 'LEFT JOIN `' . self::TABLE_VARIANTS . '` v ON v.`id` = c.`variant_id` ';
        }

        return $joins;
    }

    private function specialAccessFilterSql(string $prefix): string
    {
        if (!$this->hasChatColumn('special_access')) {
            return '';
        }

        return ' AND COALESCE(' . $prefix . '`special_access`, 1) = 1';
    }

    private function hasChatColumn(string $column): bool
    {
        return $this->hasColumn(self::TABLE_CHATS, $column);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column);
    }
}
