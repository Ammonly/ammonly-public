<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Formats multi-dimensional analytical rows into Chart.js datasets with palettes and drilldowns.
 */
final readonly class WidgetChartPayloadFormatter
{
    public const string COLOR_PRIMARY_DEFAULT = '#206bc4';

    public const array PALETTES = [
        'default' => [
            self::COLOR_PRIMARY_DEFAULT, '#4299e1', '#2fb344', '#f59f00', '#d63939',
            '#6f42c1', '#0ca678', '#17a2b8', '#fd7e14', '#e83e8c',
        ],
        'emerald' => [
            '#2fb344', '#0ca678', '#20c997', '#63e6be', '#38d9a9',
            '#099268', '#12b886', '#40c057', '#51cf66', '#8ce99a',
        ],
        'sunset'  => [
            '#f59f00', '#fd7e14', '#e8590c', '#d63939', '#e03131',
            '#f76707', '#ff922b', '#ffa94d', '#ffc078', '#ffd43b',
        ],
        'neon'    => [
            '#6f42c1', '#7950f2', '#ae3ec9', '#d6336c', '#f06595',
            '#be4bdb', '#9775fa', '#cc5de8', '#e599f7', '#f783ac',
        ],
    ];

    public function __construct(private WidgetDimensionResolver $dimensionResolver)
    {
    }

    /**
     * Resolves palette color hex strings.
     *
     * @param string $name
     * @return list<string>
     */
    public function resolvePalette(string $name): array
    {
        return self::PALETTES[$name] ?? self::PALETTES['default'];
    }

    /**
     * Formats 1D aggregated result rows into standard Chart.js payload.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param string                           $chartType
     * @param list<string>                     $palette
     * @param string                           $title
     * @param FieldMetadata|null               $groupByField
     * @return array{labels: list<string>, raw_labels: list<string>, datasets: list<array<string, mixed>>}
     */
    public function formatChartJsPayload(
        array $rows,
        string $chartType,
        array $palette,
        string $title = '',
        ?FieldMetadata $groupByField = null
    ): array {
        $labels = [];
        $rawLabels = [];
        $data = [];
        $bgColors = [];
        $borderColors = [];
        $isSingleColorType = in_array($chartType, ['line', 'area'], true);

        $colorIdx = 0;
        foreach ($rows as $row) {
            $raw = (string) $row['grp'];
            $rawLabels[] = $raw;
            $labels[] = $this->dimensionResolver->resolveDisplayLabel($groupByField, $raw);
            $data[] = (float) $row['val'];

            $color = $palette[$colorIdx % count($palette)];
            $bgColors[] = $isSingleColorType ? 'rgba(32, 107, 196, 0.2)' : $color;
            $borderColors[] = $isSingleColorType ? self::COLOR_PRIMARY_DEFAULT : $color;
            $colorIdx++;
        }

        $label = $title !== '' ? $title : 'Value';

        $dataset = [
            'label'           => $label,
            'data'            => $data,
            'backgroundColor' => $isSingleColorType ? ($bgColors[0] ?? self::COLOR_PRIMARY_DEFAULT) : $bgColors,
            'borderColor'     => $isSingleColorType
                ? ($borderColors[0] ?? self::COLOR_PRIMARY_DEFAULT)
                : $borderColors,
            'borderWidth'     => 2,
            'fill'            => $chartType === 'area',
            'tension'         => $chartType === 'line' || $chartType === 'area' ? 0.3 : 0,
        ];

        return [
            'labels'     => $labels,
            'raw_labels' => $rawLabels,
            'datasets'   => [$dataset],
        ];
    }

    /**
     * Builds drill-down structures for single filter chart.
     *
     * @param string                $moduleName
     * @param int|null              $filterId
     * @param string                $groupByFieldKey
     * @param list<string>          $rawLabels
     * @param array<string, string> $baseColumnFilters
     * @param string|null           $routeUrl
     * @return list<array{url: string, module: string, filter_id: int|null, column_filters: array<string, string>}>
     */
    public function buildSingleFilterDrilldowns(
        string $moduleName,
        ?int $filterId,
        string $groupByFieldKey,
        array $rawLabels,
        array $baseColumnFilters = [],
        ?string $routeUrl = null,
    ): array {
        $drilldowns = [];
        foreach ($rawLabels as $rawVal) {
            $cf = $baseColumnFilters;
            if ($groupByFieldKey !== '' && $rawVal !== WidgetDimensionResolver::LABEL_EMPTY) {
                $cf[$groupByFieldKey] = $rawVal;
            }
            $drilldowns[] = [
                'url'            => $this->dimensionResolver->buildDrilldownUrl($moduleName, $filterId, $cf, $routeUrl),
                'module'         => $moduleName,
                'filter_id'      => $filterId,
                'column_filters' => $cf,
            ];
        }

        return $drilldowns;
    }

    /**
     * Builds indexed lookup matrix and distinct sorted keys for 2D aggregation.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: list<string>, 1: list<string>, 2: array<string, array<string, float>>}
     */
    public function buildTwoDimensionalMatrix(array $rows): array
    {
        $distinctPrimary = [];
        $distinctSecondary = [];
        $matrix = [];

        foreach ($rows as $row) {
            $grp = (string) $row['grp'];
            $split = (string) $row['split'];
            $val = (float) $row['val'];

            if (!in_array($grp, $distinctPrimary, true)) {
                $distinctPrimary[] = $grp;
            }
            if (!in_array($split, $distinctSecondary, true)) {
                $distinctSecondary[] = $split;
            }

            $matrix[$grp][$split] = $val;
        }

        return [$distinctPrimary, $distinctSecondary, $matrix];
    }

    /**
     * Builds two-dimensional datasets aligned against primary dimension.
     *
     * @param list<string>                           $distinctPrimary
     * @param list<string>                           $distinctSecondary
     * @param array<string, array<string, float>>    $matrix
     * @param list<string>                        $palette
     * @param string                              $chartType
     * @param FieldMetadata|null                  $splitField
     * @param array<string, mixed>                $context Keys: moduleName, filterId, groupCol, splitCol
     * @return list<array<string, mixed>>
     */
    public function buildTwoDimensionalDatasets(
        array $distinctPrimary,
        array $distinctSecondary,
        array $matrix,
        array $palette,
        string $chartType,
        ?FieldMetadata $splitField,
        array $context
    ): array {
        $moduleName = (string) ($context['moduleName'] ?? '');
        $filterId = isset($context['filterId']) ? (int) $context['filterId'] : null;
        $groupCol = (string) ($context['groupCol'] ?? '');
        $splitCol = (string) ($context['splitCol'] ?? '');
        $datasets = [];
        $colorIdx = 0;

        foreach ($distinctSecondary as $secVal) {
            $data = [];
            $drilldowns = [];
            $secLabel = $this->dimensionResolver->resolveDisplayLabel($splitField, $secVal);

            foreach ($distinctPrimary as $primVal) {
                $val = $matrix[$primVal][$secVal] ?? 0.0;
                $data[] = $val;

                $cf = [];
                if ($primVal !== WidgetDimensionResolver::LABEL_EMPTY) {
                    $cf[$groupCol] = $primVal;
                }
                if ($secVal !== WidgetDimensionResolver::LABEL_EMPTY) {
                    $cf[$splitCol] = $secVal;
                }

                $drilldowns[] = [
                    'url'            => $this->dimensionResolver->buildDrilldownUrl($moduleName, $filterId, $cf),
                    'module'         => $moduleName,
                    'filter_id'      => $filterId,
                    'column_filters' => $cf,
                ];
            }

            $color = $palette[$colorIdx % count($palette)];
            $datasets[] = [
                'label'           => $secLabel,
                'data'            => $data,
                'drilldown'       => $drilldowns,
                'backgroundColor' => $chartType === 'area'
                    ? "rgba(" . implode(',', $this->hexToRgb($color)) . ", 0.2)"
                    : $color,
                'borderColor'     => $color,
                'borderWidth'     => 2,
                'fill'            => $chartType === 'area',
                'tension'         => in_array($chartType, ['line', 'area'], true) ? 0.3 : 0,
            ];
            $colorIdx++;
        }

        return $datasets;
    }

    /**
     * Aligns multi-filter datasets against unified label set and attaches drilldowns.
     *
     * @param list<string>               $allLabels
     * @param list<string>               $allDisplayLabels
     * @param list<array<string, mixed>> $rawDatasets
     * @param string                     $moduleName
     * @param string                     $groupByFieldKey
     * @return array<string, mixed>
     */
    public function alignMultiFilterDatasets(
        array $allLabels,
        array $allDisplayLabels,
        array $rawDatasets,
        string $moduleName,
        string $groupByFieldKey
    ): array {
        $finalDatasets = [];
        foreach ($rawDatasets as $ds) {
            /** @var array<string, float> $dataMap */
            $dataMap = $ds['dataMap'];
            $filterId = (int) ($ds['filter_id'] ?? 0);
            $alignedData = [];
            $drilldowns = [];

            foreach ($allLabels as $label) {
                $alignedData[] = $dataMap[$label] ?? 0.0;
                $drilldowns[] = [
                    'url'            => $this->dimensionResolver->buildDrilldownUrl(
                        $moduleName,
                        $filterId > 0 ? $filterId : null,
                        [$groupByFieldKey => $label !== WidgetDimensionResolver::LABEL_EMPTY ? $label : '']
                    ),
                    'module'         => $moduleName,
                    'filter_id'      => $filterId > 0 ? $filterId : null,
                    'column_filters' => [
                        $groupByFieldKey => $label !== WidgetDimensionResolver::LABEL_EMPTY ? $label : '',
                    ],
                ];
            }

            $finalDatasets[] = [
                'label'           => $ds['label'],
                'filter_id'       => $filterId,
                'data'            => $alignedData,
                'drilldown'       => $drilldowns,
                'backgroundColor' => $ds['backgroundColor'],
                'borderColor'     => $ds['borderColor'],
                'borderWidth'     => 2,
            ];
        }

        return [
            'labels'         => $allDisplayLabels,
            'raw_labels'     => $allLabels,
            'datasets'       => $finalDatasets,
            'drilldown_meta' => [
                'module'         => $moduleName,
                'base_filter_id' => null,
                'group_by_field' => $groupByFieldKey,
                'split_by_field' => null,
            ],
        ];
    }

    /**
     * Converts hex color string to RGB triplets.
     *
     * @param string $hex
     * @return array{int, int, int}
     */
    private function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $val = hexdec($hex);
        return [($val >> 16) & 255, ($val >> 8) & 255, $val & 255];
    }
}
