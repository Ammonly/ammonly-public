<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * Dedicated SQL Reader for Storefront Public Product Q&A (`fetchPublicProductFaq`).
 *
 * Reads PII-free `mod_public_product_faq_records` on `On-Demand` tiers (never touching
 * private `mod_product_chats_records`), falling back to legacy joined Q&A only in `Persistent` mode.
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Infrastructure\Repository
 */
final readonly class SqlCmsPublicProductFaqReader
{
    private const string DAY_START_SUFFIX = ' 00:00:00';
    private const string DAY_END_SUFFIX = ' 23:59:59';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    /**
     * @return list<array{question: string, answer: string, author_name: string, answered_at: string}>
     */
    public function fetchPublicProductFaq(int $productId, int $limit = 10): array
    {
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        if ($prodCols === []) {
            return [];
        }

        $safeLimit = max(1, min(100, $limit));
        $mode = strtolower(trim(RuntimeSettingResolver::getString(
            'cms.faq_author_display_mode',
            $this->pdo,
            $this->tablePrefix,
            'anonymous'
        )));
        $dedicated = $this->tryFetchFromDedicatedFaqTable($productId, $safeLimit, $prodCols, $mode);

        return $dedicated ?? $this->fetchFromPersistentChatsFallback($productId, $safeLimit, $prodCols, $mode);
    }

    /**
     * @param array<string, mixed> $prodCols
     * @return list<array{question: string, answer: string, author_name: string, answered_at: string}>|null
     */
    private function tryFetchFromDedicatedFaqTable(
        int $productId,
        int $safeLimit,
        array $prodCols,
        string $mode,
    ): ?array {
        $faqTable = $this->tablePrefix . 'mod_public_product_faq_records';
        $hasFaqTable = SqlTableSchemaHelper::tableExists($this->pdo, $faqTable);
        $tier = CmsTierContext::tier($this->tablePrefix);
        $isOnDemand = (new TierResidencyPolicy($this->pdo))->isOnDemandTier($tier, $this->pdo);
        if (!$hasFaqTable) {
            return $isOnDemand ? [] : null;
        }

        [$saleClause, $dateBinds] = $this->buildProductSaleWindowClause($prodCols);
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $stmt = $this->pdo->prepare(
            'SELECT f.`author_initials`, f.`question`, f.`answer`, f.`answered_at` '
            . "FROM `{$faqTable}` f JOIN `{$productsTable}` p ON p.`id` = f.`product_id` "
            . "WHERE f.`product_id` = :pid AND f.`special_access` = 1{$saleClause} "
            . 'ORDER BY f.`id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':pid', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        foreach ($dateBinds as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rawRows === [] && !$isOnDemand) {
            return null;
        }

        $rows = [];
        foreach ($rawRows as $row) {
            $rows[] = [
                'author_name' => $mode === 'initials' ? trim((string) ($row['author_initials'] ?? '')) : '',
                'question'    => (string) ($row['question'] ?? ''),
                'answer'      => (string) ($row['answer'] ?? ''),
                'answered_at' => (string) ($row['answered_at'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $prodCols
     * @return list<array{question: string, answer: string, author_name: string, answered_at: string}>
     */
    private function fetchFromPersistentChatsFallback(
        int $productId,
        int $safeLimit,
        array $prodCols,
        string $mode,
    ): array {
        $chatsTable = $this->tablePrefix . 'mod_product_chats_records';
        $messagesTable = $this->tablePrefix . 'mod_product_chat_messages_records';
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $chatCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $chatsTable);
        $chatAccess = isset($chatCols['special_access']) ? ' AND c.`special_access` = 1' : '';
        [$saleClause, $dateBinds] = $this->buildProductSaleWindowClause($prodCols);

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
            . "WHERE c.`product_id` = :pid{$chatAccess}{$saleClause} "
            . "AND m_a.`sender_type` = 'agent' AND m_a.`is_public_faq` = 1 "
            . 'ORDER BY m_a.`id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':pid', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        foreach ($dateBinds as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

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

    /**
     * @param array<string, mixed> $prodCols
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildProductSaleWindowClause(array $prodCols): array
    {
        $clause = '';
        $binds = [];
        if (isset($prodCols['is_for_sale'])) {
            $clause .= ' AND p.`is_for_sale` = 1';
        }
        if (isset($prodCols['special_access'])) {
            $clause .= ' AND p.`special_access` = 1';
        }
        $today = gmdate('Y-m-d');
        if (isset($prodCols['sale_start_date'])) {
            $clause .= ' AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :p_today_end)';
            $binds[':p_today_end'] = $today . self::DAY_END_SUFFIX;
        }
        if (isset($prodCols['sale_end_date'])) {
            $clause .= ' AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :p_today_start)';
            $binds[':p_today_start'] = $today . self::DAY_START_SUFFIX;
        }

        return [$clause, $binds];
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
}
