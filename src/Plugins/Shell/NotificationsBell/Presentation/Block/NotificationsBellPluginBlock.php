<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\NotificationsBell\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Notifications Bell Page Plugin (`status` position).
 */
final readonly class NotificationsBellPluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(
        private ?ActiveNotificationFeedService $feedService = null,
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
        $variant = $this->resolveVariant($options);
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_notifications', 'Notifications');
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? '')));
        if ($tier === '' && str_starts_with($basePath, '/')) {
            $tier = strtolower(trim($basePath, '/'));
        }
        $href = $basePath . ($tier === 'panel' ? '/system/notifications' : '/notifications');
        $drawerUrl = $basePath . '/htmx/notifications/drawer';

        $lang = (string) ($options['language_code'] ?? $options['current_locale'] ?? '*');
        $visitor = is_array($options['visitor_context'] ?? null) ? $options['visitor_context'] : [];
        $isAuth = (bool) ($visitor['is_authenticated'] ?? $options['is_authenticated'] ?? false);
        $rawUid = $visitor['user_id'] ?? $options['user_id'] ?? null;
        $userId = is_numeric($rawUid) && (int) $rawUid > 0 ? (int) $rawUid : null;
        if ($isAuth) {
            $this->registerCompanionTemplate(
                $options,
                'user_notifications_drawer',
                'notifications/partials/user_notifications_drawer.twig',
                $options
            );
        }
        $unread = $this->feedService?->countUnreadBellNotifications($lang, $isAuth, $userId) ?? 0;

        return $this->renderPluginTemplate(
            'notifications_bell',
            [
                'variant'          => $variant,
                'href'             => $href,
                'drawer_url'       => $drawerUrl,
                'is_authenticated' => $isAuth,
                'is_wcag'          => $this->isWcag($options),
                'label'            => $label,
                'unread_count'     => $unread,
                'unread_badge'     => $unread > 99 ? '99+' : (string) $unread,
            ],
            'blocks/notifications_bell.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
