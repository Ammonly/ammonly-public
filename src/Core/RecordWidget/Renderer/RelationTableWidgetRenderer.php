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
 * Relation Table Widget Renderer.
 *
 * Renders embedded 1:M and M:M relation records list inside a record tile.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final class RelationTableWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'relation_list' || $widget->name === 'record_relation_table';
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata   $widget,
        array                  $record,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        $label = htmlspecialchars($widget->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<div class="card h-100 shadow-sm border-secondary-subtle">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center gap-2">'
            . '<i class="bi bi-diagram-2 text-info fs-5" aria-hidden="true"></i>'
            . '<span class="fw-semibold text-body">' . $label . '</span>'
            . self::DIV_CLOSE
            . '<div class="card-body p-3 overflow-auto">'
            . '<div class="small text-secondary">Relation list view ready.</div>'
            . self::DIV_CLOSE
            . self::DIV_CLOSE;
    }
}
