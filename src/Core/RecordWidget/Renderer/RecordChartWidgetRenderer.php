<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Record Chart Widget Renderer.
 *
 * Renders security-scoped analytical Apache ECharts 6.1 options and trends for a record/process.
 * Fails closed whenever `PermissionContext` is null/unauthenticated or `PermissionGuard` is absent.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final readonly class RecordChartWidgetRenderer implements RecordWidgetRendererInterface
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const string DIV_CLOSE = '</div>';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'chart' || $widget->name === 'record_chart';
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
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        unset($record);
        $targetModule = strtolower(trim((string) ($widget->defaultParams['target_module'] ?? $moduleName)));
        $activeGuard = $guard ?? $this->guard;
        $resolvedPrefix = $this->resolvePrefix($tablePrefix, $context);
        $funnel = [];

        if (
            $this->pdo !== null
            && $targetModule !== ''
            && $resolvedPrefix !== null
            && $context !== null
            && $context->isAuthenticated()
            && $activeGuard !== null
        ) {
            $snapshot = (new ProcessAnalyticsQueryService($this->pdo, $resolvedPrefix, null, $activeGuard))
                ->buildAnalyticsSnapshot($targetModule, $resolvedPrefix, $context, $activeGuard);
            $funnel = is_array($snapshot['funnel'] ?? null) ? $snapshot['funnel'] : [];
        }

        return [
            'target_module'  => $targetModule,
            'timeline'       => [],
            'health'         => null,
            'echarts_option' => [
                'tooltip' => ['trigger' => 'axis'],
                'xAxis'   => ['type' => 'category', 'data' => array_column($funnel, 'label')],
                'yAxis'   => ['type' => 'value'],
                'series'  => [[
                    'type' => 'bar',
                    'name' => 'Records',
                    'data' => array_column($funnel, 'count'),
                ]],
            ],
        ];
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $label = htmlspecialchars($widget->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $module = strtolower(trim((string) ($request->getAttribute('module') ?? ($record['module_name'] ?? ''))));
        $prefix = $this->resolveRequestPrefix($request, $context);
        $model = $this->hydrateTile($widget, $record, $module, $prefix, $context, $this->guard);
        $encoded = htmlspecialchars(
            (string) json_encode($model['echarts_option'], 15),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        return '<div class="card h-100 shadow-sm border-secondary-subtle d-flex flex-column" '
            . 'data-process-analytics-widget="1" data-echarts-option="' . $encoded . '">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center gap-2">'
            . '<i class="bi bi-bar-chart-fill text-primary fs-5" aria-hidden="true"></i>'
            . '<span class="fw-semibold text-body">' . $label . '</span>'
            . self::DIV_CLOSE
            . '<div class="card-body p-3 d-flex align-items-center justify-content-center flex-grow-1" '
            . 'data-analytics-role="canvas">'
            . '<div class="text-secondary small">Analytical chart view initialized.</div>'
            . self::DIV_CLOSE
            . self::DIV_CLOSE;
    }

    private function resolveRequestPrefix(ServerRequestInterface $request, PermissionContext $context): ?string
    {
        $rawAttr = $request->getAttribute('table_prefix') ?? $request->getAttribute('tier_prefix') ?? '';
        $attrPrefix = trim((string) $rawAttr);
        if (in_array($attrPrefix, self::VALID_PREFIXES, true)) {
            return $attrPrefix;
        }
        $level = trim((string) ($request->getAttribute('level') ?? ''));
        if ($level !== '') {
            $levelPrefix = (new TierPrefixResolver())->resolvePrefix($level);
            if (in_array($levelPrefix, self::VALID_PREFIXES, true)) {
                return $levelPrefix;
            }
        }

        return $this->resolvePrefix(null, $context);
    }

    private function resolvePrefix(?string $explicitPrefix, ?PermissionContext $context): ?string
    {
        if ($explicitPrefix !== null) {
            $trimmed = trim($explicitPrefix);

            return in_array($trimmed, self::VALID_PREFIXES, true) ? $trimmed : null;
        }
        if ($this->tablePrefix !== null) {
            $trimmed = trim($this->tablePrefix);

            return in_array($trimmed, self::VALID_PREFIXES, true) ? $trimmed : null;
        }
        $tier = $context !== null ? AppTier::tryFromTierId($context->actorTierId) : null;

        return $tier?->prefix();
    }
}
