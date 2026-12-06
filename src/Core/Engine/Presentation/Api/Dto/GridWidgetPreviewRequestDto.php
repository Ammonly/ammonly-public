<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/engine/widgets/preview`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class GridWidgetPreviewRequestDto
{
    /**
     * @param list<string>|null         $columns
     * @param array<string, mixed>|null $filters
     */
    public function __construct(
        #[Data('widget_type')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_-]+$/D', skipOnEmpty: true)]
        public string $widgetType = 'custom_chart',
        #[Data('source_module')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]+$/D', skipOnEmpty: true)]
        public string $sourceModule = '',
        #[Data('chart_type')]
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $chartType = null,
        #[Data('group_by')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $groupBy = null,
        #[Data('aggregate_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $aggregateField = null,
        #[Data('aggregate_function')]
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $aggregateFunction = null,
        #[Data('filter_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $filterId = null,
        #[Integer(min: 1, max: 500, skipOnEmpty: true)]
        public ?int $limit = null,
        #[Data('date_range')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $dateRange = null,
        #[Data('label_mode')]
        #[Trim]
        #[In(['label', 'value', 'both', 'percent', 'avatar', 'initials', ''], skipOnEmpty: true)]
        public ?string $labelMode = null,
        public ?array $columns = null,
        public ?array $filters = null,
        #[Data('geo_source')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $geoSource = null,
        #[Data('widget_params')]
        public ?array $widgetParams = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayloadArray(): array
    {
        $map = [
            'widget_type'        => $this->widgetType,
            'source_module'      => $this->sourceModule !== '' ? $this->sourceModule : null,
            'chart_type'         => $this->chartType,
            'group_by'           => $this->groupBy,
            'aggregate_field'    => $this->aggregateField,
            'aggregate_function' => $this->aggregateFunction,
            'filter_id'          => $this->filterId,
            'limit'              => $this->limit,
            'date_range'         => $this->dateRange,
            'label_mode'         => $this->labelMode,
            'columns'            => $this->columns,
            'filters'            => $this->filters,
            'geo_source'         => $this->geoSource,
            'widget_params'      => $this->widgetParams,
            'tier'               => $this->tier,
            'level'              => $this->level,
        ];

        return array_filter($map, static fn(mixed $v): bool => $v !== null);
    }
}
