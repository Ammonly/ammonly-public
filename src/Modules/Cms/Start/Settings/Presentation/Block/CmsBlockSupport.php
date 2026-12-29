<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Presentation\Twig\TwigUiTypeExtension;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use DateTimeImmutable;
use LogicException;
use Twig\Environment as TwigEnvironment;
use Twig\TwigFunction;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Shared deep helper for Storefront Widget & Plugin Blocks: Twig rendering with safe fallback,
 * i18n lookup, unified currency formatting, safe local media validation, and schedule gating.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class CmsBlockSupport
{
    private const string DEFAULT_SHOP_BASE = '/cms';

    /**
     * Renders a Twig template if Twig is available and the template exists.
     *
     * @param array<string, mixed> $context
     */
    public static function renderTwig(?TwigEnvironment $twig, string $template, array $context): ?string
    {
        if ($twig === null || !$twig->getLoader()->exists($template)) {
            return null;
        }
        if (
            !$twig->hasExtension(SafeCmsUrlTwigExtension::class)
            && !$twig->hasExtension(TwigUiTypeExtension::class)
        ) {
            try {
                $twig->addFunction(new TwigFunction(
                    'plugin_field_mechanism_spec',
                    [SafeCmsUrlTwigExtension::class, 'resolvePluginFieldMechanismSpec']
                ));
            } catch (LogicException $e) {
                error_log('[CmsBlockSupport::renderTwig] ' . $e->getMessage());
            }
        }

        return $twig->render($template, $context);
    }

    public static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Resolves sanitized storefront base path (default `/cms`, no trailing slash).
     *
     * @param array<string, mixed> $options
     */
    public static function shopBase(array $options): string
    {
        $envProfile = (string) ($_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? ''));
        $rawProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : $envProfile;
        $isShopProfile = CmsTierContext::isCmsCapable(AppTier::tryFromProfile(trim($rawProfile)));
        $defaultBase = $isShopProfile ? '' : self::DEFAULT_SHOP_BASE;
        $hasExplicit = array_key_exists('base_path', $options) || array_key_exists('shop_base', $options);
        $raw = $hasExplicit ? trim((string) ($options['base_path'] ?? $options['shop_base'] ?? '')) : $defaultBase;
        if ($raw === '') {
            return '';
        }
        $safe = SafeCmsUrlFilter::sanitize($raw, self::DEFAULT_SHOP_BASE);
        $trimmed = str_starts_with($safe, '/') ? rtrim($safe, '/') : '';

        return $trimmed !== '' ? $trimmed : self::DEFAULT_SHOP_BASE;
    }

    /**
     * Resolves locale code from block options.
     *
     * @param array<string, mixed> $options
     */
    public static function locale(array $options, string $fallback = 'pl'): string
    {
        $raw = strtolower(trim((string) ($options['language_code'] ?? $options['locale'] ?? '')));

        return $raw !== '' ? $raw : $fallback;
    }

    /**
     * Resolves visitor access context array safely.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function visitorContext(array $options): array
    {
        return isset($options['visitor_context']) && is_array($options['visitor_context'])
            ? $options['visitor_context']
            : ['is_authenticated' => false, 'user_id' => null];
    }

    /**
     * Translates a key in the `shop` catalog with `{param}` interpolation and fallback.
     *
     * @param array<string, scalar> $params
     */
    public static function t(
        ?TranslatorInterface $translator,
        string $key,
        string $fallback,
        array $params = [],
        ?string $locale = null
    ): string {
        if ($translator !== null) {
            $translated = $translator->translate($key, $params, 'cms', $locale);
            if ($translated !== '' && $translated !== $key) {
                return $translated;
            }
        }
        $out = $fallback;
        foreach ($params as $name => $val) {
            $out = str_replace('{' . $name . '}', (string) $val, $out);
        }

        return $out;
    }

    /**
     * Formats monetary amounts consistently across all storefront blocks (tabular-friendly).
     */
    public static function formatPrice(float $amount, string $currency = '', string $locale = 'pl'): string
    {
        $decSep = str_starts_with(strtolower($locale), 'en') ? '.' : ',';
        $formatted = number_format($amount, 2, $decSep, ' ');
        $cur = strtoupper(trim($currency));

        return $cur !== '' ? $formatted . ' ' . $cur : $formatted;
    }

    /**
     * Validates a local storefront media URL (images/videos) rejecting external hosts and unsafe schemes.
     */
    public static function sanitizeLocalMediaUrl(string $raw, string $fallback = ''): string
    {
        $clean = trim($raw);
        if ($clean === '' || str_starts_with($clean, '//') || !str_starts_with($clean, '/')) {
            return $fallback;
        }
        if (str_contains($clean, '..') || preg_match('/[\x00-\x1F\x7F"\'<>]/', $clean) === 1) {
            return $fallback;
        }

        return SafeCmsUrlFilter::sanitize($clean, $fallback);
    }

    /**
     * Sanitizes a Bootstrap Icons class name (e.g. `bi bi-truck` or `truck`).
     */
    public static function sanitizeIcon(string $raw, string $default = 'bi bi-check2'): string
    {
        $clean = trim($raw);
        $resolved = $default;
        if ($clean !== '' && preg_match('/^[a-z0-9\-]+$/i', $clean) === 1) {
            $resolved = str_starts_with($clean, 'bi-') ? 'bi ' . $clean : 'bi bi-' . $clean;
        } elseif ($clean !== '' && preg_match('/^bi\s+bi-[a-z0-9\-]+$/i', $clean) === 1) {
            $resolved = $clean;
        }

        return $resolved;
    }

    /**
     * Checks whether a block or slide is within its optional `publish_up` / `publish_down` window.
     */
    public static function isWithinSchedule(
        ?string $publishUp,
        ?string $publishDown,
        ?DateTimeImmutable $now = null
    ): bool {
        $current = ($now ?? new DateTimeImmutable())->getTimestamp();
        $up = $publishUp !== null ? trim($publishUp) : '';
        if ($up !== '') {
            $upTs = strtotime($up);
            if ($upTs !== false && $current < $upTs) {
                return false;
            }
        }
        $down = $publishDown !== null ? trim($publishDown) : '';
        if ($down !== '') {
            $downTs = strtotime($down);
            if ($downTs !== false && $current > $downTs) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determines whether `PositionManager` already wraps the block in a visible chrome container.
     *
     * @param array<string, mixed> $options
     */
    public static function isWrappedByChrome(array $options): bool
    {
        $chrome = trim((string) ($options['chrome'] ?? ''));

        return isset($options['register_companion'])
            && $chrome !== ''
            && !in_array($chrome, ['raw', 'none', 'inherited'], true);
    }

    /**
     * Normalizes an ISO-8601 / SQL datetime string for countdown widgets; returns empty string when invalid.
     */
    public static function sanitizeCountdownDate(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return '';
        }
        $ts = strtotime($clean);

        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';
    }
}
