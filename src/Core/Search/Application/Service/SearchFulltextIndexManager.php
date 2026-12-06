<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Search\Infrastructure\Repository\SearchFulltextIndexCatalog;
use PDO;
use PDOException;

/**
 * Keeps the one full-text index of a module table in step with its searchable text columns.
 *
 * The index spans all searchable text columns of the table, so a multi-word query is answered by one index
 * lookup even when the words sit in different columns. It is built without the engine stop-word list: names and
 * short labels must be findable even when they happen to be common English words.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class SearchFulltextIndexManager
{
    private const string TEXT_TYPE_PATTERN = '/^(?:var)?char\b|^(?:tiny|medium|long)?text\b/i';
    private const string STOPWORD_SWITCH = 'SET SESSION innodb_ft_enable_stopword = ';

    public function __construct(
        private PDO $pdo,
        private SearchFulltextIndexCatalog $catalog = new SearchFulltextIndexCatalog(),
    ) {
    }

    /**
     * @param list<string> $searchableColumns Physical columns marked for global search.
     * @return bool True when the table has an index that covers exactly its searchable text columns.
     */
    public function synchronize(string $tableName, array $searchableColumns): bool
    {
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        if (!$this->catalog->supportsFulltext($ddlPdo) || !SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        $covered = false;
        try {
            SqlTableSchemaHelper::resetCache();
            $wanted = $this->textColumns($ddlPdo, $tableName, $searchableColumns);
            $current = $this->catalog->columnsFor($ddlPdo, $tableName);
            if ($wanted !== $this->sorted($current)) {
                $this->rebuild($ddlPdo, $tableName, $wanted, $current !== []);
            }
            $covered = $wanted !== [];
        } catch (PDOException $e) {
            error_log('[SearchFulltextIndexManager] Index sync failed for ' . $tableName . ': ' . $e->getMessage());
        } finally {
            SqlTableSchemaHelper::resetCache();
        }

        return $covered;
    }

    /** @param list<string> $wanted */
    private function rebuild(PDO $ddlPdo, string $tableName, array $wanted, bool $dropExisting): void
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        $qIndex = SqlIdentifierValidator::quote(SearchFulltextIndexCatalog::indexName($tableName));
        if ($dropExisting) {
            $ddlPdo->exec("ALTER TABLE {$qTable} DROP INDEX {$qIndex}");
        }
        if ($wanted === []) {
            return;
        }
        $columns = implode(', ', array_map(SqlIdentifierValidator::quote(...), $wanted));
        $ddlPdo->exec(self::STOPWORD_SWITCH . 'OFF');
        try {
            $ddlPdo->exec("ALTER TABLE {$qTable} ADD FULLTEXT INDEX {$qIndex} ({$columns})");
        } finally {
            $ddlPdo->exec(self::STOPWORD_SWITCH . 'DEFAULT');
        }
    }

    /**
     * @param list<string> $searchableColumns
     * @return list<string> The searchable columns that hold text, sorted by name.
     */
    private function textColumns(PDO $ddlPdo, string $tableName, array $searchableColumns): array
    {
        $types = SqlTableSchemaHelper::getTableColumns($ddlPdo, $tableName);
        $textCols = array_values(array_filter(
            array_unique($searchableColumns),
            static fn(string $column): bool
                => preg_match(self::TEXT_TYPE_PATTERN, $types[$column]['type'] ?? '') === 1
        ));

        return $this->sorted(SqlTableSchemaHelper::filterNonBinaryColumns($ddlPdo, $tableName, $textCols));
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function sorted(array $columns): array
    {
        sort($columns);

        return $columns;
    }
}
