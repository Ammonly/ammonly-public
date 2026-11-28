<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DataGrid Column Value Object.
 *
 * Encapsulates column properties including data key, label, sortability, filterability, and custom formatting.
 *
 * @package App\Core\Grid
 */
final readonly class Column
{
    /**
     * Column constructor.
     *
     * @param string $key Field key in database dataset.
     * @param string $label Human-readable column header text.
     * @param bool $isSortable True if column supports sorting.
     * @param bool $isFilterable True if column supports input filtering.
     * @param callable|null $formatter Custom row value formatting closure.
     * @param string|null $selectExpression SQL select expression (e.g. 'l.user_id' or 'u.username').
     * @param string|null $filterExpression SQL filter expression (e.g. 'u.username LIKE :filter_key').
     * @param FilterType $filterType UI control type for filtering (TEXT, SELECT, AUTOCOMPLETE).
     * @param string|null $autocompleteUrl API Endpoint for Autocomplete suggestions.
     * @param array<string|int, string>|null $filterOptions Select dropdown options [value => label].
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $isSortable = true,
        public bool $isFilterable = true,
        public mixed $formatter = null,
        public ?string $selectExpression = null,
        public ?string $filterExpression = null,
        public FilterType $filterType = FilterType::TEXT,
        public ?string $autocompleteUrl = null,
        public ?array $filterOptions = null
    ) {
    }

    /**
     * Formats a raw row value using custom formatter closure if available.
     *
     * @param mixed $value Raw database field value.
     * @param array<string, mixed> $row Entire database row array.
     * @return string Formatted HTML or text string.
     */
    public function format(mixed $value, array $row): string
    {
        if (is_callable($this->formatter)) {
            return (string)call_user_func($this->formatter, $value, $row);
        }

        return (string)($value ?? '');
    }
}
