<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use PDO;
use PDOException;
use WeakMap;

/**
 * Knows which columns the search-managed full-text index of a module table covers.
 *
 * Global search uses one full-text index per module table that spans every searchable text column. A query may
 * use it only when it searches exactly those columns, so the repository asks this catalog before choosing between
 * the index and a substring scan. The index columns come from the central schema cache.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final class SearchFulltextIndexCatalog implements ResettableCacheInterface
{
    private const string INDEX_PREFIX = 'idx_ftall';
    private const int DEFAULT_MIN_TOKEN_LENGTH = 3;

    /** @var WeakMap<PDO, int>|null */
    private static ?WeakMap $minTokenLengths = null;

    public static function resetMemoryState(): void
    {
        self::$minTokenLengths = null;
    }

    public static function indexName(string $tableName): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');

        return self::INDEX_PREFIX . '_' . substr(hash('sha256', $safeTable), 0, 12);
    }

    /** @return list<string> Columns of the managed index in index order; empty when the table has none. */
    public function columnsFor(PDO $pdo, string $tableName): array
    {
        if (!$this->supportsFulltext($pdo) || !SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }
        try {
            return SqlTableSchemaHelper::getIndexColumns($pdo, $tableName, self::indexName($tableName));
        } catch (PDOException $e) {
            error_log('[SearchFulltextIndexCatalog] Index lookup failed: ' . $e->getMessage());

            return [];
        }
    }

    /** Shortest word the engine indexes; shorter words exist in no full-text index. */
    public function minTokenLength(PDO $pdo): int
    {
        self::$minTokenLengths ??= new WeakMap();
        if (!isset(self::$minTokenLengths[$pdo])) {
            self::$minTokenLengths[$pdo] = $this->readMinTokenLength($pdo);
        }

        return self::$minTokenLengths[$pdo];
    }

    public function supportsFulltext(PDO $pdo): bool
    {
        return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    private function readMinTokenLength(PDO $pdo): int
    {
        try {
            $stmt = $pdo->query('SELECT @@innodb_ft_min_token_size');
            $value = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

            return $value > 0 ? $value : self::DEFAULT_MIN_TOKEN_LENGTH;
        } catch (PDOException $e) {
            error_log('[SearchFulltextIndexCatalog] Token size lookup failed: ' . $e->getMessage());

            return self::DEFAULT_MIN_TOKEN_LENGTH;
        }
    }
}
