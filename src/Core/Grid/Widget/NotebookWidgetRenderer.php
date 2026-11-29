<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use Exception;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Personal user scratchpad / notebook dashboard widget (`NotebookWidgetRenderer`).
 *
 * Persists per-user, per-widget notes via `UserPreferenceRepositoryInterface`
 * with fallback to declarative widget parameter content.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class NotebookWidgetRenderer implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'notebook';
    private const int MAX_NOTE_LENGTH = 8000;

    public function __construct(
        private ?UserPreferenceRepositoryInterface $preferences = null,
    ) {
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Notebook',
            'category'         => 'list',
            'handler_class'    => self::class,
            'default_w'        => 4,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Personal quick-notes scratchpad persisted per user on the dashboard',
            'target_placement' => 'dashboard',
            'default_params'   => ['type' => 'notebook', 'content' => ''],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return in_array($widget->name, [self::WIDGET_NAME, 'user_notebook'], true)
            || str_ends_with($widget->name, '_notebook')
            || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        unset($request);
        $prefKey = 'widget_notebook_' . max(0, $relation->id);
        $noteText = $this->resolveStoredNote($context->actorUserId, $prefKey, $relation->widgetParams);
        $rawLabel = $relation->label !== '' ? $relation->label : 'Notebook';
        $title = htmlspecialchars($rawLabel, ENT_QUOTES, 'UTF-8');
        $escapedNote = htmlspecialchars($noteText, ENT_QUOTES, 'UTF-8');
        $escapedKey = htmlspecialchars($prefKey, ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<div class="card h-100 shadow-sm widget-notebook-card" id="widget-tile-%d" data-widget-type="notebook">'
            . '<div class="card-header py-2 px-3 d-flex align-items-center justify-content-between">'
            . '<div class="d-flex align-items-center gap-2">'
            . '<i class="bi bi-journal-text text-warning" aria-hidden="true"></i>'
            . '<h4 class="card-title m-0 fs-5 fw-semibold">%s</h4></div></div>'
            . '<div class="card-body p-2 d-flex flex-column">'
            . '<textarea class="form-control form-control-sm flex-grow-1 border-0 bg-body-tertiary p-2" '
            . 'rows="6" maxlength="%d" data-preference-key="%s" '
            . 'placeholder="Write your notes here..." aria-label="%s">%s</textarea>'
            . '</div></div>',
            $relation->id,
            $title,
            self::MAX_NOTE_LENGTH,
            $escapedKey,
            $title,
            $escapedNote,
        );
    }

    /**
     * @param array<string, mixed> $widgetParams
     */
    private function resolveStoredNote(int $userId, string $prefKey, array $widgetParams): string
    {
        $resolved = $this->extractRawContentField($widgetParams) ?? '';
        if ($this->preferences !== null && $userId > 0) {
            try {
                $allPrefs = $this->preferences->findAllByUser($userId);
                $raw = $allPrefs[$prefKey] ?? null;
                $resolved = $this->extractNoteText($raw, $resolved);
            } catch (Exception $e) {
                error_log('[NotebookWidgetRenderer] Preference lookup error: ' . $e->getMessage());
            }
        }

        return mb_substr($resolved, 0, self::MAX_NOTE_LENGTH);
    }

    private function extractNoteText(mixed $raw, string $fallback): string
    {
        $candidate = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        $extracted = is_array($candidate) ? $this->extractRawContentField($candidate) : null;
        if ($extracted !== null) {
            return $extracted;
        }

        return (is_string($raw) && $raw !== '') ? $raw : $fallback;
    }

    /** @param array<int|string, mixed> $data */
    private function extractRawContentField(array $data): ?string
    {
        $rawVal = $data['content'] ?? $data['contents'] ?? null;

        return is_scalar($rawVal) ? (string) $rawVal : null;
    }
}
