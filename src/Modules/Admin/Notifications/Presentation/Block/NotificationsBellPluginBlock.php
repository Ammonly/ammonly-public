<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Notifications\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Admin\Notifications\Application\Service\ActiveNotificationFeedService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Notifications Bell UI Plugin Block (`Notifications` Module `#1050`, `status` position).
 *
 * Renders `#btn-topbar-notifications` with live unread counter across `tabler`, `wcag`, and
 * imported Joomla 6 templates via overrideable `blocks/notifications_bell.twig`.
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

        $lang = (string) ($options['language_code'] ?? $options['current_locale'] ?? '*');
        $visitor = is_array($options['visitor_context'] ?? null) ? $options['visitor_context'] : [];
        $isAuth = (bool) ($visitor['is_authenticated'] ?? $options['is_authenticated'] ?? false);
        $rawUid = $visitor['user_id'] ?? $options['user_id'] ?? null;
        $userId = is_numeric($rawUid) && (int) $rawUid > 0 ? (int) $rawUid : null;
        $unread = $this->feedService?->countUnreadBellNotifications($lang, $isAuth, $userId) ?? 0;
        $unreadBadge = $unread > 99 ? '99+' : (string) $unread;

        $rendered = $this->renderBlockTemplate('blocks/notifications_bell.twig', [
            'variant'      => $variant,
            'href'         => $href,
            'label'        => $label,
            'unread_count' => $unread,
            'unread_badge' => $unreadBadge,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        $hrefEsc = $this->esc($href);
        $labelEsc = $this->esc($label);
        $badgeHtml = $unread > 0
            ? sprintf(
                '<span id="topbar-notifications-badge" '
                . 'class="badge bg-red text-white rounded-pill topbar-action-badge">%s</span>',
                $this->esc($unreadBadge)
            )
            : '';

        if ($this->isWcag($options)) {
            return sprintf(
                '<a href="%s" id="btn-topbar-notifications" '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" '
                . 'title="%s" aria-label="%s">'
                . '<i class="bi bi-bell-fill" aria-hidden="true"></i><span>%s</span>%s</a>',
                $hrefEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc,
                $badgeHtml
            );
        }

        return sprintf(
            '<a href="%s" class="btn btn-icon btn-ghost-secondary rounded-circle position-relative" '
            . 'id="btn-topbar-notifications" data-bs-toggle="tooltip" data-bs-placement="bottom" '
            . 'title="%s" aria-label="%s"><i class="bi bi-bell fs-3 text-body" aria-hidden="true"></i>%s</a>',
            $hrefEsc,
            $labelEsc,
            $labelEsc,
            $badgeHtml
        );
    }
}
