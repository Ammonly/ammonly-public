<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;

/**
 * Composable scope envelope for multi-surface view primitives (`AmmonlyKanbanEngine`, `AmmonlyCalendarEngine`).
 *
 * Allows mounting the same engine on module lists, record views, `1:M`/`M:M` relation tabs,
 * GridStack widgets, and Quick-Peek / Follow-up drawers without hardcoded module assumptions.
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class EngineViewScopeDto
{
    public const string DENSITY_FULL = 'full';
    public const string DENSITY_TAB = 'tab';
    public const string DENSITY_WIDGET = 'widget';

    private const array VALID_DENSITIES = [
        self::DENSITY_FULL,
        self::DENSITY_TAB,
        self::DENSITY_WIDGET,
    ];

    public function __construct(
        public string $targetModule,
        public ?string $parentModule = null,
        public ?int $parentRecordId = null,
        public ?string $relationField = null,
        public ?int $filterId = null,
        public ?string $groupByField = null,
        public ?string $pipelineType = null,
        public ?string $currency = null,
        public ?string $dateStartField = null,
        public ?string $dateEndField = null,
        public int $limitPerColumn = 25,
        public int $columnOffset = 0,
        public ?string $columnKey = null,
        public string $density = self::DENSITY_FULL,
    ) {
    }

    /**
     * Hydrates and sanitizes scope parameters from HTTP query params.
     *
     * @param array<string, mixed> $params
     */
    public static function fromQueryParams(string $targetModule, array $params): self
    {
        $rawDensity = strtolower(trim((string) ($params['density'] ?? self::DENSITY_FULL)));
        $density = in_array($rawDensity, self::VALID_DENSITIES, true) ? $rawDensity : self::DENSITY_FULL;
        $rawLimit = isset($params['limit_per_column']) ? (int) $params['limit_per_column'] : 25;
        $limit = max(5, min(100, $rawLimit));
        $offset = isset($params['column_offset']) ? max(0, (int) $params['column_offset']) : 0;

        return new self(
            targetModule: strtolower(trim(str_replace('-', '_', $targetModule))),
            parentModule: self::cleanIdentifier($params['parent_module'] ?? null),
            parentRecordId: self::positiveInt($params['parent_record_id'] ?? null),
            relationField: self::cleanIdentifier($params['relation_field'] ?? null),
            filterId: self::positiveInt($params['filter_id'] ?? null),
            groupByField: self::cleanIdentifier($params['group_by'] ?? null),
            pipelineType: self::cleanScalar($params['pipeline_type'] ?? null),
            currency: self::cleanScalar($params['currency'] ?? null),
            dateStartField: self::cleanIdentifier($params['date_start_field'] ?? null),
            dateEndField: self::cleanIdentifier($params['date_end_field'] ?? null),
            limitPerColumn: $limit,
            columnOffset: $offset,
            columnKey: self::cleanScalar($params['column_key'] ?? null),
            density: $density,
        );
    }

    public function hasParentScope(): bool
    {
        return $this->parentModule !== null && $this->parentRecordId !== null && $this->parentRecordId > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target_module'    => $this->targetModule,
            'parent_module'    => $this->parentModule,
            'parent_record_id' => $this->parentRecordId,
            'relation_field'   => $this->relationField,
            'filter_id'        => $this->filterId,
            'group_by'         => $this->groupByField,
            'pipeline_type'    => $this->pipelineType,
            'currency'         => $this->currency,
            'limit_per_column' => $this->limitPerColumn,
            'density'          => $this->density,
        ];
    }

    private static function cleanIdentifier(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $normalized = strtolower(trim(str_replace('-', '_', $raw)));

        return $normalized !== '' && SqlIdentifierValidator::isValid($normalized) ? $normalized : null;
    }

    private static function cleanScalar(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed !== '' && strlen($trimmed) <= 64 ? $trimmed : null;
    }

    private static function positiveInt(mixed $raw): ?int
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $val = (int) $raw;

        return $val > 0 ? $val : null;
    }
}
