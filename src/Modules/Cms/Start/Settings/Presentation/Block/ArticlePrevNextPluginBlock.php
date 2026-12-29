<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Previous / Next Article Navigation CMS Plugin Block across all tiers (`1..N`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class ArticlePrevNextPluginBlock implements BlockInterface
{
    public function __construct(private ?TranslatorInterface $translator = null)
    {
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
        $defaultPrev = $this->translate('cms_prev_article', 'Previous Article', $locale);
        $defaultNext = $this->translate('cms_next_article', 'Next Article', $locale);
        $prevLabel = htmlspecialchars((string) ($options['prev_label'] ?? $defaultPrev), ENT_QUOTES, 'UTF-8');
        $nextLabel = htmlspecialchars((string) ($options['next_label'] ?? $defaultNext), ENT_QUOTES, 'UTF-8');

        $prevHtml = $prev !== null
            ? sprintf(
                '<a href="%s" rel="prev" class="card shop-surface-card '
                . 'text-decoration-none p-3 h-100 d-flex flex-column justify-content-center rounded-4">'
                . '<span class="small shop-text-muted text-body-secondary mb-1">'
                . '<i class="bi bi-arrow-left me-1" aria-hidden="true"></i>%s</span>'
                . '<span class="fw-semibold shop-text-heading text-body">%s</span></a>',
                htmlspecialchars($prev['url'], ENT_QUOTES, 'UTF-8'),
                $prevLabel,
                htmlspecialchars($prev['title'], ENT_QUOTES, 'UTF-8')
            )
            : '';

        $nextHtml = $next !== null
            ? sprintf(
                '<a href="%s" rel="next" class="card shop-surface-card '
                . 'text-decoration-none p-3 h-100 d-flex flex-column justify-content-center text-end rounded-4">'
                . '<span class="small shop-text-muted text-body-secondary mb-1">%s'
                . '<i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></span>'
                . '<span class="fw-semibold shop-text-heading text-body">%s</span></a>',
                htmlspecialchars($next['url'], ENT_QUOTES, 'UTF-8'),
                $nextLabel,
                htmlspecialchars($next['title'], ENT_QUOTES, 'UTF-8')
            )
            : '';

        return sprintf(
            '<nav aria-label="Article navigation" class="cms-plugin-prev-next mt-4 pt-3 '
            . 'border-top border-secondary-subtle">'
            . '<div class="row g-3"><div class="col-12 col-sm-6">%s</div>'
            . '<div class="col-12 col-sm-6">%s</div></div></nav>',
            $prevHtml,
            $nextHtml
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

        $prefix = $basePrefix !== '' ? $basePrefix : '';
        if (is_object($item)) {
            $slug = (string) ($item->slug ?? '');
            $title = (string) ($item->title ?? '');
            $rawUrl = $slug !== '' ? $prefix . '/' . ltrim($slug, '/') : '';
        } else {
            $slug = (string) ($item['slug'] ?? '');
            $title = (string) ($item['title'] ?? $item['label'] ?? '');
            $rawUrl = (string) ($item['url'] ?? ($slug !== '' ? $prefix . '/' . ltrim($slug, '/') : ''));
        }

        return ($rawUrl !== '' && $title !== '')
            ? ['title' => $title, 'url' => SafeCmsUrlFilter::sanitize($rawUrl)]
            : null;
    }

    private function translate(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $cleanLoc = $locale !== '' && $locale !== '*' ? $locale : null;
        $out = $this->translator->translate($key, [], 'cms', $cleanLoc);

        return ($out !== '' && $out !== $key) ? $out : $fallback;
    }
}
