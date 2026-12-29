<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Notifications Bell UI Plugin Block (`Notifications` Module `#1050`, `status` position).
 *
 * Renders `#btn-topbar-notifications` with live unread counter and progressive-enhancement
 * `#user-notifications-drawer` offcanvas trigger across `tabler`, `wcag`, and imported shell templates.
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
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_notifications', 'Notifications');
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
        $unreadBadge = $unread > 99 ? '99+' : (string) $unread;

        $rendered = $this->renderBlockTemplate('blocks/notifications_bell.twig', [
            'variant'          => $variant,
            'href'             => $href,
            'drawer_url'       => $drawerUrl,
            'is_authenticated' => $isAuth,
            'label'            => $label,
            'unread_count'     => $unread,
            'unread_badge'     => $unreadBadge,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($options, $href, $drawerUrl, $isAuth, $label, $unread, $unreadBadge);
    }

    /** @param array<string, mixed> $options */
    private function renderFallbackHtml(
        array $options,
        string $href,
        string $drawerUrl,
        bool $isAuth,
        string $label,
        int $unread,
        string $unreadBadge,
    ): string {
        $hrefEsc = $this->esc($href);
        $labelEsc = $this->esc($label);
        $drawerAttrs = $isAuth
            ? sprintf(
                ' data-bs-toggle="offcanvas" data-bs-target="#user-notifications-drawer"'
                . ' aria-controls="user-notifications-drawer" hx-get="%s"'
                . ' hx-target="#user-notifications-drawer-body" hx-swap="innerHTML"',
                $this->esc($drawerUrl)
            )
            : ' data-bs-toggle="tooltip" data-bs-placement="bottom"';
        $badgeHtml = $unread > 0
            ? sprintf(
                '<span id="topbar-notifications-badge" '
                . 'class="badge bg-red text-white rounded-pill topbar-action-badge">%s</span>',
                $this->esc($unreadBadge)
            )
            : '';

        if ($this->isWcag($options)) {
            return sprintf(
                '<a href="%s" id="btn-topbar-notifications"%s '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" '
                . 'title="%s" aria-label="%s">'
                . '<i class="bi bi-bell-fill" aria-hidden="true"></i><span>%s</span>%s</a>',
                $hrefEsc,
                $isAuth ? $drawerAttrs : '',
                $labelEsc,
                $labelEsc,
                $labelEsc,
                $badgeHtml
            );
        }

        return sprintf(
            '<a href="%s" class="btn btn-icon btn-ghost-secondary rounded-circle position-relative" '
            . 'id="btn-topbar-notifications"%s title="%s" aria-label="%s">'
            . '<i class="bi bi-bell fs-3 text-body" aria-hidden="true"></i>%s</a>',
            $hrefEsc,
            $drawerAttrs,
            $labelEsc,
            $labelEsc,
            $badgeHtml
        );
    }
}
