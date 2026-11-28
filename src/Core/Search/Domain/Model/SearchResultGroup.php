<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Search Result Group Value Object.
 *
 * Groups results belonging to a single module with totals.
 *
 * @package App\Core\Search\Domain\Model
 */
final readonly class SearchResultGroup implements JsonSerializable
{
    /**
     * SearchResultGroup constructor.
     *
     * @param string             $moduleName  Module machine name.
     * @param string             $moduleLabel Module display label.
     * @param string             $iconClass   Module icon CSS class.
     * @param int                $totalCount  Total matching records in module.
     * @param list<SearchResult> $results     List of search result items.
     */
    public function __construct(
        public string $moduleName,
        public string $moduleLabel,
        public string $iconClass,
        public int $totalCount,
        public array $results
    ) {
    }

    /**
     * Serializes result group to array for JSON responses.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function jsonSerialize(): array
    {
        return [
            'module_name'  => $this->moduleName,
            'module_label' => $this->moduleLabel,
            'icon_class'   => $this->iconClass,
            'total_count'  => $this->totalCount,
            'count'        => count($this->results),
            'results'      => $this->results,
        ];
    }
}
