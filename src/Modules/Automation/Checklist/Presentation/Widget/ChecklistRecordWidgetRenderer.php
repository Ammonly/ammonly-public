<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Checklist\Presentation\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Record Widget Renderer for Record Widget `#9` (`record_checklist` / `widget-checklist`).
 *
 * Renders a semantic container shell hydrated by `widget_checklist_tile.twig` and
 * `checklist-record-widget.js` inside the 12-column responsive GridStack canvas.
 *
 * @package App\Modules\Automation\Checklist\Presentation\Widget
 */
final readonly class ChecklistRecordWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';

    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'checklist' || $widget->name === 'record_checklist';
    }

    public function render(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        $label = htmlspecialchars($widget->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $recordId = (int) ($record['id'] ?? 0);

        return '<div class="card h-100 shadow-sm border-secondary-subtle ammonly-checklist-widget"'
            . ' data-checklist-record-id="' . $recordId . '">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center gap-2">'
            . '<i class="bi bi-list-check text-primary" aria-hidden="true"></i>'
            . '<span class="fw-semibold text-body">' . $label . '</span>'
            . self::DIV_CLOSE
            . '<div class="card-body p-3 text-body-secondary small" data-checklist-body>'
            . 'Checklist stages load automatically for configured modules.'
            . self::DIV_CLOSE
            . self::DIV_CLOSE;
    }
}
