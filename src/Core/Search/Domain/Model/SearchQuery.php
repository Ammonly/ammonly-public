<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Search\Domain\Exception\SearchException;

/**
 * Search Query Value Object.
 *
 * Encapsulates search term, execution mode, module scoping, and pagination limits.
 *
 * @package App\Core\Search\Domain\Model
 */
final readonly class SearchQuery
{
    public const int DEFAULT_LIMIT_PER_MODULE = 5;
    public const int MAX_LIMIT_PER_MODULE = 50;
    public const int MAX_TOTAL_RESULTS = 50;
    public const int MAX_TERM_LENGTH = 255;
    public const int MIN_TERM_LENGTH = 2;

    public string $term;

    /**
     * SearchQuery constructor.
     *
     * @param string       $term            Raw search expression.
     * @param SearchMode   $mode            Search execution mode.
     * @param list<string> $modules         Target module names (empty for all accessible).
     * @param int          $limitPerModule  Maximum records returned per module.
     * @throws SearchException When the search term is empty or too short.
     */
    public function __construct(
        string $term,
        public SearchMode $mode = SearchMode::SMART,
        public array $modules = [],
        public int $limitPerModule = self::DEFAULT_LIMIT_PER_MODULE
    ) {
        $trimmed = trim($term);
        if ($trimmed === '') {
            throw new SearchException('Search query term cannot be empty.');
        }

        if (mb_strlen($trimmed) > self::MAX_TERM_LENGTH) {
            $trimmed = mb_substr($trimmed, 0, self::MAX_TERM_LENGTH);
        }

        $this->term = $trimmed;
    }

    /**
     * A single non-numeric character matches almost every row of every module, so it is never executed.
     * A single digit stays searchable because it can be a record number.
     */
    public function isTooShortToExecute(): bool
    {
        return mb_strlen($this->term) < self::MIN_TERM_LENGTH && !ctype_digit($this->term);
    }

    /** True for 1–2 digit pure numeric lookups (`"5"`, `"12"`), matched by exact ID and sargable title prefix. */
    public function isShortNumericTerm(): bool
    {
        return mb_strlen($this->term) <= self::MIN_TERM_LENGTH && ctype_digit($this->term);
    }

    /** True for 2-character non-numeric terms (`"ab"`), matched strictly by sargable title prefix. */
    public function isShortPrefixOnlyTerm(): bool
    {
        return mb_strlen($this->term) === self::MIN_TERM_LENGTH && !ctype_digit($this->term);
    }

    /**
     * Creates a new instance with a clamped limit.
     *
     * @param int $limit Target limit.
     * @return self New instance.
     */
    public function withLimit(int $limit): self
    {
        $clamped = max(1, min(self::MAX_LIMIT_PER_MODULE, $limit));

        return new self($this->term, $this->mode, $this->modules, $clamped);
    }
}
