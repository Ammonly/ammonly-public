<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\ArticlePrevNext\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Previous / Next Article Navigation CMS Page Plugin.
 */
final readonly class ArticlePrevNextPluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(?TranslatorInterface $translator = null, ?TwigEnvironment $twig = null)
    {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'card', 'compact'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        [$prev, $next] = $this->resolveAdjacentPages($options);
        if ($prev === null && $next === null) {
            return '';
        }

        $locale = (string) ($options['language_code'] ?? '');
        $defaultPrev = $this->translateWithLocale('cms_prev_article', 'Previous Article', $locale);
        $defaultNext = $this->translateWithLocale('cms_next_article', 'Next Article', $locale);
        $prevLabel = trim((string) ($options['prev_label'] ?? '')) ?: $defaultPrev;
        $nextLabel = trim((string) ($options['next_label'] ?? '')) ?: $defaultNext;

        return $this->renderPluginTemplate(
            'article_prev_next',
            [
                'variant'    => $this->resolveVariant($options),
                'prev'       => $prev,
                'next'       => $next,
                'prev_label' => $prevLabel,
                'next_label' => $nextLabel,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: array{title: string, url: string}|null, 1: array{title: string, url: string}|null}
     */
    private function resolveAdjacentPages(array $options): array
    {
        $basePrefix = rtrim((string) ($options['base_path'] ?? '/cms'), '/');
        $prev = $this->normalizePageLink($options['prev_page'] ?? null, $basePrefix);
        $next = $this->normalizePageLink($options['next_page'] ?? null, $basePrefix);
        if ($prev !== null || $next !== null) {
            return [$prev, $next];
        }

        $currentSlug = (string) ($options['current_slug'] ?? '');
        $navPages = is_array($options['nav_pages'] ?? null) ? array_values($options['nav_pages']) : [];
        if ($currentSlug === '' || count($navPages) < 2) {
            return [null, null];
        }

        return $this->findAdjacentInNavList($navPages, $currentSlug, $basePrefix);
    }

    /**
     * @param list<mixed> $navPages
     * @return array{0: array{title: string, url: string}|null, 1: array{title: string, url: string}|null}
     */
    private function findAdjacentInNavList(array $navPages, string $currentSlug, string $basePrefix): array
    {
        foreach ($navPages as $idx => $item) {
            if ($this->extractItemSlug($item) === $currentSlug) {
                $prevItem = $idx > 0 ? $this->normalizePageLink($navPages[$idx - 1], $basePrefix) : null;
                $nextItem = isset($navPages[$idx + 1])
                    ? $this->normalizePageLink($navPages[$idx + 1], $basePrefix)
                    : null;

                return [$prevItem, $nextItem];
            }
        }

        return [null, null];
    }

    private function extractItemSlug(mixed $item): string
    {
        if (is_object($item)) {
            return (string) ($item->slug ?? '');
        }

        return is_array($item) ? (string) ($item['slug'] ?? '') : '';
    }

    /**
     * @return array{title: string, url: string}|null
     */
    private function normalizePageLink(mixed $item, string $basePrefix): ?array
    {
        if (!is_object($item) && !is_array($item)) {
            return null;
        }

        if (is_object($item)) {
            $slug = (string) ($item->slug ?? '');
            $title = (string) ($item->title ?? '');
            $rawUrl = $slug !== '' ? $basePrefix . '/' . ltrim($slug, '/') : '';
        } else {
            $slug = (string) ($item['slug'] ?? '');
            $title = (string) ($item['title'] ?? $item['label'] ?? '');
            $rawUrl = (string) ($item['url'] ?? ($slug !== '' ? $basePrefix . '/' . ltrim($slug, '/') : ''));
        }

        return ($rawUrl !== '' && $title !== '')
            ? ['title' => $title, 'url' => SafeCmsUrlFilter::sanitize($rawUrl)]
            : null;
    }

    private function translateWithLocale(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $cleanLoc = $locale !== '' && $locale !== '*' ? $locale : null;
        $out = $this->translator->translate($key, [], 'cms', $cleanLoc);

        return ($out !== '' && $out !== $key) ? $out : $fallback;
    }
}
