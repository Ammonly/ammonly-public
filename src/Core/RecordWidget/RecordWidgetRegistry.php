<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\Renderer\CalendarRecordWidgetRenderer;
use App\Core\RecordWidget\Renderer\KanbanRecordWidgetRenderer;
use App\Core\RecordWidget\Renderer\KpiMetricsWidgetRenderer;
use App\Core\RecordWidget\Renderer\QuickActionsWidgetRenderer;
use App\Core\RecordWidget\Renderer\RecordChartWidgetRenderer;
use App\Core\RecordWidget\Renderer\TimelineWidgetRenderer;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Record Widget Registry.
 *
 * Central registry holding all `RecordWidgetRendererInterface` implementations
 * for single-record SSR rendering and structured GridStack canvas tile hydration.
 *
 * @package App\Core\RecordWidget
 */
final class RecordWidgetRegistry
{
    /**
     * @var array<int, RecordWidgetRendererInterface>
     */
    private array $renderers = [];

    /**
     * @param array<int, RecordWidgetRendererInterface> $renderers Initial renderers.
     */
    public function __construct(array $renderers = [])
    {
        foreach ($renderers as $renderer) {
            $this->addRenderer($renderer);
        }
    }

    /**
     * Builds the default registry populated with all core non-structural Record Widget renderers.
     */
    public static function createDefault(
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
    ): self {
        return new self([
            new TimelineWidgetRenderer(new RecordTimelineAggregatorService($pdo, $tablePrefix, $guard), $guard),
            new KpiMetricsWidgetRenderer(new RecordHealthScoreCalculator($pdo, $tablePrefix)),
            new KanbanRecordWidgetRenderer(),
            new CalendarRecordWidgetRenderer(),
            new QuickActionsWidgetRenderer(),
            new RecordChartWidgetRenderer($pdo, $tablePrefix, $guard),
        ]);
    }

    public function addRenderer(RecordWidgetRendererInterface $renderer): void
    {
        $this->renderers[] = $renderer;
    }

    public function getRenderer(RecordWidgetMetadata $widget): ?RecordWidgetRendererInterface
    {
        return array_find(
            $this->renderers,
            static fn(RecordWidgetRendererInterface $renderer): bool => $renderer->supports($widget)
        );
    }

    /**
     * Hydrates a structured view-model payload for Twig `custom_record_widget_tiles.twig` via the matching renderer.
     *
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
        $renderer = $this->getRenderer($widget);
        if ($renderer instanceof TimelineWidgetRenderer || $renderer instanceof RecordChartWidgetRenderer) {
            return $renderer->hydrateTile($widget, $record, $moduleName, $tablePrefix, $context, $guard);
        }
        if ($renderer !== null && method_exists($renderer, 'hydrateTile')) {
            /** @var array<string, mixed> */
            return $renderer->hydrateTile($widget, $record, $moduleName, $tablePrefix ?? AppTier::panel()->prefix());
        }

        return [
            'target_module'  => (string) ($widget->defaultParams['target_module'] ?? $moduleName),
            'timeline'       => [],
            'health'         => null,
            'echarts_option' => null,
        ];
    }

    /**
     * Dispatches SSR HTML rendering of a record widget.
     *
     * @param array<string, mixed> $record
     */
    public function renderWidget(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $renderer = $this->getRenderer($widget);
        if ($renderer === null) {
            return '<div class="alert alert-warning p-2 small m-2">Renderer not found for widget: '
                . htmlspecialchars($widget->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</div>';
        }

        return $renderer->render($widget, $record, $request, $context);
    }
}
