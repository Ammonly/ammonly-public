<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\NotificationBanner\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Shared\Http\SafeUriParser;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Universal Multi-Tier Notification Banner Page Plugin (`announcement-bar` / `below-top` position).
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
        return ['default', 'inline_bar', 'compact'];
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
        $dismissLabel = $this->translate('announcement_dismiss_aria', 'Dismiss announcement', 'cms');
        $viewItems = [];
        foreach ($items as $item) {
            $normalized = $this->normalizeBannerItem($item, $isShop, $defaultDismissible);
            if ($normalized !== null) {
                $viewItems[] = $normalized;
            }
        }
        if ($viewItems === []) {
            return '';
        }

        return $this->renderPluginTemplate(
            'notification_banner',
            [
                'is_shop'       => $isShop,
                'items'         => $viewItems,
                'dismiss_label' => $dismissLabel,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private function normalizeBannerItem(array $item, bool $isShop, bool $defaultDismissible): ?array
    {
        $pill = trim((string) ($item['pill_text'] ?? ''));
        $title = trim((string) ($item['title'] ?? ''));
        $message = trim((string) ($item['message'] ?? ''));
        $shopBody = $message !== '' ? $message : $title;
        if ($isShop && $shopBody === '' && $pill === '') {
            return null;
        }
        if (!$isShop && $title === '' && $message === '') {
            return null;
        }

        $type = strtolower(trim((string) ($item['type'] ?? ($isShop ? 'promo' : 'info'))));
        $dismissible = array_key_exists('is_dismissible', $item) ? (bool) $item['is_dismissible'] : $defaultDismissible;
        $rawUrl = trim((string) ($item['target_url'] ?? ''));
        $safeUrl = $rawUrl !== '' ? self::sanitizeBannerUrl($rawUrl, '') : '';
        $shopFallbackCta = $title !== '' ? $title : 'Learn more';
        $defaultCta = $isShop ? $shopFallbackCta : 'Open';
        $ctaLabel = trim((string) ($item['cta_label'] ?? '')) ?: $defaultCta;
        $fpText = $isShop ? $shopBody : ($title . '|' . $message);

        return [
            'bar_key'       => $this->buildDismissKey($item, $pill, $fpText),
            'pill'          => $pill,
            'title'         => $title,
            'message'       => $message,
            'shop_body'     => $shopBody,
            'icon'          => $this->resolveIconClass($type, $isShop),
            'alert_variant' => $this->resolveAlertVariant($type),
            'dismissible'   => $dismissible,
            'cta_url'       => $safeUrl,
            'cta_label'     => $ctaLabel,
        ];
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

    /** @param array<string, mixed> $options */
    private function isShopSurface(array $options): bool
    {
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? '')));
        $pos = strtolower(trim((string) ($options['position_code'] ?? '')));

        return in_array($tier, ['cms', 'shop'], true) || $pos === 'announcement-bar';
    }

    /** @param array<string, mixed> $item */
    private function buildDismissKey(array $item, string $pill, string $bodyText): string
    {
        $id = is_numeric($item['id'] ?? null) && (int) $item['id'] > 0
            ? 'ntf-' . (int) $item['id']
            : 'ntf-static';
        $fp = substr(hash('sha256', $pill . '|' . $bodyText . '|' . trim((string) ($item['target_url'] ?? ''))), 0, 8);

        return $id . '-' . $fp;
    }

    private function resolveAlertVariant(string $type): string
    {
        return match ($type) {
            'success'                     => 'alert-success',
            'warning'                     => 'alert-warning',
            'danger', 'error', 'security' => 'alert-danger',
            default                       => 'alert-info',
        };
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
            'promo'           => $isShop ? 'bi bi-truck' : 'bi bi-megaphone-fill',
            'success'         => 'bi bi-check-circle-fill',
            'warning'         => 'bi bi-exclamation-triangle-fill',
            'danger', 'error' => 'bi bi-exclamation-octagon-fill',
            'security'        => 'bi bi-shield-exclamation',
            default           => 'bi bi-info-circle-fill',
        };
    }
}
