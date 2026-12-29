<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\ConfigurableBlockInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Shared base implementation for configurable UI/CMS plugin blocks across all tiers.
 *
 * Centralizes cascading `blocks/*.twig` template-override resolution (`ThemeAwareFilesystemLoader`),
 * deduplicated `register_companion` modal/offcanvas registration, i18n lookup with safe English
 * fallbacks, variant normalization, and tier-module availability checks.
 *
 * @package App\Core\Layout\Presentation\Block
 */
abstract readonly class AbstractConfigurablePluginBlock implements ConfigurableBlockInterface
{
    public function __construct(
        protected ?TwigEnvironment $twig = null,
        protected ?TranslatorInterface $translator = null,
    ) {
    }

    /** {@inheritdoc} */
    public function getCachePolicy(): array
    {
        return ['mode' => 'none', 'ttl' => 0, 'tags' => []];
    }

    /** {@inheritdoc} */
    public function getDisplayConditions(): array
    {
        return [];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'default'];
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function resolveVariant(array $options, string $fallback = 'default'): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? '')));

        return $raw !== '' && in_array($raw, $this->getLayoutVariants(), true) ? $raw : $fallback;
    }

    /**
     * Translates a key via `TranslatorInterface`, returning `$fallback` if unavailable or untranslated.
     */
    protected function translate(string $key, string $fallback, string $category = 'app'): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        try {
            $translated = $this->translator->translate($key, [], $category);
            return ($translated !== '' && $translated !== $key) ? $translated : $fallback;
        } catch (Exception $e) {
            error_log('[AbstractConfigurablePluginBlock] Translation notice: ' . $e->getMessage());
            return $fallback;
        }
    }

    protected function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /** @param array<string, mixed> $options */
    protected function isWcag(array $options): bool
    {
        return strtolower(trim((string) ($options['active_theme'] ?? 'tabler'))) === 'wcag';
    }

    /** @param array<string, mixed> $options */
    protected function isStorefrontSurface(array $options): bool
    {
        $tierSlug = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? '')));
        $tier = $tierSlug !== '' ? \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($tierSlug) : null;
        if ($tier !== null) {
            return $tier->hasCapability('cms');
        }

        return strtolower(trim((string) ($options['theme_name'] ?? ''))) === 'shop';
    }

    /** @param array<string, mixed> $options */
    protected function isShop(array $options): bool
    {
        return $this->isStorefrontSurface($options);
    }

    /**
     * Renders a cascading `blocks/*.twig` template override when Twig and the template exist.
     *
     * @param array<string, mixed> $viewData
     */
    protected function renderBlockTemplate(string $templateName, array $viewData): ?string
    {
        if ($this->twig === null || !$this->twig->getLoader()->exists($templateName)) {
            return null;
        }
        try {
            return trim($this->twig->render($templateName, $viewData));
        } catch (Exception $e) {
            error_log("[AbstractConfigurablePluginBlock] Failed rendering {$templateName}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Registers a companion modal/offcanvas partial via `PositionManager::registerCompanionMarkup()`.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    protected function registerCompanionTemplate(
        array $options,
        string $companionKey,
        string $templateName,
        array $context = [],
    ): void {
        $registrar = $options['register_companion'] ?? null;
        if (!is_callable($registrar) || $this->twig === null || !$this->twig->getLoader()->exists($templateName)) {
            return;
        }
        try {
            $html = trim($this->twig->render($templateName, $context));
            if ($html !== '') {
                $registrar($companionKey, $html);
            }
        } catch (Exception $e) {
            error_log("[AbstractConfigurablePluginBlock] Companion {$companionKey} notice: " . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $options */
    protected function isTierModuleEnabled(string $moduleSlug, array $options): bool
    {
        if (array_key_exists('module_enabled', $options)) {
            return (bool) $options['module_enabled'];
        }
        $tierSlug = strtolower(trim((string) ($options['active_tier'] ?? '')));
        $tierObj = $tierSlug !== '' ? \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($tierSlug) : null;
        $enabled = $tierObj?->allowsOperationalModule($moduleSlug) ?? false;
        if ($this->twig !== null) {
            try {
                $safeSlug = preg_replace('/[^\w-]/', '', $moduleSlug) ?? '';
                $snippet = sprintf('{{ tier_has_module("%s") ? "1" : "0" }}', $safeSlug);
                $enabled = trim($this->twig->createTemplate($snippet)->render($options)) === '1';
            } catch (Exception $e) {
                error_log("[AbstractConfigurablePluginBlock] Module check ({$moduleSlug}): " . $e->getMessage());
                $enabled = false;
            }
        }

        return $enabled;
    }
}
