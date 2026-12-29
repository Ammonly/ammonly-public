<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * PII-Free Public Product Q&A Projector Repository.
 *
 * Extracts public `is_public_faq = 1` Q&A items from a `Persistent` tier (`inquiries`) stripping
 * 100% of customer email, phone, and full name, and upserts them into an `On-Demand` tier's
 * `{prefix}mod_public_product_faq_records` table via `Control Plane -> On-Demand Tier` inbox sync.
 */
final readonly class SqlPublicProductFaqProjectorRepository
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * Extracts sanitized public FAQ entries from a Persistent tier's `mod_inquiries_records`.
     *
     * @return list<array<string, mixed>>
     */
    public function extractPublicFaqFromPersistentTier(AppTier $persistentTier, int $limit = 100): array
    {
        $inqTable = $persistentTier->moduleTable('inquiries');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $inqTable);
        if (!isset($cols['is_public_faq'], $cols['question_body'])) {
            return [];
        }

        $safeLimit = max(1, min(500, $limit));
        $quotedInq = SqlIdentifierValidator::quote($inqTable);
        $ansCol = isset($cols['public_answer']) ? '`public_answer`' : 'NULL AS `public_answer`';
        $prodCol = isset($cols['product_id']) ? '`product_id`' : 'NULL AS `product_id`';
        $nameCol = "'' AS `requester_name`";
        if (isset($cols['requester_name'])) {
            $nameCol = '`requester_name`';
        } elseif (isset($cols['requester_first_name'], $cols['requester_last_name'])) {
            $nameCol = "CONCAT_WS(' ', `requester_first_name`, `requester_last_name`) AS `requester_name`";
        }
        $resCol = isset($cols['resolved_at']) ? '`resolved_at`' : '`updated_at` AS `resolved_at`';

        $stmt = $this->pdo->prepare(
            "SELECT `id`, {$prodCol}, `question_body`, {$ansCol}, {$nameCol}, {$resCol}, `updated_at` "
            . "FROM {$quotedInq} "
            . 'WHERE `is_public_faq` = 1 AND `special_access` = 1 AND `product_id` IS NOT NULL AND `product_id` > 0 '
            . "ORDER BY `id` DESC LIMIT {$safeLimit}"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $productMeta = $this->preloadPersistentProductsMeta($persistentTier, array_column($rows, 'product_id'));

        return $this->sanitizeExtractedRows($rows, $productMeta);
    }

    /**
     * Upserts a single PII-free public FAQ item on an On-Demand tier (`mod_public_product_faq_records`).
     *
     * @param array<string, mixed> $payload
     */
    public function upsertOnDemandFaqRecord(AppTier $onDemandTier, array $payload): ?int
    {
        $faqTable = $onDemandTier->moduleTable('public_product_faq');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $faqTable)) {
            return null;
        }
        $sourceProductId = max(0, (int) ($payload['source_product_id'] ?? 0));
        $localProductId = $this->resolveLocalProductId(
            $onDemandTier,
            $sourceProductId,
            (int) ($payload['product_id'] ?? 0),
            trim((string) ($payload['product_sku'] ?? '')),
            trim((string) ($payload['product_name'] ?? ''))
        );
        $question = trim((string) ($payload['question'] ?? ''));
        $answer = trim((string) ($payload['answer'] ?? ''));
        if ($localProductId <= 0 || $question === '' || $answer === '') {
            return null;
        }

        $quotedFaq = SqlIdentifierValidator::quote($faqTable);
        $existingId = $this->findExistingFaqId($quotedFaq, $localProductId, $question);
        $params = [
            ':pid'  => $localProductId,
            ':q'    => $question,
            ':a'    => $answer,
            ':init' => mb_substr(trim((string) ($payload['author_initials'] ?? '')), 0, 16),
            ':lang' => mb_substr(trim((string) ($payload['language_code'] ?? '*')) ?: '*', 0, 12),
            ':ans'  => $payload['answered_at'] ?? gmdate('Y-m-d H:i:s'),
            ':sa'   => (int) ($payload['special_access'] ?? 1),
        ];

        return $this->persistUpsert($quotedFaq, $existingId, $params);
    }

    /**
     * @param list<int|string> $productIds
     * @return array<int, array{sku: string, name: string}>
     */
    private function preloadPersistentProductsMeta(AppTier $persistentTier, array $productIds): array
    {
        $prodTbl = $persistentTier->moduleTable('products');
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if ($ids === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $prodTbl)) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $prodTbl);
        $skuSel = isset($cols['sku']) ? '`sku`' : "'' AS `sku`";
        $nmSel = isset($cols['product_name']) ? '`product_name`' : "'' AS `product_name`";
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        $quoted = SqlIdentifierValidator::quote($prodTbl);
        $stmt = $this->pdo->prepare("SELECT `id`, {$skuSel}, {$nmSel} FROM {$quoted} WHERE `id` IN ({$ph})");
        $stmt->execute($ids);
        $meta = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $meta[(int) $r['id']] = [
                'sku'  => trim((string) ($r['sku'] ?? '')),
                'name' => trim((string) ($r['product_name'] ?? '')),
            ];
        }

        return $meta;
    }

    /**
     * @param list<array<string, mixed>>                   $rows
     * @param array<int, array{sku: string, name: string}> $productMeta
     * @return list<array<string, mixed>>
     */
    private function sanitizeExtractedRows(array $rows, array $productMeta): array
    {
        $out = [];
        foreach ($rows as $row) {
            $question = trim((string) ($row['question_body'] ?? ''));
            $answer = trim((string) ($row['public_answer'] ?? ''));
            $sourceProductId = (int) ($row['product_id'] ?? 0);
            if ($question === '' || $answer === '' || $sourceProductId <= 0) {
                continue;
            }
            $answeredAt = (string) (($row['resolved_at'] ?? '') ?: ($row['updated_at'] ?? gmdate('Y-m-d H:i:s')));
            $meta = $productMeta[$sourceProductId] ?? ['sku' => '', 'name' => ''];
            $out[] = [
                'source_inquiry_id' => (int) $row['id'],
                'source_product_id' => $sourceProductId,
                'product_sku'       => $meta['sku'],
                'product_name'      => $meta['name'],
                'question'          => $question,
                'answer'            => $answer,
                'author_initials'   => self::computeInitials((string) ($row['requester_name'] ?? '')),
                'language_code'     => '*',
                'answered_at'       => $answeredAt,
                'special_access'    => 1,
            ];
        }

        return $out;
    }

    private function resolveLocalProductId(
        AppTier $tier, int $sourceProductId, int $explicitProductId, string $sku, string $name
    ): int {
        $resolved = $explicitProductId > 0 ? $explicitProductId : 0;
        if ($resolved <= 0 && $sourceProductId > 0) {
            $idMap = new SqlSyncIdentityMapRepository($this->pdo);
            $mapped = $idMap->resolveTargetId('workspace', 'products', $sourceProductId, $tier->value, 'cms_products')
                ?? $idMap->resolveTargetId('workspace', 'products', $sourceProductId, $tier->value, 'products');
            $resolved = ($mapped !== null && $mapped > 0) ? $mapped : 0;
        }
        if ($resolved > 0) {
            return $resolved;
        }
        $productsTable = $tier->moduleTable('products');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $quotedProd = SqlIdentifierValidator::quote($productsTable);
        if ($sku !== '' && isset($cols['sku'])) {
            $resolved = $this->findProductIdByColumn($quotedProd, '`sku`', $sku);
        }
        if ($resolved <= 0 && $name !== '' && isset($cols['product_name'])) {
            $resolved = $this->findProductIdByColumn($quotedProd, '`product_name`', $name);
        }

        return $resolved;
    }

    private function findProductIdByColumn(string $quotedProd, string $quotedCol, string $value): int
    {
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedProd} WHERE {$quotedCol} = :val LIMIT 1");
        $stmt->execute([':val' => $value]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $val !== false ? (int) $val : 0;
    }

    private function findExistingFaqId(string $quotedFaq, int $localProductId, string $question): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedFaq} WHERE `product_id` = :pid AND `question` = :q LIMIT 1"
        );
        $stmt->execute([':pid' => $localProductId, ':q' => $question]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $val !== false ? (int) $val : null;
    }

    /** @param array<string, mixed> $params */
    private function persistUpsert(string $quotedFaq, ?int $existingId, array $params): int
    {
        if ($existingId !== null && $existingId > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedFaq} SET `product_id` = :pid, `question` = :q, `answer` = :a, "
                . '`author_initials` = :init, `language_code` = :lang, '
                . '`answered_at` = :ans, `special_access` = :sa WHERE `id` = :id'
            );
            $stmt->execute($params + [':id' => $existingId]);

            return $existingId;
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quotedFaq} (`product_id`, `question`, `answer`, "
            . '`author_initials`, `language_code`, `answered_at`, `special_access`) '
            . 'VALUES (:pid, :q, :a, :init, :lang, :ans, :sa)'
        );
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public static function computeInitials(string $rawName): string
    {
        $clean = trim($rawName);
        if ($clean === '' || str_contains($clean, '@')) {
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
