<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders an instance-scoped `AmmonlyKanbanEngine` board inside a 12-column Record GridStack tile.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final class KanbanRecordWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'kanban' || $widget->name === 'record_kanban';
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
            'target_module'  => (string) ($widget->defaultParams['target_module'] ?? $moduleName),
            'relation_field' => isset($widget->defaultParams['relation_field'])
                ? (string) $widget->defaultParams['relation_field']
                : null,
            'timeline'       => [],
            'health'         => null,
        ];
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata $widget,
        array $record,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        unset($context);
        $params = $widget->defaultParams;
        $parentModule = $this->escAttr((string) ($params['parent_module'] ?? ($request->getAttribute('module') ?? '')));
        $targetModule = $this->escAttr((string) ($params['target_module'] ?? $parentModule));
        $recordId = max(0, (int) ($record['id'] ?? 0));
        $label = htmlspecialchars($widget->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $basePath = $this->resolveBasePath($request);
        $apiEndpoint = htmlspecialchars($basePath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '/api/v1/engine/' . $targetModule . '/kanban';

        return '<div class="card h-100 shadow-sm border-secondary-subtle d-flex flex-column" '
            . 'data-kanban-engine="1" '
            . 'data-module="' . $targetModule . '" '
            . 'data-parent-module="' . $parentModule . '" '
            . 'data-parent-record-id="' . $recordId . '" '
            . 'data-density="widget" '
            . 'data-api-endpoint="' . $apiEndpoint . '">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between gap-2">'
            . '<span class="fw-semibold text-body d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-kanban text-primary" aria-hidden="true"></i>' . $label
            . ' <span class="badge bg-primary-subtle text-primary" data-kanban-role="total-count">0</span></span>'
            . '<button type="button" class="btn btn-icon btn-sm btn-ghost-secondary" data-kanban-role="refresh" '
            . 'title="Refresh" aria-label="Refresh"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></button>'
            . self::DIV_CLOSE
            . '<div class="card-body p-2 overflow-x-auto flex-grow-1" data-kanban-role="viewport">'
            . '<div class="d-none" data-kanban-role="loader"></div>'
            . '<div class="d-flex gap-2 align-items-start" data-kanban-role="columns"></div>'
            . '<div class="mt-2 d-none" data-kanban-role="dock-zones"></div>'
            . self::DIV_CLOSE
            . '<div class="d-none border-top p-2" data-kanban-role="reason-modal"></div>'
            . '<div class="d-none border-top p-2" data-kanban-role="quick-peek"></div>'
            . '<span class="visually-hidden" data-kanban-role="live-announcer" aria-live="polite"></span>'
            . self::DIV_CLOSE;
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = trim((string) $request->getAttribute('base_path', ''));
        if ($attr !== '' && $attr !== '/') {
            return '/' . trim($attr, '/');
        }
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if ($tierAlt !== '' && preg_match('#^/(' . $tierAlt . ')(?=/|$)#', $request->getUri()->getPath(), $m) === 1) {
            return '/' . $m[1];
        }

        return '';
    }

    private function escAttr(string $raw): string
    {
        return htmlspecialchars(strtolower(trim($raw)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
