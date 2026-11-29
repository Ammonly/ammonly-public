<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;

/**
 * Declarative parameter specification for an analytical report (date range, entity/company,
 * location, status, picklist, text, numeric, or boolean filter).
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
final readonly class ReportParameterDefinition
{
    /**
     * @param string                     $name          Parameter identifier (alphanumeric + underscore).
     * @param string                     $label         Human-readable label.
     * @param ReportParameterType        $type          Input type.
     * @param string|null                $filterColumn  Target SQL column (`alias.col` or `col`) for WHERE binding.
     * @param string                     $operator      Operator (`eq`, `in`, `between`, `gte`, `lte`, `like`).
     * @param bool                       $required      Whether execution requires a non-empty value.
     * @param mixed                      $defaultValue  Optional default parameter value.
     * @param array<string|int, string>  $options       Static choice dictionary (`value => label`).
     * @param array<string, string>|null $optionsSource Dynamic lookup (`table`, `id_column`, `label_column`, etc.).
     */
    public function __construct(
        public string $name,
        public string $label,
        public ReportParameterType $type = ReportParameterType::Text,
        public ?string $filterColumn = null,
        public string $operator = 'eq',
        public bool $required = false,
        public mixed $defaultValue = null,
        public array $options = [],
        public ?array $optionsSource = null,
    ) {
        if (preg_match('/^\w{1,64}$/', $this->name) !== 1) {
            throw new AnalyticalReportException(sprintf('Invalid report parameter name "%s".', $this->name));
        }
    }

    /**
     * Hydrates a parameter definition from a declarative configuration array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $name = trim((string) ($data['name'] ?? ''));
        $label = trim((string) ($data['label'] ?? $name));
        $type = self::parseType($data['type'] ?? ReportParameterType::Text);
        $operator = self::parseOperator($data['operator'] ?? null, $type);
        $rawCol = isset($data['filter_column']) ? trim((string) $data['filter_column']) : '';

        return new self(
            name: $name,
            label: $label !== '' ? $label : $name,
            type: $type,
            filterColumn: $rawCol !== '' ? $rawCol : null,
            operator: $operator,
            required: (bool) ($data['required'] ?? false),
            defaultValue: $data['default'] ?? $data['default_value'] ?? null,
            options: self::parseOptionsMap($data['options'] ?? null),
            optionsSource: self::parseOptionsSourceMap($data['options_source'] ?? null),
        );
    }

    private static function parseType(mixed $rawType): ReportParameterType
    {
        if ($rawType instanceof ReportParameterType) {
            return $rawType;
        }

        return ReportParameterType::tryFrom(strtolower(trim((string) $rawType))) ?? ReportParameterType::Text;
    }

    private static function parseOperator(mixed $rawOperator, ReportParameterType $type): string
    {
        $defaultOp = match ($type) {
            ReportParameterType::DateRange => 'between',
            ReportParameterType::MultiPicklist => 'in',
            default => 'eq',
        };
        $operator = strtolower(trim((string) ($rawOperator ?? $defaultOp)));
        if (!in_array($operator, ['eq', 'in', 'between', 'gte', 'lte', 'like'], true)) {
            throw new AnalyticalReportException(sprintf('Unsupported parameter operator "%s".', $operator));
        }

        return $operator;
    }

    /**
     * @return array<string|int, string>
     */
    private static function parseOptionsMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $options = [];
        foreach ($raw as $k => $v) {
            if (is_string($v) || is_numeric($v)) {
                $options[$k] = (string) $v;
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>|null
     */
    private static function parseOptionsSourceMap(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $optionsSource = [];
        foreach ($raw as $sk => $sv) {
            if (is_string($sk) && (is_string($sv) || is_numeric($sv))) {
                $optionsSource[$sk] = (string) $sv;
            }
        }

        return $optionsSource;
    }
}
