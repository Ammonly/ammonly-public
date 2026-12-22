<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Core\Translation\Application\Service\JsTranslationCatalogBuilder;
use App\Core\Translation\Domain\Contract\ExactMessageLookupInterface;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use App\Core\Translation\Domain\Support\LocalePluralAndDateFormatter;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\GlobalsInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Twig Translation Extension exposing `|trans`, `|translate`, `trans_option()`, `t()`, `__t()`,
 * `|json_decode`, and memoized locale globals.
 *
 * @package App\Core\Translation\Presentation\Twig
 */
class TwigTranslationExtension extends AbstractAttributeTwigExtension implements
    GlobalsInterface,
    ResettableCacheInterface
{
    /** @var list<string> Common single-word machine action keys that should fall back to default when untranslated. */
    private const array COMMON_MACHINE_WORDS = [
        'close', 'save', 'cancel', 'edit', 'delete', 'back', 'create', 'update',
        'search', 'filter', 'loading', 'confirm', 'actions', 'remove', 'add',
        'all', 'mine', 'pinned', 'verified', 'verify', 'reply', 'unread', 'read',
        'send', 'favorite', 'details', 'view', 'copy', 'clear', 'download', 'upload',
    ];

    /** @var list<string> Known catalog domains eligible for dot-prefix fallback resolution. */
    private const array DOT_PREFIX_CATEGORIES = [
        'app', 'shortcuts', 'action', 'field', 'module', 'menu', 'auth', 'engine',
        'shop', 'security', 'profile', 'access', 'calendar', 'filter', 'section',
        'picklist', 'builder', 'msg', 'message', 'dashboard', 'mapping',
    ];

    /** @var array<string, string|null> */
    private static array $staticBundleCache = [];

    /** @var array<string, string> */
    private array $optionTranslationCache = [];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LocaleContextInterface $localeContext,
        private readonly ExactMessageLookupInterface $exactLookup,
    ) {
        RuntimeMemoryRegistry::register(self::class);
    }

    public static function resetMemoryState(): void
    {
        self::$staticBundleCache = [];
    }

    /**
     * Synchronizes both active LocaleContext and underlying Yii3 Translator to the given locale.
     */
    public function syncLocale(string $locale): void
    {
        $this->localeContext->setLocale($locale);
        $this->translator->setLocale($this->localeContext->getLocale());
        $this->optionTranslationCache = [];
    }

    /**
     * Exposes the underlying Yii3 Translator service for storefront context components.
     */
    public function getTranslator(): TranslatorInterface
    {
        return $this->translator;
    }

    /** {@inheritdoc} */
    public function getGlobals(): array
    {
        $locale = $this->localeContext->getLocale();
        $isPartialHtmx = $this->isPartialHtmxRequest();
        $assetPath = $isPartialHtmx ? null : $this->resolveMemoizedStaticBundle($locale);

        return [
            'current_locale'      => $locale,
            'available_languages' => $isPartialHtmx ? [] : $this->localeContext->getActiveLanguages(),
            'i18n_js_asset_path'  => $assetPath,
            'i18n_js_dictionary'  => ($isPartialHtmx || $assetPath !== null)
                ? []
                : JsTranslationCatalogBuilder::build($locale),
        ];
    }

    /**
     * Translates a message using Twig filter syntax (`|trans`, `|translate`).
     *
     * @param array<string, mixed> $parameters
     */
    #[AsTwigFilter('trans')]
    #[AsTwigFilter('translate')]
    public function translateMessage(?string $message, string $category = 'app', array $parameters = []): ?string
    {
        if ($message === null || $message === '') {
            return '';
        }

        return $this->resolveTranslation($message, $category, $parameters);
    }

    /**
     * Translates a picklist/select option across `['picklist', 'field', 'app']` in one cached lookup,
     * eliminating 6-deep `|trans|default(...)` filter cascades inside option loops.
     *
     * @param list<string> $categories
     */
    #[AsTwigFilter('trans_option')]
    #[AsTwigFunction('trans_option')]
    public function translateOption(
        mixed $label,
        mixed $value = null,
        array $categories = ['picklist', 'field', 'app'],
    ): string {
        $labelStr = is_scalar($label) ? trim((string) $label) : '';
        $valStr = is_scalar($value) ? trim((string) $value) : '';
        if ($labelStr === '' && $valStr === '') {
            return '';
        }

        $locale = $this->localeContext->getLocale();
        $cacheKey = $locale . "\x1F" . $labelStr . "\x1F" . $valStr . "\x1F" . implode(',', $categories);
        if (isset($this->optionTranslationCache[$cacheKey])) {
            return $this->optionTranslationCache[$cacheKey];
        }

        $resolved = $this->resolveOptionCascade($labelStr, $valStr, $categories, $locale);
        BoundedLruMap::put($this->optionTranslationCache, $cacheKey, $resolved, 512, self::class);

        return $resolved;
    }

    /**
     * Translates a message using `t(category, message, params)` function syntax.
     *
     * @param array<string, mixed> $parameters
     */
    #[AsTwigFunction('t')]
    public function translateFunction(string $category, string $message, array $parameters = []): ?string
    {
        return $this->resolveTranslation($message, $category, $parameters);
    }

    /**
     * Translates a message directly using `__t()` syntax with original text fallback.
     *
     * @param array<string, mixed> $parameters
     */
    #[AsTwigFunction('__t')]
    public function translateDirect(?string $message, string $category = 'app', array $parameters = []): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        return $this->translateMessage($message, $category, $parameters) ?? $message;
    }

    #[AsTwigFilter('json_decode')]
    public function jsonDecodeFilter(mixed $value, bool $assoc = true): mixed
    {
        return JsonArrayHelper::decode($value);
    }

    /**
     * Translates a CLDR pluralized message key (`{baseKey}_{one|few|many}`) with `{count}` interpolation.
     *
     * @param array<string, mixed> $parameters
     */
    #[AsTwigFilter('trans_plural')]
    #[AsTwigFunction('trans_plural')]
    public function translatePlural(
        string $baseKey,
        int|float $count,
        string $category = 'app',
        array $parameters = [],
    ): string {
        if ($baseKey === '') {
            return '';
        }
        $locale = $this->localeContext->getLocale();
        $suffix = LocalePluralAndDateFormatter::resolvePluralSuffix($count, $locale);
        $params = ['count' => $count, ...$parameters];
        foreach (["{$baseKey}_{$suffix}", "{$baseKey}_many", $baseKey] as $candidate) {
            $resolved = $this->resolveTranslation($candidate, $category, $params);
            if ($resolved !== null && $resolved !== $candidate) {
                return $resolved;
            }
        }

        return $this->resolveTranslation($baseKey, $category, $params) ?? $baseKey;
    }

    /**
     * Formats a date as a locale- and user-timezone-aware long header date (`EEEE, d MMMM`).
     */
    #[AsTwigFilter('localized_long_date')]
    #[AsTwigFunction('localized_long_date')]
    public function formatLocalizedLongDate(
        DateTimeInterface|int|string|null $date = 'now',
        ?string $timezone = null,
        ?string $locale = null,
    ): string {
        $activeLocale = ($locale !== null && trim($locale) !== '') ? trim($locale) : $this->localeContext->getLocale();

        return LocalePluralAndDateFormatter::formatLongDate(
            $date,
            $timezone,
            $activeLocale,
            fn(string $word): string => $this->translateDirect($word, 'app')
        );
    }

    #[AsTwigFilter('localized_date')]
    #[AsTwigFunction('localized_date')]
    public function formatLocalizedDate(
        DateTimeInterface|int|string|null $date,
        ?string $timezone = null,
        ?string $locale = null,
        string $dateStyle = 'medium',
    ): string {
        $activeLocale = ($locale !== null && trim($locale) !== '') ? trim($locale) : $this->localeContext->getLocale();

        return LocalePluralAndDateFormatter::formatLocalizedDate($date, $timezone, $activeLocale, $dateStyle);
    }

    #[AsTwigFilter('localized_datetime')]
    #[AsTwigFunction('localized_datetime')]
    public function formatLocalizedDateTime(
        DateTimeInterface|int|string|null $date,
        ?string $timezone = null,
        ?string $locale = null,
        string $dateStyle = 'medium',
        string $timeStyle = 'short',
    ): string {
        $activeLocale = ($locale !== null && trim($locale) !== '') ? trim($locale) : $this->localeContext->getLocale();

        return LocalePluralAndDateFormatter::formatLocalizedDateTime(
            $date,
            $timezone,
            $activeLocale,
            $dateStyle,
            $timeStyle
        );
    }

    /**
     * The label is looked up exactly in each category; the stored value only in the option's own (first) category.
     * Generic UI words must not translate stored values (the SMTP mechanism `LOGIN` is not the "Sign in" button).
     *
     * @param list<string> $categories
     */
    private function resolveOptionCascade(string $label, string $value, array $categories, string $locale): string
    {
        foreach ($label !== '' ? $categories : [] as $category) {
            $found = $this->exactLookup->findExactMessage($label, $category, $locale);
            if ($found !== null) {
                return $found;
            }
        }
        $own = ($value !== '' && $categories !== [])
            ? $this->exactLookup->findExactMessage($value, $categories[0], $locale)
            : null;

        return $own ?? ($label !== '' ? $label : $value);
    }

    private function resolveMemoizedStaticBundle(string $locale): ?string
    {
        if (array_key_exists($locale, self::$staticBundleCache)) {
            return self::$staticBundleCache[$locale];
        }
        $path = JsTranslationCatalogBuilder::ensureStaticBundle($locale);
        BoundedLruMap::put(self::$staticBundleCache, $locale, $path, 8, self::class);

        return $path;
    }

    private function isPartialHtmxRequest(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');

        return str_contains($uri, '/htmx/')
            && (string) ($_SERVER['HTTP_HX_BOOSTED'] ?? '') !== 'true';
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function resolveTranslation(string $message, string $category, array $parameters): ?string
    {
        $locale = $this->localeContext->getLocale();
        $translated = $this->translator->translate($message, $parameters, $category, $locale);

        if ($translated === $message && $this->exactLookup->findExactMessage($message, $category, $locale) === null) {
            $fallback = $this->resolveFallbackTranslation($message, $category, $parameters, $locale);
            if ($fallback !== null) {
                return $fallback;
            }
        }

        return $this->isUntranslatedMachineKey($translated, $message) ? null : $translated;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function resolveFallbackTranslation(
        string $message,
        string $category,
        array $parameters,
        string $locale
    ): ?string {
        if ($category !== 'app') {
            $fallback = $this->translator->translate($message, $parameters, 'app', $locale);
            if ($fallback !== $message) {
                return $fallback;
            }
        }

        $dotPos = strpos($message, '.');
        if ($dotPos !== false && $dotPos > 0) {
            $prefix = substr($message, 0, $dotPos);
            $strippedKey = substr($message, $dotPos + 1);
            if ($strippedKey !== '' && in_array($prefix, self::DOT_PREFIX_CATEGORIES, true)) {
                $fallback = $this->translator->translate($strippedKey, $parameters, $prefix, $locale);
                if ($fallback !== $strippedKey) {
                    return $fallback;
                }
            }
        }

        return null;
    }

    private function isUntranslatedMachineKey(string $translated, string $message): bool
    {
        if ($translated !== $message || str_contains($message, ' ')) {
            return false;
        }
        if ((bool) preg_match('/^[a-z0-9_.-]+$/i', $message) === false) {
            return false;
        }

        return str_contains($message, '.')
            || str_contains($message, '_')
            || in_array($message, self::COMMON_MACHINE_WORDS, true);
    }
}
