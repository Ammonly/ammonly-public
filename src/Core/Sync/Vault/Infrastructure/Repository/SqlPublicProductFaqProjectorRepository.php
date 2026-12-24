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
 * PII-Free Public Product Q&A Projector Repository.
 *
 * Extracts public `is_public_faq = 1` Q&A items from a `Persistent` tier (`inquiries`) stripping
 * 100% of customer email, phone, and full name, and upserts them into an `On-Demand` tier's
 * `{prefix}mod_public_product_faq_records` table via `Control Plane -> On-Demand Tier` inbox sync.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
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

        return $this->sanitizeExtractedRows($stmt->fetchAll(PDO::FETCH_ASSOC));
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
        $crmInquiryId = max(0, (int) ($payload['crm_inquiry_id'] ?? 0));
        $crmProductId = max(0, (int) ($payload['crm_product_id'] ?? 0));
        $localProductId = $this->resolveLocalProductId(
            $onDemandTier,
            $crmProductId,
            (int) ($payload['product_id'] ?? 0)
        );
        $question = trim((string) ($payload['question'] ?? ''));
        $answer = trim((string) ($payload['answer'] ?? ''));
        if ($crmInquiryId <= 0 || $localProductId <= 0 || $question === '' || $answer === '') {
            return null;
        }

        $quotedFaq = SqlIdentifierValidator::quote($faqTable);
        $existingId = $this->findExistingFaqId($quotedFaq, $crmInquiryId);
        $params = [
            ':cinq' => $crmInquiryId,
            ':pid'  => $localProductId,
            ':cpid' => $crmProductId > 0 ? $crmProductId : null,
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
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function sanitizeExtractedRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $question = trim((string) ($row['question_body'] ?? ''));
            $answer = trim((string) ($row['public_answer'] ?? ''));
            $crmProductId = (int) ($row['product_id'] ?? 0);
            if ($question === '' || $answer === '' || $crmProductId <= 0) {
                continue;
            }
            $answeredAt = (string) (($row['resolved_at'] ?? '') ?: ($row['updated_at'] ?? gmdate('Y-m-d H:i:s')));
            $out[] = [
                'crm_inquiry_id'  => (int) $row['id'],
                'crm_product_id'  => $crmProductId,
                'question'        => $question,
                'answer'          => $answer,
                'author_initials' => self::computeInitials((string) ($row['requester_name'] ?? '')),
                'language_code'   => '*',
                'answered_at'     => $answeredAt,
                'special_access'  => 1,
            ];
        }

        return $out;
    }

    private function resolveLocalProductId(AppTier $tier, int $crmProductId, int $explicitProductId): int
    {
        if ($explicitProductId > 0) {
            return $explicitProductId;
        }
        $productsTable = $tier->moduleTable('products');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        if ($crmProductId <= 0 || !isset($cols['crm_product_id'])) {
            return 0;
        }
        $quotedProd = SqlIdentifierValidator::quote($productsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedProd} WHERE `crm_product_id` = :cpid LIMIT 1");
        $stmt->execute([':cpid' => $crmProductId]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $val !== false ? (int) $val : 0;
    }

    private function findExistingFaqId(string $quotedFaq, int $crmInquiryId): ?int
    {
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedFaq} WHERE `crm_inquiry_id` = :cinq LIMIT 1");
        $stmt->execute([':cinq' => $crmInquiryId]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $val !== false ? (int) $val : null;
    }

    /** @param array<string, mixed> $params */
    private function persistUpsert(string $quotedFaq, ?int $existingId, array $params): int
    {
        if ($existingId !== null && $existingId > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedFaq} SET `product_id` = :pid, `crm_product_id` = :cpid, `question` = :q, "
                . '`answer` = :a, `author_initials` = :init, `language_code` = :lang, '
                . '`answered_at` = :ans, `special_access` = :sa WHERE `crm_inquiry_id` = :cinq'
            );
            $stmt->execute($params);

            return $existingId;
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quotedFaq} (`crm_inquiry_id`, `product_id`, `crm_product_id`, `question`, `answer`, "
            . '`author_initials`, `language_code`, `answered_at`, `special_access`) '
            . 'VALUES (:cinq, :pid, :cpid, :q, :a, :init, :lang, :ans, :sa)'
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
