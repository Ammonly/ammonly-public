<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;

/**
 * Declarative column specification for an analytical report, including display formatting
 * and automatic footer summary functions (`SUM`, `AVG`, `COUNT`, `MIN`, `MAX`).
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
final readonly class ReportColumnDefinition
{
    /** @var list<string> */
    private const array ALLOWED_TYPES = [
        'string', 'number', 'currency', 'integer', 'date', 'datetime', 'percent', 'boolean',
    ];

    /**
     * @param string                  $key        Result column alias (`[a-zA-Z0-9_]{1,64}`).
     * @param string                  $label      Display header title.
     * @param string|null             $expression Optional SQL column or aggregate expression for structured queries.
     * @param string                  $type       Display data type (`string`, `number`, `currency`, `integer`, etc.).
     * @param list<ReportSummaryType> $summaries  Footer summary aggregations to compute automatically.
     * @param int                     $precision  Decimal rounding precision for numeric/average values.
     * @param string                  $align      Cell text alignment (`left`, `right`, `center`).
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $expression = null,
        public string $type = 'string',
        public array $summaries = [],
        public int $precision = 2,
        public string $align = 'left',
    ) {
        if (preg_match('/^\w{1,64}$/', $this->key) !== 1) {
            throw new AnalyticalReportException(sprintf('Invalid report column key "%s".', $this->key));
        }
    }

    /**
     * Hydrates a column definition from a declarative configuration array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $key = trim((string) ($data['key'] ?? ''));
        $label = trim((string) ($data['label'] ?? $key));
        $rawType = strtolower(trim((string) ($data['type'] ?? 'string')));
        $type = in_array($rawType, self::ALLOWED_TYPES, true) ? $rawType : 'string';
        $isNumeric = in_array($type, ['number', 'currency', 'integer', 'percent'], true);
        $defaultAlign = $isNumeric ? 'right' : 'left';
        $rawAlign = strtolower(trim((string) ($data['align'] ?? $defaultAlign)));
        $align = in_array($rawAlign, ['left', 'right', 'center'], true) ? $rawAlign : $defaultAlign;
        $defaultPrecision = $type === 'integer' ? 0 : 2;
        $precision = max(0, min(6, (int) ($data['precision'] ?? $defaultPrecision)));
        $rawExpr = isset($data['expression']) ? trim((string) $data['expression']) : '';

        return new self(
            key: $key,
            label: $label !== '' ? $label : $key,
            expression: $rawExpr !== '' ? $rawExpr : null,
            type: $type,
            summaries: self::parseSummaries($data['summaries'] ?? $data['summary'] ?? []),
            precision: $precision,
            align: $align,
        );
    }

    /**
     * @return list<ReportSummaryType>
     */
    private static function parseSummaries(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif ($raw !== null && $raw !== '') {
            $items = [$raw];
        }

        $resolved = [];
        foreach ($items as $item) {
            $parsed = $item instanceof ReportSummaryType
                ? $item
                : ReportSummaryType::tryFrom(strtolower(trim((string) $item)));
            if ($parsed !== null && !in_array($parsed, $resolved, true)) {
                $resolved[] = $parsed;
            }
        }

        return $resolved;
    }
}
