<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Chat\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Chat\Domain\Repository\ShopProductChatRepositoryInterface;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\User\Infrastructure\Repository\SqlUserColumnCapabilityInspector;
use PDO;
use PDOException;

/**
 * SQL implementation of `ShopProductChatRepositoryInterface` for `s_mod_product_chats_records`.
 *
 * @package App\Modules\Shop\Chat\Infrastructure\Repository
 */
final readonly class SqlShopProductChatRepository implements ShopProductChatRepositoryInterface
{
    private const string SQL_FROM_PREFIX = 'FROM `';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /**
     * {@inheritdoc}
     */
    public function createThreadWithInitialMessage(
        string $threadToken,
        ?int $productId,
        array $sender,
        string $subject,
        string $message,
        string $timestamp
    ): array {
        $customerId = $sender['customer_id'];
        $senderName = mb_substr($sender['name'], 0, 128);
        $this->pdo->beginTransaction();
        try {
            $chatId = $this->insertChatRow($threadToken, $productId, $sender, $subject, $timestamp, $senderName);
            $inquiryNumber = SqlShopCheckoutLogisticsRepository::allocateDocumentNumber(
                $this->pdo,
                'inquiries',
                $chatId
            );
            if ($this->hasChatColumn('inquiry_number')) {
                $upd = $this->pdo->prepare(
                    'UPDATE `' . $this->chatsTable() . '` SET `inquiry_number` = :inq WHERE `id` = :id'
                );
                $upd->execute([':inq' => $inquiryNumber, ':id' => $chatId]);
            }

            $messageId = $this->insertCustomerMessageRow($chatId, $senderName, $customerId, $message, $timestamp);
            $this->pdo->commit();

            return [
                'chat_id' => $chatId, 'thread_token' => $threadToken,
                'message_id' => $messageId, 'inquiry_number' => $inquiryNumber,
            ];
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            throw $e;
        }
    }

    /** Inserts a customer message row, attaching `sync_uuid` when supported by schema. */
    public function insertCustomerMessageRow(
        int $chatId, string $senderName, ?int $senderUserId, string $message, string $timestamp
    ): int {
        $messagesTable = $this->messagesTable();
        $hasUuid = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $messagesTable, 'sync_uuid');
        $uuidCol = $hasUuid ? ', `sync_uuid`' : '';
        $uuidVal = $hasUuid ? ', :sync_uuid' : '';

        $insertMsg = $this->pdo->prepare(
            "INSERT INTO `{$messagesTable}` "
            . '(`chat_id`, `sender_type`, `sender_name`, `sender_user_id`, '
            . '`message`, `is_public_faq`, `created_at`' . $uuidCol . ') '
            . 'VALUES (:cid, \'customer\', :sname, :suid, :msg, 0, :now' . $uuidVal . ')'
        );
        $params = [
            ':cid' => $chatId, ':sname' => mb_substr($senderName, 0, 128),
            ':suid' => $senderUserId, ':msg' => $message, ':now' => $timestamp,
        ];
        if ($hasUuid) { $params[':sync_uuid'] = self::generateUuidV4(); }
        $insertMsg->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveChatByToken(string $threadToken, int $productId = 0): ?array
    {
        $accessCond = $this->hasChatColumn('special_access') ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `product_id`, `customer_name`, `customer_id`, `status` '
            . self::SQL_FROM_PREFIX . $this->chatsTable() . '` '
            . "WHERE `thread_token` = :token{$accessCond} LIMIT 1"
        );
        $stmt->execute([':token' => $threadToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || ($productId > 0 && (int) $row['product_id'] !== $productId)) {
            return null;
        }

        return $row;
    }

    public function appendCustomerMessageTransactionally(
        int $chatId,
        string $senderName,
        ?int $senderUserId,
        string $message,
        string $timestamp
    ): int {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $messageId = $this->insertCustomerMessageRow($chatId, $senderName, $senderUserId, $message, $timestamp);
            $upd = $this->pdo->prepare(
                'UPDATE `' . $this->chatsTable() . '` '
                . "SET `status` = 'open', `last_message_at` = :last_at, `updated_at` = :updated_at "
                . 'WHERE `id` = :id'
            );
            $upd->execute([':last_at' => $timestamp, ':updated_at' => $timestamp, ':id' => $chatId]);
            if ($startedTx) {
                $this->pdo->commit();
            }

            return $messageId;
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{chat: array<string, mixed>, messages: list<array<string, mixed>>}|null
     */
    public function findThreadWithMessages(string $threadToken, int $productId = 0): ?array
    {
        $inqCol = $this->hasChatColumn('inquiry_number') ? 'c.`inquiry_number`, ' : '';
        $accessCond = $this->hasChatColumn('special_access') ? ' AND c.`special_access` = 1' : '';
        $chatStmt = $this->pdo->prepare(
            'SELECT c.`id`, c.`thread_token`, ' . $inqCol . 'c.`product_id`, c.`customer_id`, c.`customer_email`, '
            . 'c.`customer_name`, c.`subject`, c.`status`, c.`last_message_at`, c.`created_at`, p.`product_name` '
            . self::SQL_FROM_PREFIX . $this->chatsTable() . '` c '
            . 'LEFT JOIN `' . $this->productsTable() . '` p ON p.`id` = c.`product_id` '
            . "WHERE c.`thread_token` = :token{$accessCond} LIMIT 1"
        );
        $chatStmt->execute([':token' => $threadToken]);
        $chat = $chatStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($chat) || ($productId > 0 && (int) $chat['product_id'] !== $productId)) {
            return null;
        }

        $msgStmt = $this->pdo->prepare(
            'SELECT `id`, `sender_type`, `sender_name`, `message`, `is_public_faq`, `created_at` '
            . self::SQL_FROM_PREFIX . $this->messagesTable() . '` WHERE `chat_id` = :cid ORDER BY `id` ASC'
        );
        $msgStmt->execute([':cid' => (int) $chat['id']]);

        /** @var list<array<string, mixed>> $messages */
        $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

        return ['chat' => $chat, 'messages' => $messages];
    }

    /**
     * @return list<array{question: string, answer: string, author_name: string, answered_at: string}>
     */
    public function fetchPublicProductFaq(int $productId, int $limit = 10): array
    {
        $productsTable = $this->productsTable();
        $messagesTable = $this->messagesTable();
        $chatsTable = $this->chatsTable();
        $prodCols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
            $this->pdo,
            $productsTable
        );
        if ($prodCols === []) {
            return [];
        }
        $safeLimit = max(1, min(100, $limit));
        $chatAccess = $this->hasChatColumn('special_access') ? ' AND c.`special_access` = 1' : '';
        $prodForSale = isset($prodCols['is_for_sale']) ? ' AND p.`is_for_sale` = 1' : '';
        $prodAccess = isset($prodCols['special_access']) ? ' AND p.`special_access` = 1' : '';
        $today = gmdate('Y-m-d');
        $saleStart = isset($prodCols['sale_start_date'])
            ? ' AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :p_today_end)' : '';
        $saleEnd = isset($prodCols['sale_end_date'])
            ? ' AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :p_today_start)' : '';

        $stmt = $this->pdo->prepare(
            'SELECT c.`customer_name` AS author_name, m_q.`message` AS question, '
            . 'm_a.`message` AS answer, m_a.`created_at` AS answered_at '
            . "FROM `{$messagesTable}` m_a "
            . "JOIN `{$chatsTable}` c ON c.`id` = m_a.`chat_id` "
            . "JOIN `{$productsTable}` p ON p.`id` = c.`product_id` "
            . "JOIN `{$messagesTable}` m_q ON m_q.`id` = ("
            . "  SELECT MAX(q.`id`) FROM `{$messagesTable}` q "
            . "  WHERE q.`chat_id` = c.`id` AND q.`sender_type` = 'customer' AND q.`id` < m_a.`id`"
            . ') '
            . "WHERE c.`product_id` = :pid{$chatAccess}{$prodForSale}{$prodAccess}{$saleStart}{$saleEnd} "
            . "AND m_a.`sender_type` = 'agent' AND m_a.`is_public_faq` = 1 "
            . 'ORDER BY m_a.`id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':pid', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        if ($saleStart !== '') {
            $stmt->bindValue(':p_today_end', $today . ' 23:59:59');
        }
        if ($saleEnd !== '') {
            $stmt->bindValue(':p_today_start', $today . ' 00:00:00');
        }
        $stmt->execute();

        $mode = strtolower(trim(\App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver::getString(
            'shop.faq_author_display_mode',
            $this->pdo,
            $this->tablePrefix,
            'anonymous'
        )));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'author_name' => $this->formatPublicFaqAuthor((string) ($row['author_name'] ?? ''), $mode),
                'question'    => (string) ($row['question'] ?? ''),
                'answer'      => (string) ($row['answer'] ?? ''),
                'answered_at' => (string) ($row['answered_at'] ?? ''),
            ];
        }

        return $rows;
    }

    private function formatPublicFaqAuthor(string $rawAuthor, string $mode): string
    {
        $clean = trim($rawAuthor);
        if ($mode !== 'initials' || $clean === '' || str_contains($clean, '@')) {
            return '';
        }
        $parts = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = [];
        foreach (array_slice($parts, 0, 2) as $part) {
            $ch = mb_strtoupper(mb_substr($part, 0, 1));
            if ($ch !== '') {
                $initials[] = $ch . '.';
            }
        }

        return implode(' ', $initials);
    }

    public function resolveActiveProductName(int $productId): ?string
    {
        $productsTable = $this->productsTable();
        $prodCols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
            $this->pdo,
            $productsTable
        );
        if ($prodCols === []) {
            return null;
        }
        $today = gmdate('Y-m-d');
        $params = [':pid' => $productId];
        $conds = ['`id` = :pid'];
        if (isset($prodCols['is_for_sale'])) {
            $conds[] = '`is_for_sale` = 1';
        }
        if (isset($prodCols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        if (isset($prodCols['sale_start_date'])) {
            $conds[] = '(`sale_start_date` IS NULL OR `sale_start_date` <= :p_today_end)';
            $params[':p_today_end'] = $today . ' 23:59:59';
        }
        if (isset($prodCols['sale_end_date'])) {
            $conds[] = '(`sale_end_date` IS NULL OR `sale_end_date` >= :p_today_start)';
            $params[':p_today_start'] = $today . ' 00:00:00';
        }

        $stmt = $this->pdo->prepare(
            "SELECT `product_name` FROM `{$productsTable}` WHERE " . implode(' AND ', $conds) . ' LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (string) $row['product_name'] : null;
    }

    /** @param array<string, mixed> $sender */
    private function insertChatRow(
        string $threadToken, ?int $productId, array $sender, string $subject, string $timestamp, string $senderName
    ): int {
        $cols = [
            '`thread_token`', '`product_id`', '`customer_id`', '`customer_email`', '`customer_name`',
            '`subject`', '`status`', '`last_message_at`', '`created_at`', '`updated_at`',
        ];
        $vals = [
            ':token', ':pid', ':cid', ':email', ':name', ':subj', "'open'", ':last_at', ':created_at', ':updated_at',
        ];
        $params = [
            ':token' => $threadToken, ':pid' => $productId, ':cid' => $sender['customer_id'] ?? null,
            ':email' => (string) ($sender['email'] ?? ''), ':name' => $senderName, ':subj' => $subject,
            ':last_at' => $timestamp, ':created_at' => $timestamp, ':updated_at' => $timestamp,
        ];
        $optional = [
            'variant_id' => [':variant_id', isset($sender['variant_id']) ? (int) $sender['variant_id'] : null],
            'customer_first_name' => [
                ':first_name', isset($sender['first_name']) ? mb_substr((string) $sender['first_name'], 0, 100) : null,
            ],
            'customer_last_name' => [
                ':last_name', isset($sender['last_name']) ? mb_substr((string) $sender['last_name'], 0, 100) : null,
            ],
            'customer_phone' => [
                ':phone', isset($sender['phone']) ? mb_substr((string) $sender['phone'], 0, 50) : null,
            ],
            'source' => [':source', (string) ($sender['source'] ?? 'shop_pdp')],
        ];
        foreach ($optional as $col => [$param, $value]) {
            if ($this->hasChatColumn($col)) {
                $cols[] = "`{$col}`";
                $vals[] = $param;
                $params[$param] = $value;
            }
        }
        $sql = 'INSERT INTO `' . $this->chatsTable() . '` (' . implode(', ', $cols) . ') '
            . 'VALUES (' . implode(', ', $vals) . ')';
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private function hasChatColumn(string $column): bool
    {
        return SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $this->chatsTable(), $column);
    }
    private function chatsTable(): string { return $this->tablePrefix . 'mod_product_chats_records'; }
    private function messagesTable(): string { return $this->tablePrefix . 'mod_product_chat_messages_records'; }
    private function productsTable(): string { return $this->tablePrefix . 'mod_products_records'; }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
