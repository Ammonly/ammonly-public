<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Shared\Http\SafeUriParser;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Universal multi-tier Notification Banner UI Plugin Block (`#1050 notifications` -> `#1081 layout_widgets`).
 *
 * Renders active, schedule-eligible notifications from `{prefix}mod_notifications_records` across:
 * - Storefront (`shop`, position `announcement-bar`) as top storefront telemetry/promo bars,
 * - Backoffice workspaces (`panel`, `helpdesk`, `crm`, position `below-top`) as accessible alert banners.
 */
final readonly class NotificationBannerPluginBlock extends AbstractConfigurablePluginBlock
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
        $languageCode = (string) ($options['language_code'] ?? $options['current_locale'] ?? '*');
        $visitorCtx = is_array($options['visitor_context'] ?? null) ? $options['visitor_context'] : [];
        $isAuth = (bool) ($options['is_authenticated'] ?? $visitorCtx['is_authenticated'] ?? false);
        $rawUid = $options['user_id'] ?? $visitorCtx['user_id'] ?? $visitorCtx['customer_id'] ?? null;
        $userId = is_numeric($rawUid) && (int) $rawUid > 0 ? (int) $rawUid : null;
        $isShop = $this->isShopSurface($options);
        $rawSpace = (string) ($options['identity_space'] ?? $visitorCtx['identity_space'] ?? '');
        $defaultSpace = $isShop ? 'customer' : 'staff';
        $identitySpace = $rawSpace !== '' ? $rawSpace : $defaultSpace;

        $items = $this->feedService?->getActiveNotifications(
            'banner',
            $languageCode,
            $isAuth,
            $userId,
            null,
            $identitySpace
        ) ?? [];
        if ($items === []) {
            $fallback = $this->buildStaticFallbackItem($options);
            if ($fallback === null) {
                return '';
            }
            $items = [$fallback];
        }
        $defaultDismissible = !array_key_exists('dismissible', $options) || (bool) $options['dismissible'];
        $html = '';
        foreach ($items as $item) {
            $dismissible = array_key_exists('is_dismissible', $item)
                ? (bool) $item['is_dismissible']
                : $defaultDismissible;
            $html .= $isShop
                ? $this->renderShopBar($item, $dismissible)
                : $this->renderWorkspaceAlert($item, $dismissible);
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    private function buildStaticFallbackItem(array $options): ?array
    {
        $msg = trim((string) ($options['message'] ?? ''));
        if ($msg === '') {
            return null;
        }

        return [
            'title'      => (string) ($options['title'] ?? ''),
            'type'       => (string) ($options['type'] ?? 'promo'),
            'pill_text'  => (string) ($options['pill_text'] ?? ''),
            'message'    => $msg,
            'cta_label'  => (string) ($options['cta_label'] ?? ''),
            'target_url' => (string) ($options['cta_url'] ?? $options['target_url'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isShopSurface(array $options): bool
    {
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? '')));
        $pos = strtolower(trim((string) ($options['position_code'] ?? '')));

        return in_array($tier, ['cms', 'shop'], true) || $pos === 'announcement-bar';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function renderShopBar(array $item, bool $dismissible = true): string
    {
        $pill = trim((string) ($item['pill_text'] ?? ''));
        $bodyText = trim((string) ($item['message'] ?? ''));
        if ($bodyText === '') {
            $bodyText = trim((string) ($item['title'] ?? ''));
        }
        if ($bodyText === '' && $pill === '') {
            return '';
        }

        $type = strtolower(trim((string) ($item['type'] ?? 'promo')));
        $icon = $this->resolveIconClass($type, true);
        $pillHtml = $pill !== ''
            ? sprintf(
                '<span class="shop-top-pill"><i class="bi bi-stars" aria-hidden="true"></i> %s</span>',
                $this->esc($pill)
            )
            : '';

        $ctaHtml = $this->buildShopCtaHtml($item);
        $msgHtml = $bodyText !== ''
            ? sprintf(
                '<span class="shop-announcement-msg"><i class="%s me-1 text-info" aria-hidden="true"></i>%s%s</span>',
                $this->esc($icon),
                $this->esc($bodyText),
                $ctaHtml
            )
            : $ctaHtml;

        $barKey = $this->buildDismissKey($item, $pill, $bodyText);
        $dismissHtml = $dismissible ? $this->buildShopDismissHtml() : '';

        return '<div class="shop-announcement-bar py-1.5 px-3" role="region" aria-label="Store announcement" '
            . 'data-announcement-bar="' . $this->esc($barKey) . '">'
            . '<div class="container-xl shop-announcement-bar__inner">'
            . '<div class="shop-announcement-bar__main">'
            . $pillHtml . $msgHtml
            . '</div>' . $dismissHtml . '</div></div>';
    }

    private function buildShopDismissHtml(): string
    {
        $label = $this->translate('announcement_dismiss_aria', 'Dismiss announcement', 'cms');

        return sprintf(
            '<div class="shop-announcement-bar__aside">'
            . '<button type="button" class="shop-announcement-dismiss" data-announcement-dismiss '
            . 'aria-label="%1$s" title="%1$s">'
            . '<i class="bi bi-x-lg" aria-hidden="true"></i></button></div>',
            $this->esc($label)
        );
    }

    /**
     * Builds a deterministic, content-aware dismissal key so updated or new notices reappear cleanly.
     *
     * @param array<string, mixed> $item
     */
    private function buildDismissKey(array $item, string $pill, string $bodyText): string
    {
        $id = is_numeric($item['id'] ?? null) && (int) $item['id'] > 0
            ? 'ntf-' . (int) $item['id']
            : 'ntf-static';
        $fingerprint = substr(
            hash('sha256', $pill . '|' . $bodyText . '|' . trim((string) ($item['target_url'] ?? ''))),
            0,
            8
        );

        return $id . '-' . $fingerprint;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function buildShopCtaHtml(array $item): string
    {
        $rawUrl = trim((string) ($item['target_url'] ?? ''));
        if ($rawUrl === '') {
            return '';
        }
        $safeUrl = self::sanitizeBannerUrl($rawUrl, '#');
        if ($safeUrl === '#') {
            return '';
        }
        $label = trim((string) ($item['cta_label'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($item['title'] ?? 'Learn more'));
        }

        return sprintf(
            ' <a href="%s" class="shop-announcement-cta ms-1">%s'
            . '<i class="bi bi-arrow-right-short" aria-hidden="true"></i></a>',
            htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function renderWorkspaceAlert(array $item, bool $dismissible = true): string
    {
        $title = trim((string) ($item['title'] ?? ''));
        $message = trim((string) ($item['message'] ?? ''));
        if ($title === '' && $message === '') {
            return '';
        }

        $type = strtolower(trim((string) ($item['type'] ?? 'info')));
        $alertVariant = match ($type) {
            'success'           => 'alert-success',
            'warning'           => 'alert-warning',
            'danger', 'error',
            'security'          => 'alert-danger',
            default             => 'alert-info',
        };
        $icon = $this->resolveIconClass($type, false);
        $pill = trim((string) ($item['pill_text'] ?? ''));
        $pillHtml = $pill !== ''
            ? sprintf(
                '<span class="badge bg-primary-lt text-primary me-2">%s</span>',
                $this->esc($pill)
            )
            : '';

        $headline = $title !== ''
            ? '<strong>' . $this->esc($title) . '</strong>'
            : '';
        $sep = ($title !== '' && $message !== '') ? ' — ' : '';
        $body = $message !== '' ? $this->esc($message) : '';
        $ctaHtml = $this->buildWorkspaceCtaHtml($item);
        $dismissLabel = $this->translate('announcement_dismiss_aria', 'Dismiss announcement', 'cms');
        $dismissBtn = $dismissible
            ? sprintf(
                '<button type="button" class="btn-close position-static" data-announcement-dismiss '
                . 'aria-label="%1$s" title="%1$s"></button>',
                $this->esc($dismissLabel)
            )
            : '';
        $actionsHtml = ($ctaHtml !== '' || $dismissBtn !== '')
            ? '<div class="d-flex align-items-center gap-2 flex-shrink-0">' . $ctaHtml . $dismissBtn . '</div>'
            : '';
        $barKey = $this->buildDismissKey($item, $pill, $title . '|' . $message);

        return sprintf(
            '<div class="alert %s d-flex align-items-center justify-content-between gap-2 py-2 px-3 my-2" '
            . 'role="status" data-announcement-bar="%s"><div class="d-flex align-items-center flex-wrap gap-1 small">'
            . '<i class="%s me-1" aria-hidden="true"></i>%s%s%s%s</div>%s</div>',
            $alertVariant,
            $this->esc($barKey),
            $this->esc($icon),
            $pillHtml,
            $headline,
            $sep,
            $body,
            $actionsHtml
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function buildWorkspaceCtaHtml(array $item): string
    {
        $rawUrl = trim((string) ($item['target_url'] ?? ''));
        if ($rawUrl === '') {
            return '';
        }
        $safeUrl = self::sanitizeBannerUrl($rawUrl, '');
        if ($safeUrl === '') {
            return '';
        }
        $label = trim((string) ($item['cta_label'] ?? 'Open'));

        return sprintf(
            '<a href="%s" class="btn btn-sm btn-outline-primary rounded-pill px-2.5 py-0.5 flex-shrink-0">%s</a>',
            htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        );
    }

    private static function sanitizeBannerUrl(string $rawUrl, string $fallback): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return $fallback;
        }
        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
            return $trimmed;
        }
        $parsed = SafeUriParser::parse($trimmed);
        $scheme = strtolower((string) ($parsed->scheme ?? ''));
        $isHttp = $parsed !== null
            && in_array($scheme, ['http', 'https'], true)
            && ($parsed->host ?? '') !== ''
            && $parsed->user === null
            && $parsed->pass === null;

        return $isHttp ? $trimmed : $fallback;
    }

    private function resolveIconClass(string $type, bool $isShop): string
    {
        return match ($type) {
            'promo'             => $isShop ? 'bi bi-truck' : 'bi bi-megaphone-fill',
            'success'           => 'bi bi-check-circle-fill',
            'warning'           => 'bi bi-exclamation-triangle-fill',
            'danger', 'error'   => 'bi bi-exclamation-octagon-fill',
            'security'          => 'bi bi-shield-exclamation',
            default             => 'bi bi-info-circle-fill',
        };
    }
}
