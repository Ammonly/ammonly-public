<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsSearchNormalizer;
use DateTimeImmutable;
use PDO;

/**
 * Helper handling SmartSearch 2.0 multi-word OR synonym expansion, `s_mod_search_documents`
 * diacritic/trigram index queries, and zero-result query analytics persistence.
 */
final readonly class SqlSmartSearchTelemetryHelper
{
    private const string SQL_DT_FMT = 'Y-m-d H:i:s';
    private const string SQL_DATE_FMT = 'Y-m-d';

    private string $safePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $safePrefix = null
    ) {
        $defaultPrefix = CmsTierContext::prefix();
        $rawPrefix = $safePrefix ?? $defaultPrefix;
        $cleaned = preg_replace('/\W/', '', $rawPrefix) ?? $defaultPrefix;
        $this->safePrefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
    }

    public function recordZeroResultQuery(string $rawQuery, string $languageCode = 'pl'): void
    {
        $zeroTable = $this->safePrefix . 'mod_search_zero_results_records';
        $norm = mb_substr(CmsSearchNormalizer::foldDiacritics($rawQuery), 0, 191);
        if (mb_strlen($norm) < 2 || SqlTableSchemaHelper::getTableColumns($this->pdo, $zeroTable) === []) {
            return;
        }
        $cleanLang = substr(trim($languageCode) ?: 'pl', 0, 12);
        $quoted = SqlIdentifierValidator::quote($zeroTable);
        $now = (new DateTimeImmutable())->format(self::SQL_DT_FMT);

        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $params = [
            ':l'   => $cleanLang,
            ':nq'  => $norm,
            ':rq'  => mb_substr(trim($rawQuery), 0, 255),
            ':now' => $now,
        ];
        $cols = '(`language_code`, `normalized_query`, `raw_query`, `hits_count`, `last_searched_at`)';
        $sql = $isSqlite
            ? "INSERT INTO {$quoted} {$cols} VALUES (:l, :nq, :rq, 1, :now) "
                . 'ON CONFLICT(`language_code`, `normalized_query`) DO UPDATE SET '
                . '`hits_count` = `hits_count` + 1, `last_searched_at` = excluded.`last_searched_at`'
            : "INSERT INTO {$quoted} {$cols} VALUES (:l, :nq, :rq, 1, :now) "
                . 'ON DUPLICATE KEY UPDATE '
                . '`hits_count` = `hits_count` + 1, `last_searched_at` = VALUES(`last_searched_at`)';

        try {
            $this->pdo->prepare($sql)->execute($params);
        } catch (\PDOException) {
            $upd = $this->pdo->prepare(
                "UPDATE {$quoted} SET `hits_count` = `hits_count` + 1, `last_searched_at` = :now "
                . 'WHERE `language_code` = :l AND `normalized_query` = :nq'
            );
            $upd->execute([':now' => $now, ':l' => $cleanLang, ':nq' => $norm]);
            if ($upd->rowCount() === 0) {
                $this->pdo->prepare("INSERT INTO {$quoted} {$cols} VALUES (:l, :nq, :rq, 1, :now)")->execute($params);
            }
        }
        $this->pruneZeroResultsTelemetry($quoted);
    }

    private function pruneZeroResultsTelemetry(string $quotedTable): void
    {
        $retDays = max(1, min(3650, (int) RuntimeSettingResolver::getFloat(
            'cms.search_zero_results_retention_days',
            $this->pdo,
            $this->safePrefix,
            90.0
        )));
        $maxRows = max(50, min(100000, (int) RuntimeSettingResolver::getFloat(
            'cms.search_zero_results_max_rows',
            $this->pdo,
            $this->safePrefix,
            5000.0
        )));
        $cutoff = (new DateTimeImmutable('-' . $retDays . ' days'))->format(self::SQL_DT_FMT);
        try {
            $this->pdo->prepare("DELETE FROM {$quotedTable} WHERE `last_searched_at` < :cutoff")
                ->execute([':cutoff' => $cutoff]);
            $total = (int) $this->pdo->query("SELECT COUNT(*) FROM {$quotedTable}")->fetchColumn();
            if ($total > $maxRows) {
                $excess = $total - $maxRows;
                $idsStmt = $this->pdo->query(
                    "SELECT `id` FROM {$quotedTable} ORDER BY `hits_count` ASC, `last_searched_at` ASC LIMIT {$excess}"
                );
                $rawIds = $idsStmt !== false ? $idsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
                $ids = array_values(array_map('intval', $rawIds));
                if ($ids !== []) {
                    $inList = implode(',', $ids);
                    $this->pdo->exec("DELETE FROM {$quotedTable} WHERE `id` IN ({$inList})");
                }
            }
        } catch (\PDOException $e) {
            error_log('[SqlSmartSearchTelemetryHelper] pruneZeroResultsTelemetry failed: ' . $e->getMessage());
        }
    }

    /**
     * Expands each query token into an `OR`-ready list of `[originalToken, ...synonyms]`.
     *
     * @param list<string> $tokens
     * @return list<list<string>>
     */
    public function expandTokensWithSynonyms(array $tokens, string $languageCode): array
    {
        if ($tokens === []) {
            return [];
        }
        $synTable = $this->safePrefix . 'mod_search_synonyms_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $synTable) === []) {
            return array_map(static fn(string $t): array => [$t], $tokens);
        }

        $foldedMap = [];
        $placeholders = [];
        $params = [':lang' => $languageCode ?: '*'];
        foreach ($tokens as $idx => $tok) {
            $ft = CmsSearchNormalizer::foldDiacritics($tok);
            $foldedMap[$idx] = $ft;
            $k = ':st' . $idx;
            $placeholders[] = $k;
            $params[$k] = $ft;
        }
        $quoted = SqlIdentifierValidator::quote($synTable);
        $inSql = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare(
            "SELECT LOWER(`source_term`) AS `src`, `expanded_terms` FROM {$quoted} "
            . "WHERE LOWER(`source_term`) IN ({$inSql}) AND `special_access` = 1 "
            . "AND (`language_code` = :lang OR `language_code` = '*')"
        );
        $stmt->execute($params);
        $synBySource = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $parts = array_values(array_filter(array_map('trim', explode(',', (string) $r['expanded_terms']))));
            $synBySource[(string) $r['src']] = array_merge($synBySource[(string) $r['src']] ?? [], $parts);
        }

        $groups = [];
        foreach ($tokens as $idx => $origTok) {
            $ft = $foldedMap[$idx];
            $syns = $synBySource[$ft] ?? ($synBySource[mb_strtolower($origTok, 'UTF-8')] ?? []);
            $groups[] = array_values(array_unique(array_merge([$origTok], $syns)));
        }

        return $groups;
    }

    public function expandQueryWithSynonyms(string $query, string $languageCode): string
    {
        $tokens = CmsSearchNormalizer::tokenize($query);
        if (count($tokens) !== 1) {
            return $query;
        }
        $groups = $this->expandTokensWithSynonyms($tokens, $languageCode);

        return $groups[0][1] ?? $query;
    }

    /**
     * Queries `s_mod_search_documents` (full catalog, zero row cap) or falls back to in-memory folding
     * when the search index table has not been populated.
     *
     * @param list<array<string, mixed>> $sqlRows
     * @param array<string, mixed>       $cols
     * @return list<array<string, mixed>>
     */
    public function mergeDiacriticFallbackProducts(
        array $sqlRows,
        string $query,
        array $cols,
        string $extraSelect,
        int $limit,
        string $languageCode = '*'
    ): array {
        $tokens = count($sqlRows) < $limit ? CmsSearchNormalizer::tokenize($query) : [];
        if ($tokens === []) {
            return $sqlRows;
        }
        $tokenGroups = $this->expandTokensWithSynonyms($tokens, $languageCode);
        $indexed = $this->queryIndexedProducts($tokenGroups, $extraSelect, $limit);

        return $indexed !== null
            ? $this->appendUniqueRows($sqlRows, $indexed)
            : $this->fallbackScanLiveProducts($sqlRows, $tokenGroups, $cols, $extraSelect);
    }

    /**
     * @param list<list<string>> $tokenGroups
     * @return ?list<array<string, mixed>> `null` when `s_mod_search_documents` is absent or empty.
     */
    private function queryIndexedProducts(array $tokenGroups, string $extraSelect, int $limit): ?array
    {
        $docRaw = $this->safePrefix . 'mod_search_documents';
        $docTable = SqlIdentifierValidator::quote($docRaw);
        $hasCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $docRaw) !== [];
        $hasAny = $hasCols
            ? $this->pdo->query("SELECT 1 FROM {$docTable} WHERE `entity_type` = 'product' LIMIT 1")
            : false;
        if ($hasAny === false || $hasAny->fetchColumn() === false) {
            return null;
        }

        $escapeClause = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $params = [];
        $andParts = [];
        foreach ($tokenGroups as $gIdx => $variants) {
            $orParts = [];
            foreach ($variants as $vIdx => $term) {
                $folded = CmsSearchNormalizer::foldDiacritics($term);
                if ($folded !== '') {
                    $pKey = ":sd_{$gIdx}_{$vIdx}";
                    $orParts[] = "sd.`normalized_text` LIKE {$pKey}{$escapeClause}";
                    $params[$pKey] = '%' . SqlParameterSanitizer::escapeLikeWildcards($folded) . '%';
                }
            }
            if ($orParts !== []) {
                $andParts[] = '(' . implode(' OR ', $orParts) . ')';
            }
        }
        if ($andParts === []) {
            return [];
        }

        $prodTable = SqlIdentifierValidator::quote($this->safePrefix . 'mod_products_records');
        $whereIdx = implode(' AND ', $andParts);
        $stmt = $this->pdo->prepare(
            'SELECT p.`id`, p.`product_name`, p.`slug`, p.`short_description`, p.`sales_price_gross`, p.`currency`'
            . "{$extraSelect} FROM {$docTable} sd "
            . "INNER JOIN {$prodTable} p ON p.`id` = sd.`entity_id` "
            . "WHERE sd.`entity_type` = 'product' AND sd.`is_available` = 1 AND sd.`special_access` = 1 "
            . 'AND p.`is_for_sale` = 1 AND p.`special_access` = 1 AND ' . $whereIdx
            . ' ORDER BY sd.`boost_weight` DESC, p.`id` DESC LIMIT ' . max(1, $limit * 2)
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<array<string, mixed>> $sqlRows
     * @param list<list<string>>         $tokenGroups
     * @param array<string, mixed>       $cols
     * @return list<array<string, mixed>>
     */
    private function fallbackScanLiveProducts(
        array $sqlRows,
        array $tokenGroups,
        array $cols,
        string $extraSelect
    ): array {
        $rawTable = SqlIdentifierValidator::quote($this->safePrefix . 'mod_products_records');
        $today = (new DateTimeImmutable())->format(self::SQL_DATE_FMT);
        $params = [];
        $saleWhere = '';
        if ($cols === [] || isset($cols['sale_start_date'])) {
            $saleWhere .= ' AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :today_start)';
            $params[':today_start'] = $today;
        }
        if ($cols === [] || isset($cols['sale_end_date'])) {
            $saleWhere .= ' AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :today_end)';
            $params[':today_end'] = $today;
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.`id`, p.`product_name`, p.`slug`, p.`short_description`, p.`sales_price_gross`, p.`currency`'
            . "{$extraSelect} FROM {$rawTable} p WHERE p.`is_for_sale` = 1 AND p.`special_access` = 1{$saleWhere} "
            . 'ORDER BY p.`is_featured` DESC, p.`id` DESC LIMIT 150'
        );
        $stmt->execute($params);

        $seen = array_fill_keys(array_map('intval', array_column($sqlRows, 'id')), true);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cand) {
            $cid = (int) $cand['id'];
            if (!isset($seen[$cid]) && $this->matchesAllTokenGroups($cand, $tokenGroups)) {
                $sqlRows[] = $cand;
                $seen[$cid] = true;
            }
        }

        return $sqlRows;
    }

    /**
     * @param array<string, mixed> $cand
     * @param list<list<string>>   $tokenGroups
     */
    private function matchesAllTokenGroups(array $cand, array $tokenGroups): bool
    {
        $haystack = CmsSearchNormalizer::foldDiacritics(
            ($cand['product_name'] ?? '') . ' ' . ($cand['sku'] ?? '') . ' ' . ($cand['short_description'] ?? '')
        );
        foreach ($tokenGroups as $variants) {
            $matchedGroup = false;
            foreach ($variants as $term) {
                $ft = CmsSearchNormalizer::foldDiacritics($term);
                if ($ft !== '' && str_contains($haystack, $ft)) {
                    $matchedGroup = true;
                    break;
                }
            }
            if (!$matchedGroup) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $base
     * @param list<array<string, mixed>> $extra
     * @return list<array<string, mixed>>
     */
    private function appendUniqueRows(array $base, array $extra): array
    {
        $seen = array_fill_keys(array_map('intval', array_column($base, 'id')), true);
        foreach ($extra as $row) {
            $rid = (int) $row['id'];
            if (!isset($seen[$rid])) {
                $base[] = $row;
                $seen[$rid] = true;
            }
        }

        return $base;
    }
}
