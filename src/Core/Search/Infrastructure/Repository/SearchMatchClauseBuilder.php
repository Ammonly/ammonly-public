<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Search\Application\Service\FulltextBooleanQueryBuilder;
use App\Core\Search\Application\Service\SearchQueryParser;
use App\Core\Search\Domain\Model\SearchQuery;
use PDO;
use PDOException;
use Throwable;

/**
 * Chooses how a module table is matched against the search term: by its full-text index or by a substring scan.
 *
 * The index answers the word-based modes without reading the table. It is used only when the query searches
 * exactly the columns the index covers; a user who may not read one of the indexed fields, or who narrowed the
 * searched fields, gets the substring scan over the fields they may read, so the index never reveals a match in
 * a field hidden from them.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final readonly class SearchMatchClauseBuilder
{
    private const string FULLTEXT_PARAM = ':sr_ft';
    private const int ERROR_NO_MATCHING_FULLTEXT_INDEX = 1191;

    public function __construct(
        private SearchQueryParser $parser,
        private SearchFulltextIndexCatalog $catalog = new SearchFulltextIndexCatalog(),
        private FulltextBooleanQueryBuilder $fulltext = new FulltextBooleanQueryBuilder(),
    ) {
    }

    /**
     * @param array{
     *     table: string, searchExprs: list<string>, searchColumns: list<string>,
     *     titlePrefixExprs?: list<string>, ...
     * } $plan
     * @param array<string, mixed> $params
     * @param bool                 $allowIndex
     */
    public function build(PDO $pdo, array $plan, SearchQuery $query, array &$params, bool $allowIndex = true): string
    {
        if ($query->isShortNumericTerm() || $query->isShortPrefixOnlyTerm()) {
            return $this->buildShortTermClause($pdo, $plan, $query, $params);
        }

        $booleanQuery = $allowIndex && $this->catalog->supportsFulltext($pdo)
            ? $this->fulltext->build($query->term, $query->mode, $this->catalog->minTokenLength($pdo))
            : null;
        $indexed = $booleanQuery !== null ? $this->catalog->columnsFor($pdo, $plan['table']) : [];
        if ($booleanQuery === null || !$this->coversExactly($indexed, $plan['searchColumns'])) {
            return $this->parser->buildCondition(
                $plan['searchExprs'],
                $query->term,
                $query->mode,
                $params,
                'sr_',
                (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)
            );
        }
        $params[self::FULLTEXT_PARAM] = $booleanQuery;
        $columns = array_map(
            static fn(string $column): string => '`t`.' . SqlIdentifierValidator::quote($column),
            $indexed
        );

        return 'MATCH(' . implode(', ', $columns) . ') AGAINST(' . self::FULLTEXT_PARAM . ' IN BOOLEAN MODE)';
    }

    /**
     * True when the engine rejected MATCH because the index it was planned for is gone: the cached index catalog
     * was older than a rebuild done by another process. The caller repeats the search as a substring scan.
     */
    public function isStaleIndexError(Throwable $error): bool
    {
        return $error instanceof PDOException
            && (int) ($error->errorInfo[1] ?? 0) === self::ERROR_NO_MATCHING_FULLTEXT_INDEX;
    }

    /**
     * @param array{searchExprs: list<string>, titlePrefixExprs?: list<string>, ...} $plan
     * @param array<string, mixed>                                                   $params
     */
    private function buildShortTermClause(PDO $pdo, array $plan, SearchQuery $query, array &$params): string
    {
        $prefixExprs = $plan['titlePrefixExprs'] ?? [];
        if ($prefixExprs === [] && isset($plan['searchExprs'][0])) {
            $prefixExprs = [$plan['searchExprs'][0]];
        }
        $escapedTerm = SqlParameterSanitizer::escapeLikeWildcards($query->term);
        $escapeSql = SqlParameterSanitizer::likeEscapeClause($pdo);
        $likeParts = [];
        foreach ($prefixExprs as $idx => $expr) {
            $paramName = ':sr_short_pfx_' . $idx;
            $params[$paramName] = $escapedTerm . '%';
            $likeParts[] = sprintf('%s LIKE %s%s', $expr, $paramName, $escapeSql);
        }

        if ($query->isShortNumericTerm()) {
            $params[':sr_exact_id'] = (int) $query->term;

            return '(' . implode(' OR ', ['`t`.`id` = :sr_exact_id', ...$likeParts]) . ')';
        }
        if ($likeParts === []) {
            return '1 = 0';
        }

        return count($likeParts) === 1 ? $likeParts[0] : '(' . implode(' OR ', $likeParts) . ')';
    }

    /**
     * @param list<string> $indexed
     * @param list<string> $searched
     */
    private function coversExactly(array $indexed, array $searched): bool
    {
        sort($indexed);
        sort($searched);

        return $indexed !== [] && $indexed === $searched;
    }
}
