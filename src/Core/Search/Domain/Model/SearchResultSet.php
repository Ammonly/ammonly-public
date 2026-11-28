<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Search Result Set Aggregate.
 *
 * Encapsulates the entire search response across all queried modules with execution metrics.
 *
 * @package App\Core\Search\Domain\Model
 */
final readonly class SearchResultSet implements JsonSerializable
{
    /**
     * SearchResultSet constructor.
     *
     * @param string                  $query           The original search term.
     * @param string                  $mode            The search execution mode used.
     * @param list<SearchResultGroup> $groups          Grouped module results.
     * @param int                     $totalResults    Total count across all modules.
     * @param float                   $executionTimeMs Execution duration in milliseconds.
     */
    public function __construct(
        public string $query,
        public string $mode,
        public array $groups,
        public int $totalResults,
        public float $executionTimeMs
    ) {
    }

    /**
     * Serializes result set to array for JSON responses.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function jsonSerialize(): array
    {
        return [
            'query'             => $this->query,
            'mode'              => $this->mode,
            'total_results'     => $this->totalResults,
            'modules_count'     => count($this->groups),
            'execution_time_ms' => $this->executionTimeMs,
            'groups'            => $this->groups,
        ];
    }
}
