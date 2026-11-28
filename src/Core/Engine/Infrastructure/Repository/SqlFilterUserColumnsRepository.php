<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Engine\Domain\Repository\FilterUserColumnsRepositoryInterface;
use PDO;
use Exception;

/**
 * SQL Implementation of FilterUserColumnsRepositoryInterface.
 *
 * Persists and resolves customized visible columns, letter filter field, sorting, and filters per filter and user.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class SqlFilterUserColumnsRepository implements FilterUserColumnsRepositoryInterface
{
    private const string PARAM_FILTER_ID = ':filter_id';
    private const string PARAM_USER_ID = ':user_id';
    private const string SQL_AND_USER_ID = 'AND `user_id` = ';

    /** @var array<string, array<string, mixed>|null> Request-level memory cache for user filter state. */
    private array $stateCache = [];

    /** @var array<int, bool> Tracks whether all filters for a user have been bulk-loaded. */
    private array $loadedUsers = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritDoc} */
    public function findUserColumns(int $filterId, ?int $userId): ?array
    {
        $cols = $this->findUserFilterState($filterId, $userId)['columns'] ?? null;
        return (is_array($cols) && $cols !== []) ? $cols : null;
    }

    /** {@inheritDoc} */
    public function findUserLetterField(int $filterId, ?int $userId): ?string
    {
        $letter = $this->findUserFilterState($filterId, $userId)['letter_field'] ?? null;
        return (is_string($letter) && $letter !== '') ? $letter : null;
    }

    /** {@inheritDoc} */
    public function findUserFilterState(int $filterId, ?int $userId): ?array
    {
        if ($filterId <= 0 || $userId === null || $userId <= 0) {
            return null;
        }

        $cacheKey = "{$filterId}_{$userId}";
        if (!array_key_exists($cacheKey, $this->stateCache) && !isset($this->loadedUsers[$userId])) {
            $this->loadedUsers[$userId] = true;
            $this->bulkLoadUserFilters($userId);
        }

        if (!array_key_exists($cacheKey, $this->stateCache)) {
            $this->stateCache[$cacheKey] = $this->queryUserPayload($filterId, $userId);
        }

        return $this->stateCache[$cacheKey];
    }

    private function bulkLoadUserFilters(int $userId): void
    {
        $table = $this->tablePrefix . 'core_filter_user_columns';
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `filter_id`, `visible_fields` FROM `{$table}` WHERE `user_id` = " . self::PARAM_USER_ID
            );
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->execute();
            /** @var array<int, array{filter_id: int|string, visible_fields: string}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (isset($row['filter_id'])) {
                    $fId = (int) $row['filter_id'];
                    $this->stateCache["{$fId}_{$userId}"] = $this->parseJsonPayload(
                        (string) ($row['visible_fields'] ?? '')
                    );
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @return array<string, mixed>|null */
    private function queryUserPayload(int $filterId, int $userId): ?array
    {
        $table = $this->tablePrefix . 'core_filter_user_columns';
        $sql = "SELECT `visible_fields` FROM `{$table}` "
            . "WHERE `filter_id` = " . self::PARAM_FILTER_ID . " "
            . self::SQL_AND_USER_ID . self::PARAM_USER_ID . " LIMIT 1";

        $parsed = null;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(self::PARAM_FILTER_ID, $filterId, PDO::PARAM_INT);
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->execute();
            $raw = $stmt->fetchColumn();
            if ($raw !== false && $raw !== null) {
                $parsed = $this->parseJsonPayload((string) $raw);
            }
        } catch (Exception $e) {
            error_log('[SqlFilterUserColumnsRepository] findUserColumns error: ' . $e->getMessage());
        }

        return $parsed;
    }

    /** @return array<string, mixed>|null */
    private function parseJsonPayload(string $raw): ?array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (array_is_list($decoded)) {
            $columns = $this->cleanStringList($decoded);

            return [
                'columns' => $columns !== [] ? $columns : null, 'letter_field' => null, 'sort_by' => null,
                'sort_order' => null, 'per_page' => null, 'filters' => [], 'record_status' => null,
            ];
        }

        $columns = is_array($decoded['columns'] ?? null) ? $this->cleanStringList($decoded['columns']) : null;
        $rawCards = $decoded['card_config'] ?? null;

        return [
            'columns'       => $columns !== [] ? $columns : null,
            'letter_field'  => $this->extractTrimmedString($decoded['letter_field'] ?? null),
            'sort_by'       => $this->extractTrimmedString($decoded['sort_by'] ?? null),
            'sort_order'    => $this->extractSortOrder($decoded['sort_order'] ?? null),
            'per_page'      => $this->extractPositiveInt($decoded['per_page'] ?? null),
            'filters'       => is_array($decoded['filters'] ?? null) ? $this->cleanFiltersMap($decoded['filters']) : [],
            'record_status' => is_numeric($decoded['record_status'] ?? null) ? (int) $decoded['record_status'] : null,
            'card_config'   => (is_array($rawCards) && $rawCards !== []) ? $rawCards : null,
        ];
    }

    private function extractTrimmedString(mixed $val): ?string
    {
        return (is_string($val) && trim($val) !== '') ? trim($val) : null;
    }

    private function extractSortOrder(mixed $val): ?string
    {
        $dir = is_string($val) ? strtoupper(trim($val)) : '';

        return in_array($dir, ['ASC', 'DESC'], true) ? $dir : null;
    }

    private function extractPositiveInt(mixed $val): ?int
    {
        return (is_numeric($val) && (int) $val > 0) ? (int) $val : null;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private function cleanStringList(array $items): array
    {
        $cleaned = [];
        foreach ($items as $col) {
            if (is_string($col) && trim($col) !== '') {
                $cleaned[] = trim($col);
            }
        }
        return array_values(array_unique($cleaned));
    }

    /**
     * @param array<mixed, mixed> $rawFilters
     * @return array<string, string>
     */
    private function cleanFiltersMap(array $rawFilters): array
    {
        $filters = [];
        foreach ($rawFilters as $k => $v) {
            if (is_string($k) && trim($k) !== '' && $k !== '_with_letters' && (is_string($v) || is_numeric($v))) {
                $val = trim((string) $v);
                if ($val !== '') {
                    $filters[trim($k)] = $val;
                }
            }
        }
        return $filters;
    }

    /** {@inheritDoc} */
    public function saveUserColumns(int $filterId, int $userId, array $columns, ?string $letterField = null): void
    {
        if ($filterId <= 0 || $userId <= 0) {
            return;
        }
        $patch = ['columns' => $this->cleanStringList($columns)];
        if ($letterField !== null && trim($letterField) !== '') {
            $patch['letter_field'] = trim($letterField);
        }
        $this->saveUserFilterState($filterId, $userId, $patch);
    }

    /** {@inheritDoc} */
    public function saveUserFilterState(int $filterId, int $userId, array $state): void
    {
        if ($filterId <= 0 || $userId <= 0) {
            return;
        }
        $existing = $this->findUserFilterState($filterId, $userId) ?? [
            'columns' => null, 'letter_field' => null, 'sort_by' => null,
            'sort_order' => null, 'per_page' => null, 'filters' => [],
            'record_status' => null, 'card_config' => null,
        ];
        $this->persistMergedState($filterId, $userId, $this->mergeFilterState($existing, $state));
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function mergeFilterState(array $existing, array $patch): array
    {
        $merged = $existing;
        if (is_array($patch['columns'] ?? null)) {
            $cols = $this->cleanStringList($patch['columns']);
            $merged['columns'] = $cols !== [] ? $cols : null;
        }
        if (array_key_exists('letter_field', $patch)) {
            $this->applyLetterFieldPatch($merged, $existing, $patch['letter_field']);
        }
        $merged['sort_by'] = $this->extractTrimmedString($patch['sort_by'] ?? null) ?? $merged['sort_by'];
        $merged['sort_order'] = $this->extractSortOrder($patch['sort_order'] ?? null) ?? $merged['sort_order'];
        $merged['per_page'] = $this->extractPositiveInt($patch['per_page'] ?? null) ?? $merged['per_page'];
        if (is_array($patch['filters'] ?? null)) {
            $merged['filters'] = $this->cleanFiltersMap($patch['filters']);
        }
        if (array_key_exists('record_status', $patch)) {
            $merged['record_status'] = is_numeric($patch['record_status']) ? (int) $patch['record_status'] : null;
        }
        if (array_key_exists('card_config', $patch)) {
            $merged['card_config'] = (is_array($patch['card_config']) && $patch['card_config'] !== [])
                ? $patch['card_config']
                : null;
        }
        return $merged;
    }

    /**
     * @param array<string, mixed> $merged
     * @param array<string, mixed> $existing
     */
    private function applyLetterFieldPatch(array &$merged, array $existing, mixed $rawLetter): void
    {
        $newLetter = $this->extractTrimmedString($rawLetter);
        if ($newLetter !== ($existing['letter_field'] ?? null) && is_array($merged['filters'] ?? null)) {
            unset($merged['filters']['_letter'], $merged['filters']['_letter_field']);
        }
        $merged['letter_field'] = $newLetter;
    }

    /** @param array<string, mixed> $merged */
    private function persistMergedState(int $filterId, int $userId, array $merged): void
    {
        $payload = array_filter($merged, static fn(mixed $val): bool => $val !== null && $val !== []);
        if ($payload === []) {
            $this->resetUserColumns($filterId, $userId);
            return;
        }
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $table = $this->tablePrefix . 'core_filter_user_columns';
        $nowExpr = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
            ? 'CURRENT_TIMESTAMP' : 'NOW(6)';

        try {
            $existingId = $this->findExistingId($table, $filterId, $userId);
            if ($existingId !== null) {
                $sql = "UPDATE `{$table}` SET `visible_fields` = :fields, `updated_at` = {$nowExpr} WHERE `id` = :id";
                $stmt = $this->pdo->prepare($sql);
                $stmt->bindValue(':fields', $json, PDO::PARAM_STR);
                $stmt->bindValue(':id', $existingId, PDO::PARAM_INT);
                $stmt->execute();
            } else {
                $sql = "INSERT INTO `{$table}` (`filter_id`, `user_id`, `visible_fields`, `created_at`, `updated_at`) "
                    . "VALUES (" . self::PARAM_FILTER_ID . ", " . self::PARAM_USER_ID . ", "
                    . ":fields, {$nowExpr}, {$nowExpr})";
                $stmt = $this->pdo->prepare($sql);
                $stmt->bindValue(self::PARAM_FILTER_ID, $filterId, PDO::PARAM_INT);
                $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
                $stmt->bindValue(':fields', $json, PDO::PARAM_STR);
                $stmt->execute();
            }
            $this->stateCache["{$filterId}_{$userId}"] = $merged;
        } catch (Exception $e) {
            error_log('[SqlFilterUserColumnsRepository] saveUserColumns error: ' . $e->getMessage());
        }
    }

    /** {@inheritDoc} */
    public function resetUserColumns(int $filterId, ?int $userId): bool
    {
        if ($filterId <= 0 || $userId === null || $userId <= 0) {
            return false;
        }
        $table = $this->tablePrefix . 'core_filter_user_columns';
        $sql = "DELETE FROM `{$table}` WHERE `filter_id` = " . self::PARAM_FILTER_ID . " "
            . self::SQL_AND_USER_ID . self::PARAM_USER_ID;
        $removed = false;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(self::PARAM_FILTER_ID, $filterId, PDO::PARAM_INT);
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->execute();
            $this->stateCache["{$filterId}_{$userId}"] = null;
            $removed = $stmt->rowCount() > 0;
        } catch (Exception $e) {
            error_log('[SqlFilterUserColumnsRepository] resetUserColumns error: ' . $e->getMessage());
        }
        return $removed;
    }

    /** {@inheritDoc} */
    public function hasUserColumns(int $filterId, ?int $userId): bool
    {
        return $this->findUserFilterState($filterId, $userId) !== null;
    }

    public function clearCache(): void
    {
        $this->stateCache = [];
        $this->loadedUsers = [];
    }

    private function findExistingId(string $table, int $filterId, int $userId): ?int
    {
        $sql = "SELECT `id` FROM `{$table}` WHERE `filter_id` = " . self::PARAM_FILTER_ID . " "
            . self::SQL_AND_USER_ID . self::PARAM_USER_ID . " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(self::PARAM_FILTER_ID, $filterId, PDO::PARAM_INT);
        $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
        $stmt->execute();
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== null) ? (int) $val : null;
    }
}
