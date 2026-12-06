<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders the zero-hardcoding `0–100` Record Health Score, follow-up cadence indicator,
 * SLA state, and checklist/completeness breakdown for any record.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final readonly class KpiMetricsWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';
    private const string SPAN_CLOSE = '</span>';

    private RecordHealthScoreCalculator $calculator;

    public function __construct(?RecordHealthScoreCalculator $calculator = null)
    {
        $this->calculator = $calculator ?? new RecordHealthScoreCalculator();
    }

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'kpi_metric' || $widget->name === 'record_kpi_metrics';
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateTile(
        RecordWidgetMetadata $widget,
        array $record,
        string $moduleName,
        ?string $tablePrefix = null,
    ): array {
        $resolvedPrefix = $tablePrefix ?? AppTier::panel()->prefix();

        return [
            'target_module' => (string) ($widget->defaultParams['target_module'] ?? $moduleName),
            'timeline'      => [],
            'health'        => $this->calculator->calculate(
                $moduleName,
                $record,
                $widget->defaultParams,
                $resolvedPrefix
            ),
        ];
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $module = strtolower(trim((string) ($request->getAttribute('module') ?? ($record['module_name'] ?? ''))));
        $metrics = $this->calculator->calculate($module, $record, $widget->defaultParams);
        $label = $this->esc($widget->label !== '' ? $widget->label : 'Record Health & KPIs');
        $color = $this->esc($metrics['badge_color']);
        $grade = $this->esc(ucfirst($metrics['grade']));
        $score = (int) $metrics['score'];
        $nextBadge = $this->badgeHtml(
            $metrics['has_planned_followup'] ? 'success' : 'warning',
            $metrics['has_planned_followup'] ? 'Scheduled' : 'Missing Next Step'
        );
        $slaBadge = $this->badgeHtml(
            $metrics['sla_breached'] ? 'danger' : 'secondary',
            $metrics['sla_breached'] ? 'SLA Breached' : 'Within SLA'
        );

        return '<div class="card h-100 shadow-sm border-secondary-subtle" data-kpi-health-widget="1">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between gap-2">'
            . '<span class="fw-semibold text-body d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-heart-pulse text-' . $color . '" aria-hidden="true"></i>' . $label . self::SPAN_CLOSE
            . $this->badgeHtml($color, $grade)
            . self::DIV_CLOSE
            . '<div class="card-body p-3 d-flex align-items-center justify-content-around flex-wrap gap-2">'
            . $this->metricBlockHtml('Health Score', '<div class="fs-3 fw-bold text-' . $color
                . '" data-health-role="score">' . $score . '/100</div>')
            . $this->metricBlockHtml('Cadence', $nextBadge)
            . $this->metricBlockHtml('Stage SLA', $slaBadge)
            . self::DIV_CLOSE . self::DIV_CLOSE;
    }

    private function badgeHtml(string $color, string $text): string
    {
        return '<span class="badge bg-' . $color . '-subtle text-' . $color . ' border mt-1">'
            . $text . self::SPAN_CLOSE;
    }

    private function metricBlockHtml(string $caption, string $innerHtml): string
    {
        return '<div class="text-center px-2"><div class="text-secondary small">'
            . $caption . self::DIV_CLOSE . $innerHtml . self::DIV_CLOSE;
    }

    private function esc(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
