<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for DataExchange API and HTMX export endpoints.
 *
 * @package App\Core\DataExchange\Application\Dto
 */
final readonly class ExportRequestDto
{
    /**
     * @param array<int|string, mixed>|string $selectedIds
     * @param array<int|string, mixed>        $fields
     * @param array<string, mixed>            $filters
     */
    public function __construct(
        #[Trim]
        #[In([
            ExportConfigDto::FORMAT_CSV,
            ExportConfigDto::FORMAT_XLSX,
            ExportConfigDto::FORMAT_JSON,
            ExportConfigDto::FORMAT_XML,
        ])]
        public string $format = ExportConfigDto::FORMAT_XLSX,
        #[Trim]
        #[In([
            ExportConfigDto::SCOPE_ALL,
            ExportConfigDto::SCOPE_FILTERED,
            ExportConfigDto::SCOPE_SELECTED,
        ])]
        public string $scope = ExportConfigDto::SCOPE_ALL,
        #[Data('selected_ids')]
        public array|string $selectedIds = [],
        public array $fields = [],
        #[In([',', ';', "\t", '|'])]
        public string $delimiter = ',',
        #[Data('include_bom')]
        public bool|int|string $includeBom = false,
        #[Data('filter_id')]
        public int|string|null $filterId = null,
        public array $filters = [],
    ) {
    }

    /**
     * Coerces array or comma-separated `selected_ids` input into a clean list of positive integer record IDs.
     *
     * @return list<int>
     */
    public function toRecordIds(): array
    {
        if (is_array($this->selectedIds)) {
            $rawItems = $this->selectedIds;
        } elseif ($this->selectedIds !== '') {
            $rawItems = explode(',', $this->selectedIds);
        } else {
            return [];
        }

        $ids = [];
        foreach ($rawItems as $item) {
            $parsed = $this->parsePositiveId($item);
            if ($parsed !== null) {
                $ids[] = $parsed;
            }
        }

        return array_values(array_unique($ids));
    }

    private function parsePositiveId(mixed $item): ?int
    {
        if (is_int($item) && $item > 0) {
            return $item;
        }
        if (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1) {
            $parsed = (int) trim($item);

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    /**
     * Normalizes selected export column keys into a clean non-empty string list.
     *
     * @return list<string>
     */
    public function toSelectedColumns(): array
    {
        $columns = [];
        foreach ($this->fields as $field) {
            if (is_scalar($field)) {
                $trimmed = trim((string) $field);
                if ($trimmed !== '') {
                    $columns[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    public function isIncludeBom(): bool
    {
        return (bool) filter_var($this->includeBom, FILTER_VALIDATE_BOOLEAN);
    }

    public function parseFilterId(): ?int
    {
        return $this->parsePositiveId($this->filterId);
    }

    /** @return array<string, mixed> */
    public function toFilters(): array
    {
        $clean = [];
        foreach ($this->filters as $key => $value) {
            if (!is_string($key) || $key === '' || str_starts_with($key, '_')) {
                continue;
            }
            if (is_scalar($value) || is_array($value)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    public function toExportConfig(string $moduleName): ExportConfigDto
    {
        return new ExportConfigDto(
            moduleName: $moduleName,
            format: $this->format,
            scope: $this->scope,
            recordIds: $this->toRecordIds(),
            selectedColumns: $this->toSelectedColumns(),
            csvDelimiter: $this->delimiter,
            includeBom: $this->isIncludeBom(),
            filterId: $this->parseFilterId(),
            filters: $this->toFilters(),
        );
    }
}
