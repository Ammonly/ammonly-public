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
 * Quick Actions Widget Renderer.
 *
 * Renders quick operational action buttons (email, call, new ticket, new opportunity) on record tile.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final class QuickActionsWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'quick_actions' || $widget->name === 'record_quick_actions';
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
            'quick_actions' => true,
        ];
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
            . '<i class="bi bi-lightning-charge-fill text-warning fs-5" aria-hidden="true"></i>'
            . '<span class="fw-semibold text-body">' . $label . '</span>'
            . self::DIV_CLOSE
            . '<div class="card-body p-2.5 d-flex align-items-center gap-2 flex-wrap">'
            . '<button type="button" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1">'
            . '<i class="bi bi-envelope"></i> E-mail</button>'
            . '<button type="button" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1">'
            . '<i class="bi bi-telephone"></i> Call</button>'
            . self::DIV_CLOSE
            . self::DIV_CLOSE;
    }
}
