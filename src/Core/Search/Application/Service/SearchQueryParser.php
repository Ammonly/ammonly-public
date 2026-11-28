<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Search\Domain\Model\SearchMode;

/**
 * Search Query Parser.
 *
 * Tokenizes raw query terms into boolean operators, phrases, wildcards, and exclusions.
 * Builds secure parameterized SQL search clauses with unique placeholders per column
 * and explicit LIKE wildcard escaping compatible with native MariaDB prepared statements.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class SearchQueryParser
{
    private const string REGEX_WHITESPACE = '/\s+/';
    private const string CLAUSE_ALWAYS_TRUE = '1 = 1';
    private const string GLUE_AND = ' AND ';
    private const string ESCAPE_MYSQL = "ESCAPE '\\\\'";
    private const string ESCAPE_SQLITE = "ESCAPE '\\'";

    /**
     * Parses raw query string into tokens, phrases, and exclusions.
     *
     * @param string $query Raw query string.
     * @return array{phrases: list<string>, required: list<string>, excluded: list<string>, words: list<string>}
     */
    public function parse(string $query): array
    {
        $phrases = [];
        $required = [];
        $excluded = [];
        $words = [];

        $cleaned = (string) preg_replace_callback('/"([^"]+)"/', static function (array $m) use (&$phrases): string {
            $val = trim($m[1]);
            if ($val !== '') {
                $phrases[] = $val;
            }

            return ' ';
        }, $query);

        $tokens = preg_split(self::REGEX_WHITESPACE, trim($cleaned));
        if ($tokens === false) {
            $tokens = [];
        }

        foreach ($tokens as $token) {
            $t = trim($token);
            if ($t === '') {
                continue;
            }

            if (str_starts_with($t, '+') && mb_strlen($t) > 1) {
                $required[] = mb_substr($t, 1);
            } elseif (str_starts_with($t, '-') && mb_strlen($t) > 1) {
                $excluded[] = mb_substr($t, 1);
            } else {
                $words[] = ltrim($t, '+');
            }
        }

        return [
            'phrases'  => $phrases,
            'required' => $required,
            'excluded' => $excluded,
            'words'    => $words,
        ];
    }

    /**
     * Builds WHERE condition SQL fragment and populates parameter array with unique placeholders.
     *
     * @param list<string>         $columns SQL column expressions to search against.
     * @param string               $term    Search string.
     * @param SearchMode           $mode    Active search mode.
     * @param array<string, mixed> $params  Query parameters accumulator.
     * @param string               $prefix  Parameter prefix unique to query context.
     * @param string               $driver  PDO driver name ('mysql' or 'sqlite') for ESCAPE syntax.
     * @return string SQL boolean expression.
     */
    public function buildCondition(
        array $columns,
        string $term,
        SearchMode $mode,
        array &$params,
        string $prefix = 'sq_',
        string $driver = 'mysql'
    ): string {
        if ($columns === []) {
            return '1 = 0';
        }

        $escape = $this->resolveEscapeClause($driver);

        return match ($mode) {
            SearchMode::EXACT_PHRASE => $this->buildExactPhraseClause($columns, $term, $params, $prefix, $escape),
            SearchMode::WORDS_AND    => $this->buildWordsAndClause($columns, $term, $params, $prefix, $escape),
            SearchMode::WORDS_OR     => $this->buildWordsOrClause($columns, $term, $params, $prefix, $escape),
            SearchMode::PARTIAL      => $this->buildPartialClause($columns, $term, $params, $prefix, $escape),
            SearchMode::SMART        => $this->buildSmartClause($columns, $term, $params, $prefix, $escape),
        };
    }

    private function resolveEscapeClause(string $driver): string
    {
        return $driver === 'sqlite' ? self::ESCAPE_SQLITE : self::ESCAPE_MYSQL;
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildLikeDisjunction(
        array $columns,
        string $likePattern,
        string $paramBase,
        array &$params,
        string $escape
    ): string {
        $parts = [];
        foreach ($columns as $colIdx => $col) {
            $pName = sprintf(':%s_c%d', $paramBase, $colIdx);
            $params[$pName] = $likePattern;
            $parts[] = sprintf('%s LIKE %s %s', $col, $pName, $escape);
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildExactPhraseClause(
        array $columns,
        string $term,
        array &$params,
        string $prefix,
        string $escape
    ): string {
        $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards(trim($term)) . '%';

        return $this->buildLikeDisjunction($columns, $escaped, $prefix . 'phrase', $params, $escape);
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildWordsAndClause(
        array $columns,
        string $term,
        array &$params,
        string $prefix,
        string $escape
    ): string {
        $words = preg_split(self::REGEX_WHITESPACE, trim($term));
        if ($words === false || $words === []) {
            return self::CLAUSE_ALWAYS_TRUE;
        }

        $wordClauses = [];
        foreach ($words as $idx => $word) {
            $w = trim($word);
            if ($w === '') {
                continue;
            }
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($w) . '%';
            $wordClauses[] = $this->buildLikeDisjunction(
                $columns,
                $escaped,
                sprintf('%sw_and_%d', $prefix, $idx),
                $params,
                $escape
            );
        }

        return $wordClauses === [] ? self::CLAUSE_ALWAYS_TRUE : '(' . implode(self::GLUE_AND, $wordClauses) . ')';
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildWordsOrClause(
        array $columns,
        string $term,
        array &$params,
        string $prefix,
        string $escape
    ): string {
        $words = preg_split(self::REGEX_WHITESPACE, trim($term));
        if ($words === false || $words === []) {
            return self::CLAUSE_ALWAYS_TRUE;
        }

        $disjunctions = [];
        foreach ($words as $idx => $word) {
            $w = trim($word);
            if ($w === '') {
                continue;
            }
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($w) . '%';
            foreach ($columns as $colIdx => $col) {
                $pName = sprintf(':%sw_or_%d_c%d', $prefix, $idx, $colIdx);
                $params[$pName] = $escaped;
                $disjunctions[] = sprintf('%s LIKE %s %s', $col, $pName, $escape);
            }
        }

        return $disjunctions === [] ? self::CLAUSE_ALWAYS_TRUE : '(' . implode(' OR ', $disjunctions) . ')';
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildPartialClause(
        array $columns,
        string $term,
        array &$params,
        string $prefix,
        string $escape
    ): string {
        $words = preg_split(self::REGEX_WHITESPACE, trim($term));
        if ($words === false || $words === []) {
            return self::CLAUSE_ALWAYS_TRUE;
        }

        $clauses = [];
        foreach ($words as $idx => $word) {
            $clean = rtrim(trim($word), '*');
            if ($clean === '') {
                continue;
            }
            $escaped = SqlParameterSanitizer::escapeLikeWildcards($clean) . '%';
            $clauses[] = $this->buildLikeDisjunction(
                $columns,
                $escaped,
                sprintf('%spart_%d', $prefix, $idx),
                $params,
                $escape
            );
        }

        return $clauses === [] ? self::CLAUSE_ALWAYS_TRUE : '(' . implode(self::GLUE_AND, $clauses) . ')';
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildSmartClause(
        array $columns,
        string $term,
        array &$params,
        string $prefix,
        string $escape
    ): string {
        $parsed = $this->parse($term);
        $clauses = [];

        foreach ($parsed['phrases'] as $idx => $phrase) {
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($phrase) . '%';
            $clauses[] = $this->buildLikeDisjunction(
                $columns,
                $escaped,
                sprintf('%sphr_%d', $prefix, $idx),
                $params,
                $escape
            );
        }

        foreach ($parsed['required'] as $idx => $req) {
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($req) . '%';
            $clauses[] = $this->buildLikeDisjunction(
                $columns,
                $escaped,
                sprintf('%sreq_%d', $prefix, $idx),
                $params,
                $escape
            );
        }

        if ($parsed['words'] !== []) {
            $wClause = $this->buildWordsAndClause(
                $columns,
                implode(' ', $parsed['words']),
                $params,
                $prefix . 'sm_',
                $escape
            );
            if ($wClause !== self::CLAUSE_ALWAYS_TRUE) {
                $clauses[] = $wClause;
            }
        }

        foreach ($parsed['excluded'] as $idx => $excl) {
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($excl) . '%';
            foreach ($columns as $colIdx => $col) {
                $pName = sprintf(':%sexcl_%d_c%d', $prefix, $idx, $colIdx);
                $params[$pName] = $escaped;
                $clauses[] = sprintf('(%s IS NULL OR %s NOT LIKE %s %s)', $col, $col, $pName, $escape);
            }
        }

        return $clauses === [] ? self::CLAUSE_ALWAYS_TRUE : '(' . implode(self::GLUE_AND, $clauses) . ')';
    }
}
