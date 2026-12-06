<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders an instance-scoped `AmmonlyCalendarEngine` schedule inside a 12-column Record GridStack tile.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final class CalendarRecordWidgetRenderer implements RecordWidgetRendererInterface
{
    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'calendar' || $widget->name === 'record_calendar';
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
        unset($record, $tablePrefix);

        return [
            'target_module' => (string) ($widget->defaultParams['target_module'] ?? $moduleName),
            'timeline'      => [],
            'health'        => null,
        ];
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $params = $widget->defaultParams;
        $parentModule = $this->escAttr((string) ($params['parent_module'] ?? ($request->getAttribute('module') ?? '')));
        $targetModule = $this->escAttr((string) ($params['target_module'] ?? $parentModule));
        $recordId = max(0, (int) ($record['id'] ?? 0));
        $label = htmlspecialchars($widget->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<div class="card h-100 shadow-sm border-secondary-subtle d-flex flex-column" '
            . 'data-calendar-engine="1" '
            . 'data-target-module="' . $targetModule . '" '
            . 'data-parent-module="' . $parentModule . '" '
            . 'data-parent-record-id="' . $recordId . '" '
            . 'data-density="widget">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between gap-2">'
            . '<span class="fw-semibold text-body d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-calendar3 text-primary" aria-hidden="true"></i>' . $label . '</span>'
            . '<div class="btn-group btn-group-sm" role="group" aria-label="Calendar navigation">'
            . '<button type="button" class="btn btn-outline-secondary btn-icon" data-calendar-role="prev" '
            . 'title="Previous month" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>'
            . '<button type="button" class="btn btn-outline-secondary" data-calendar-role="today">Today</button>'
            . '<button type="button" class="btn btn-outline-secondary btn-icon" data-calendar-role="next" '
            . 'title="Next month" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>'
            . '</div></div>'
            . '<div class="px-3 py-1 border-bottom small fw-semibold text-secondary" '
            . 'data-calendar-role="period-label"></div>'
            . '<div class="card-body p-2 overflow-y-auto flex-grow-1" data-calendar-role="body"></div>'
            . '</div>';
    }

    private function escAttr(string $raw): string
    {
        return htmlspecialchars(strtolower(trim($raw)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
