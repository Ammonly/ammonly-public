<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object configuring tabular record export parameters and formats.
 *
 * @package App\Core\DataExchange\Domain\Model
 */
final readonly class ExportConfigDto
{
    public const string FORMAT_CSV = 'csv';
    public const string FORMAT_XLSX = 'xlsx';
    public const string FORMAT_JSON = 'json';
    public const string FORMAT_XML = 'xml';

    public const string SCOPE_SELECTED = 'selected';
    public const string SCOPE_FILTERED = 'filtered';
    public const string SCOPE_ALL = 'all';

    /**
     * ExportConfigDto constructor.
     *
     * @param string        $moduleName      Target module machine name.
     * @param string        $format          Desired export format (csv, xlsx).
     * @param string        $scope           Export record scope (selected, filtered, all).
     * @param list<int>     $recordIds       Explicit IDs if scope is selected.
     * @param list<string>  $selectedColumns Field keys to export (empty means all standard fields).
     * @param string        $csvDelimiter    CSV cell delimiter character (, or ;).
     * @param bool          $includeBom      Include UTF-8 Byte Order Mark for Excel compatibility.
     * @param int|null               $filterId        Active DataGrid filter ID if scope is filtered.
     * @param array<string, mixed>   $filters         Active DataGrid column filters if scope is filtered.
     */
    public function __construct(
        public string $moduleName,
        public string $format = self::FORMAT_CSV,
        public string $scope = self::SCOPE_ALL,
        public array $recordIds = [],
        public array $selectedColumns = [],
        public string $csvDelimiter = ',',
        public bool $includeBom = true,
        public ?int $filterId = null,
        public array $filters = []
    ) {
    }

    /**
     * Creates an ExportConfigDto from raw array parameters.
     *
     * @param array<string, mixed> $data Request parameters.
     * @return self Populated export configuration.
     */
    public static function fromArray(array $data): self
    {
        $rawIds = (array) ($data['record_ids'] ?? []);
        $intIds = [];
        foreach ($rawIds as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $intIds[] = (int) $id;
            }
        }

        $rawColumns = (array) ($data['selected_columns'] ?? []);
        $cleanColumns = array_values(array_filter(array_map('strval', $rawColumns)));

        return new self(
            moduleName:      (string) ($data['module_name'] ?? ''),
            format:          (string) ($data['format'] ?? self::FORMAT_CSV),
            scope:           (string) ($data['scope'] ?? self::SCOPE_ALL),
            recordIds:       $intIds,
            selectedColumns: $cleanColumns,
            csvDelimiter:    (string) ($data['csv_delimiter'] ?? ','),
            includeBom:      (bool) ($data['include_bom'] ?? true),
            filterId:        isset($data['filter_id']) && is_numeric($data['filter_id'])
                ? (int) $data['filter_id']
                : null,
            filters:         isset($data['filters']) && is_array($data['filters']) ? $data['filters'] : []
        );
    }

    /**
     * Serializes configuration to array.
     *
     * @return array<string, mixed> Serialized parameters.
     */
    public function toArray(): array
    {
        return [
            'module_name'      => $this->moduleName,
            'format'           => $this->format,
            'scope'            => $this->scope,
            'record_ids'       => $this->recordIds,
            'selected_columns' => $this->selectedColumns,
            'csv_delimiter'    => $this->csvDelimiter,
            'include_bom'      => $this->includeBom,
            'filter_id'        => $this->filterId,
            'filters'          => $this->filters,
        ];
    }
}
