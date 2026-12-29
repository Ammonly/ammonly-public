<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Background Task Queue UI Plugin Block (`Automation Queue` Module `#20`, `status` position).
 *
 * Renders `#btn-topbar-task-queue` as a separate topbar icon alongside `#btn-topbar-notifications`,
 * displaying the active task badge (`pending` / `running` / `queued_control_plane`) and opening
 * the live HTMX `#user-task-queue-drawer` offcanvas panel.
 */
final readonly class TaskQueuePluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(
        private ?UserBackgroundTaskFeedService $taskFeedService = null,
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $visitor = is_array($options['visitor_context'] ?? null) ? $options['visitor_context'] : [];
        $isAuth = (bool) ($visitor['is_authenticated'] ?? $options['is_authenticated'] ?? false);
        $rawUid = $visitor['user_id'] ?? $options['user_id'] ?? null;
        $userId = is_numeric($rawUid) && (int) $rawUid > 0 ? (int) $rawUid : 0;
        if (!$isAuth || $userId <= 0) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $this->registerCompanionTemplate(
            $options,
            'user_task_queue_drawer',
            'automation/partials/user_task_queue_drawer.twig',
            $options
        );
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('Task queue', 'Task queue');
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $drawerUrl = $basePath . '/htmx/tasks/drawer';

        $activeCount = $this->taskFeedService?->countActiveTasksForUser($userId) ?? 0;
        $activeBadge = $activeCount > 99 ? '99+' : (string) $activeCount;

        $rendered = $this->renderBlockTemplate('blocks/task_queue_button.twig', [
            'variant'      => $variant,
            'drawer_url'   => $drawerUrl,
            'label'        => $label,
            'active_count' => $activeCount,
            'active_badge' => $activeBadge,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($options, $drawerUrl, $label, $activeCount, $activeBadge);
    }

    /** @param array<string, mixed> $options */
    private function renderFallbackHtml(
        array $options,
        string $drawerUrl,
        string $label,
        int $activeCount,
        string $activeBadge,
    ): string {
        $urlEsc = $this->esc($drawerUrl);
        $labelEsc = $this->esc($label);
        $badgeHtml = $activeCount > 0
            ? sprintf(
                '<span id="topbar-task-queue-badge" '
                . 'class="badge bg-primary text-white rounded-pill topbar-action-badge">%s</span>',
                $this->esc($activeBadge)
            )
            : '';

        if ($this->isWcag($options)) {
            return sprintf(
                '<button type="button" id="btn-topbar-task-queue" '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" '
                . 'data-bs-toggle="offcanvas" data-bs-target="#user-task-queue-drawer" '
                . 'aria-controls="user-task-queue-drawer" hx-get="%s" '
                . 'hx-target="#user-task-queue-drawer-body" hx-swap="innerHTML" '
                . 'title="%s" aria-label="%s">'
                . '<i class="bi bi-layers-fill" aria-hidden="true"></i><span>%s</span>%s</button>',
                $urlEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc,
                $badgeHtml
            );
        }

        return sprintf(
            '<button type="button" id="btn-topbar-task-queue" '
            . 'class="btn btn-icon btn-ghost-secondary rounded-circle position-relative" '
            . 'data-bs-toggle="offcanvas" data-bs-target="#user-task-queue-drawer" '
            . 'aria-controls="user-task-queue-drawer" hx-get="%s" '
            . 'hx-target="#user-task-queue-drawer-body" hx-swap="innerHTML" '
            . 'title="%s" aria-label="%s">'
            . '<i class="bi bi-layers fs-3 text-body" aria-hidden="true"></i>%s</button>',
            $urlEsc,
            $labelEsc,
            $labelEsc,
            $badgeHtml
        );
    }
}
