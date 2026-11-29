<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders the unified 360-degree Live Record Timeline with `@mention` quick note composer,
 * source/type filtering, and security-scoped chronological activity feed.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final readonly class TimelineWidgetRenderer implements RecordWidgetRendererInterface
{
    private const string DIV_CLOSE = '</div>';
    private const string SPAN_CLOSE = '</span>';

    private RecordTimelineAggregatorService $aggregator;

    public function __construct(
        ?RecordTimelineAggregatorService $aggregator = null,
        private ?PermissionGuard $guard = null,
    ) {
        $this->aggregator = $aggregator ?? new RecordTimelineAggregatorService(null, null, $guard);
    }

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->widgetType === 'timeline' || $widget->name === 'record_timeline';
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
        $recordId = max(0, (int) ($record['id'] ?? 0));
        $sources = is_array($widget->defaultParams['sources'] ?? null)
            ? array_values(array_filter($widget->defaultParams['sources'], 'is_string'))
            : null;
        $effectiveGuard = $guard ?? $this->guard;
        $agg = $effectiveGuard !== null ? $this->aggregator->withGuard($effectiveGuard) : $this->aggregator;

        return [
            'target_module' => (string) ($widget->defaultParams['target_module'] ?? $moduleName),
            'timeline'      => ($moduleName !== '' && $recordId > 0 && $context !== null && $context->isAuthenticated())
                ? $agg->aggregateStream($moduleName, $recordId, $sources, null, 30, $tablePrefix, $context)
                : [],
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
        $module = strtolower(trim((string) ($request->getAttribute('module') ?? ($record['module_name'] ?? ''))));
        $recordId = max(0, (int) ($record['id'] ?? 0));
        $sources = is_array($widget->defaultParams['sources'] ?? null)
            ? array_values(array_filter($widget->defaultParams['sources'], 'is_string'))
            : null;
        $prefix = $this->resolvePrefix($request, $context);
        $agg = $this->guard !== null ? $this->aggregator->withGuard($this->guard) : $this->aggregator;
        $entries = ($module !== '' && $recordId > 0 && $context->isAuthenticated())
            ? $agg->aggregateStream($module, $recordId, $sources, null, 25, $prefix, $context)
            : [];

        $label = $this->esc($widget->label !== '' ? $widget->label : 'Activity Timeline');
        $modAttr = $this->esc($module);

        return '<div class="card h-100 shadow-sm border-secondary-subtle d-flex flex-column" '
            . 'data-timeline-widget="1" data-module="' . $modAttr . '" data-record-id="' . $recordId . '">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between gap-2">'
            . '<span class="fw-semibold text-body d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-clock-history text-warning" aria-hidden="true"></i>' . $label . self::SPAN_CLOSE
            . $this->renderFilterButtonsHtml()
            . self::DIV_CLOSE
            . $this->renderComposerHtml()
            . '<div class="card-body p-3 overflow-auto flex-grow-1" data-timeline-role="feed">'
            . $this->renderEntriesHtml($entries, $record)
            . self::DIV_CLOSE . self::DIV_CLOSE;
    }

    private function resolvePrefix(ServerRequestInterface $request, PermissionContext $context): ?string
    {
        $attr = trim((string) ($request->getAttribute('table_prefix') ?? $request->getAttribute('tier_prefix') ?? ''));
        if (TierRegistry::isValidPrefix((string) ($attr))) {
            return $attr;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId);

        return $tier?->prefix();
    }

    private function renderFilterButtonsHtml(): string
    {
        return '<div class="btn-group btn-group-sm" role="group" aria-label="Filter timeline">'
            . '<button type="button" class="btn btn-outline-secondary active" '
            . 'data-timeline-filter="all">All</button>'
            . '<button type="button" class="btn btn-outline-secondary" '
            . 'data-timeline-filter="comment">Notes</button>'
            . '<button type="button" class="btn btn-outline-secondary" '
            . 'data-timeline-filter="calendar">Tasks</button>'
            . self::DIV_CLOSE;
    }

    private function renderComposerHtml(): string
    {
        return '<div class="p-2 border-bottom bg-body-tertiary position-relative" data-timeline-role="composer">'
            . '<div class="input-group input-group-sm">'
            . '<input type="text" class="form-control" data-timeline-role="note-input" '
            . 'placeholder="Add note or @mention teammate..." aria-label="Add quick note">'
            . '<button type="button" class="btn btn-primary" data-timeline-role="note-submit">Post</button>'
            . self::DIV_CLOSE
            . '<div class="list-group position-absolute start-0 end-0 mx-2 mt-1 shadow-sm z-3 d-none" '
            . 'data-timeline-role="mention-dropdown">' . self::DIV_CLOSE
            . self::DIV_CLOSE;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, mixed>       $record
     */
    private function renderEntriesHtml(array $entries, array $record): string
    {
        if ($entries === []) {
            $createdAt = $this->esc((string) ($record['created_at'] ?? 'Current'));

            return '<div class="d-flex align-items-start gap-2" data-timeline-empty="1">'
                . '<span class="avatar avatar-xs bg-primary-lt text-primary rounded-circle flex-shrink-0">'
                . '<i class="bi bi-chat-left-text" aria-hidden="true"></i>' . self::SPAN_CLOSE
                . '<div class="flex-grow-1 min-w-0">'
                . '<div class="d-flex align-items-center justify-content-between small text-secondary">'
                . '<span class="fw-medium text-body">Record Initialized' . self::SPAN_CLOSE
                . '<span>' . $createdAt . self::SPAN_CLOSE . self::DIV_CLOSE
                . '<div class="small text-secondary">No activity logged yet. Post a note above.' . self::DIV_CLOSE
                . self::DIV_CLOSE . self::DIV_CLOSE;
        }

        $items = [];
        foreach ($entries as $e) {
            $color = $this->esc((string) ($e['badge_color'] ?? 'secondary'));
            $icon = $this->esc((string) ($e['icon'] ?? 'bi-dot'));
            $type = $this->esc((string) ($e['type'] ?? 'note'));
            $title = $this->esc((string) ($e['title'] ?? 'Activity'));
            $author = $this->esc((string) ($e['author_name'] ?? 'System'));
            $when = $this->esc((string) ($e['occurred_at'] ?? ''));
            $summary = $this->esc((string) ($e['summary'] ?? ''));
            $items[] = '<div class="d-flex align-items-start gap-2 mb-2 pb-2 border-bottom" '
                . 'data-timeline-item-type="' . $type . '">'
                . '<span class="avatar avatar-xs bg-' . $color . '-lt text-' . $color
                . ' rounded-circle flex-shrink-0">'
                . '<i class="bi ' . $icon . '" aria-hidden="true"></i>' . self::SPAN_CLOSE
                . '<div class="flex-grow-1 min-w-0">'
                . '<div class="d-flex align-items-center justify-content-between small text-secondary">'
                . '<span class="fw-semibold text-body text-truncate">'
                . $title . ' · ' . $author . self::SPAN_CLOSE
                . '<span class="ms-2 flex-shrink-0">' . $when . self::SPAN_CLOSE . self::DIV_CLOSE
                . '<div class="small text-body mt-1 text-break">' . $summary . self::DIV_CLOSE
                . self::DIV_CLOSE . self::DIV_CLOSE;
        }

        return implode('', $items);
    }

    private function esc(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
