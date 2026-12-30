<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\TaskQueue\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Background Task Queue Page Plugin (`status` position).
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
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('Task queue', 'Task queue');
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $drawerUrl = $basePath . '/htmx/tasks/drawer';
        $activeCount = $this->taskFeedService?->countActiveTasksForUser($userId) ?? 0;

        return $this->renderPluginTemplate(
            'task_queue_button',
            [
                'variant'      => $variant,
                'is_wcag'      => $this->isWcag($options),
                'drawer_url'   => $drawerUrl,
                'label'        => $label,
                'active_count' => $activeCount,
                'active_badge' => $activeCount > 99 ? '99+' : (string) $activeCount,
            ],
            'blocks/task_queue_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
