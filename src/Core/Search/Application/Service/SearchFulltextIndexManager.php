<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Search\Domain\Repository\SearchIndexRepositoryInterface;
use App\Core\Search\Infrastructure\Repository\SearchFulltextIndexCatalog;
use App\Core\Search\Infrastructure\Repository\SqlSearchIndexRepository;
use PDO;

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
    private SearchIndexRepositoryInterface $repository;

    public function __construct(
        PDO|SearchIndexRepositoryInterface $pdo,
        SearchFulltextIndexCatalog $catalog = new SearchFulltextIndexCatalog(),
    ) {
        $this->repository = $pdo instanceof PDO
            ? new SqlSearchIndexRepository($pdo, catalog: $catalog)
            : $pdo;
    }

    /**
     * @param list<string> $searchableColumns Physical columns marked for global search.
     * @return bool True when the table has an index that covers exactly its searchable text columns.
     */
    public function synchronize(string $tableName, array $searchableColumns): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        $normalizedColumns = array_values(array_unique(array_filter(
            $searchableColumns,
            static fn(string $col): bool => SqlIdentifierValidator::isValid($col)
        )));

        return $this->repository->synchronizeFulltextTableIndex($tableName, $normalizedColumns);
    }
}
