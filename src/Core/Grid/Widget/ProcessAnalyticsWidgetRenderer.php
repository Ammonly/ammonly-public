<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders declarative Apache ECharts 6.1 & KPI summary tiles for Process Analytics:
 *  - `quota_attainment` (`process_targets` `#109`)
 *  - `weighted_forecast` (Nominal vs Weighted Forecast)
 *  - `stage_funnel_velocity` (Conversion Funnel & Stage Velocity)
 *  - `loss_reasons` (Transition Reasons Distribution)
 *
 * @package App\Core\Grid\Widget
 */
final readonly class ProcessAnalyticsWidgetRenderer implements WidgetRendererInterface
{
    public const string WIDGET_NAME = 'process_analytics_chart';
    private const int JSON_SAFE_MASK = 15;
    private const string SPAN_OPEN = '<span>';
    private const string SPAN_CLOSE = '</span>';

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
    ) {
        $resolvedPrefix = $defaultPrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->defaultPrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $module = strtolower(trim((string) (
            $relation->widgetParams['target_module'] ?? $relation->moduleName ?? ''
        )));
        $mode = (string) ($relation->widgetParams['chart_mode'] ?? 'stage_funnel_velocity');
        if (
            $module === ''
            || !$context->isAuthenticated()
            || $this->guard === null
            || !$this->guard->canView($context, 'module', $module)
        ) {
            return '<div class="p-3 text-secondary small">Analytics unavailable for current scope.</div>';
        }

        $snapshot = (new ProcessAnalyticsQueryService($this->pdo, $this->defaultPrefix, null, $this->guard))
            ->buildAnalyticsSnapshot($module, $this->defaultPrefix, $context, $this->guard);
        $echartsOption = $this->buildEchartsOption($mode, $snapshot);
        $encoded = $this->esc((string) json_encode($echartsOption, self::JSON_SAFE_MASK));
        $title = $this->esc($relation->label !== '' ? $relation->label : 'Process Analytics');

        return '<div class="card h-100 border-0 shadow-none d-flex flex-column" '
            . 'data-process-analytics-widget="1" data-chart-mode="' . $this->esc($mode) . '" '
            . 'data-echarts-option="' . $encoded . '">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between">'
            . '<span class="fw-semibold d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-bar-chart-steps text-primary" aria-hidden="true"></i>' . $title . self::SPAN_CLOSE
            . '</div>'
            . '<div class="card-body p-2 flex-grow-1" data-analytics-role="canvas">'
            . $this->renderFallbackSummaryHtml($mode, $snapshot)
            . '</div></div>';
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function buildEchartsOption(string $mode, array $snapshot): array
    {
        return match ($mode) {
            'quota_attainment' => [
                'tooltip' => ['trigger' => 'axis'],
                'xAxis'   => ['type' => 'category', 'data' => array_column($snapshot['quotas'] ?? [], 'name')],
                'yAxis'   => ['type' => 'value'],
                'series'  => [[
                    'type' => 'bar',
                    'name' => 'Attainment %',
                    'data' => array_column($snapshot['quotas'] ?? [], 'attainment_pct'),
                ]],
            ],
            'weighted_forecast' => [
                'tooltip' => ['trigger' => 'axis'],
                'xAxis'   => ['type' => 'category', 'data' => array_column($snapshot['forecast'] ?? [], 'month')],
                'yAxis'   => ['type' => 'value'],
                'series'  => [
                    [
                        'type' => 'bar',
                        'name' => 'Nominal',
                        'data' => array_column($snapshot['forecast'] ?? [], 'nominal'),
                    ],
                    [
                        'type' => 'bar',
                        'name' => 'Weighted',
                        'data' => array_column($snapshot['forecast'] ?? [], 'weighted'),
                    ],
                ],
            ],
            'loss_reasons' => [
                'tooltip' => ['trigger' => 'item'],
                'series'  => [[
                    'type' => 'pie',
                    'data' => array_map(static fn(array $r): array => [
                        'name'  => (string) ($r['label'] ?? ''),
                        'value' => (int) ($r['count'] ?? 0),
                    ], $snapshot['reasons'] ?? []),
                ]],
            ],
            default => [
                'tooltip' => ['trigger' => 'axis'],
                'xAxis'   => ['type' => 'category', 'data' => array_column($snapshot['funnel'] ?? [], 'label')],
                'yAxis'   => ['type' => 'value'],
                'series'  => [[
                    'type' => 'bar',
                    'name' => 'Records',
                    'data' => array_column($snapshot['funnel'] ?? [], 'count'),
                ]],
            ],
        };
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function renderFallbackSummaryHtml(string $mode, array $snapshot): string
    {
        if (empty($snapshot['configured'])) {
            return '<div class="text-secondary small p-2">Configure process_config_json to enable analytics.</div>';
        }
        if ($mode === 'quota_attainment') {
            $items = array_map(
                fn(array $q): string => '<li class="list-group-item py-1 px-2 d-flex justify-content-between small">'
                    . self::SPAN_OPEN . $this->esc((string) $q['name']) . self::SPAN_CLOSE
                    . '<strong>' . (float) $q['attainment_pct'] . '%</strong></li>',
                $snapshot['quotas'] ?? []
            );

            return '<ul class="list-group list-group-flush">' . implode('', $items) . '</ul>';
        }

        $items = array_map(
            fn(array $f): string => '<li class="list-group-item py-1 px-2 d-flex justify-content-between small">'
                . self::SPAN_OPEN . $this->esc((string) $f['label']) . self::SPAN_CLOSE
                . self::SPAN_OPEN . (int) $f['count'] . ' · ' . (float) $f['avg_velocity_hrs']
                . 'h' . self::SPAN_CLOSE . '</li>',
            $snapshot['funnel'] ?? []
        );

        return '<ul class="list-group list-group-flush">' . implode('', $items) . '</ul>';
    }

    private function esc(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
