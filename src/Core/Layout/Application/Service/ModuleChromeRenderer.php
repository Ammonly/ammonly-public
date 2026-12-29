<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Twig\Environment as TwigEnvironment;
use Twig\Markup;

/**
 * Renders Ammonly layout module chromes (`none`, `raw`, `noCard`, `html5`, `card`,
 * `bordered`, `hero`, `well`), honoring semantic `module_tag`, `heading_tag`, `header_class`,
 * `css_classes`, `show_title`, and custom template `chromes/*.twig` overrides.
 *
 * @package App\Core\Layout\Application\Service
 */
final class ModuleChromeRenderer
{
    private const array ALLOWED_MODULE_TAGS = ['div', 'nav', 'aside', 'section', 'header', 'footer', 'article'];
    private const array ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div'];

    /** @var array<string, callable(string, array<string, mixed>): string> */
    private array $customChromes = [];

    public function __construct(
        private readonly ?TwigEnvironment $twig = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function renderChrome(string $content, string $chrome = 'raw', array $options = []): string
    {
        $normalized = trim($chrome);
        if ($content === '' || $normalized === '' || in_array($normalized, ['raw', 'none', 'inherited'], true)) {
            return $content;
        }
        if (isset($this->customChromes[$chrome])) {
            return ($this->customChromes[$chrome])($content, $options);
        }

        return $this->tryRenderTemplateChrome($normalized, $content, $options) ?? match ($normalized) {
            'card'     => $this->renderCardChrome($content, $options),
            'noCard'   => $this->renderSemanticChrome($content, $options, 'mod-nocard'),
            'html5'    => $this->renderSemanticChrome($content, $options, 'mod-html5'),
            'bordered' => $this->renderBorderedChrome($content, $options),
            'hero'     => $this->renderHeroChrome($content, $options),
            'well'     => $this->renderWellChrome($content, $options),
            default    => $content,
        };
    }

    /**
     * @param callable(string, array<string, mixed>): string $renderer
     */
    public function registerChrome(string $name, callable $renderer): void
    {
        $this->customChromes[$name] = $renderer;
    }

    /** @param array<string, mixed> $options */
    private function tryRenderTemplateChrome(string $chrome, string $content, array $options): ?string
    {
        $candidate = $this->resolveChromeTemplateCandidate($chrome);
        if ($this->twig === null || $candidate === null) {
            return null;
        }
        $resolved = $this->findExistingChromeTemplate($candidate, $options);
        if ($resolved === null) {
            return null;
        }

        return $this->twig->render($resolved, [
            'content'      => new Markup($content, 'UTF-8'),
            'title'        => (string) ($options['title'] ?? ''),
            'show_title'   => !array_key_exists('show_title', $options) || (bool) $options['show_title'],
            'module_tag'   => $this->resolveModuleTag($options),
            'heading_tag'  => $this->resolveHeadingTag($options),
            'header_class' => $this->sanitizeClassList($options['header_class'] ?? null),
            'css_classes'  => $this->sanitizeClassList($options['css_classes'] ?? null),
            'options'      => $options,
        ]);
    }

    /** @param array<string, mixed> $options */
    private function findExistingChromeTemplate(string $candidate, array $options): ?string
    {
        if ($this->twig === null) {
            return null;
        }
        $loader = $this->twig->getLoader();
        $isShop = in_array($options['active_tier'] ?? '', ['cms', 'shop'], true)
            || in_array($options['theme_name'] ?? '', ['cms', 'shop'], true);
        $paths = $isShop ? ['cms/' . $candidate, $candidate] : [$candidate];
        foreach ($paths as $path) {
            if ($loader->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    private function resolveChromeTemplateCandidate(string $chrome): ?string
    {
        if (preg_match('/^[a-zA-Z0-9_:-]{1,64}$/', $chrome) !== 1) {
            return null;
        }
        $chromeSlug = str_contains($chrome, ':') ? substr($chrome, strpos($chrome, ':') + 1) : $chrome;

        return preg_match('/^[a-zA-Z0-9_-]{1,48}$/', $chromeSlug) === 1
            ? 'chromes/' . $chromeSlug . '.twig'
            : null;
    }

    /** @param array<string, mixed> $options */
    private function renderCardChrome(string $content, array $options): string
    {
        $tag = $this->resolveModuleTag($options);
        $hTag = $this->resolveHeadingTag($options);
        $showTitle = !array_key_exists('show_title', $options) || (bool) $options['show_title'];
        $title = $showTitle && isset($options['title'])
            ? htmlspecialchars((string) $options['title'], ENT_QUOTES, 'UTF-8')
            : '';
        $icon = isset($options['icon'])
            ? '<i class="' . htmlspecialchars((string) $options['icon'], ENT_QUOTES, 'UTF-8') . ' me-2"></i>'
            : '';
        $subtitle = isset($options['subtitle'])
            ? '<div class="card-subtitle text-secondary">'
                . htmlspecialchars((string) $options['subtitle'], ENT_QUOTES, 'UTF-8') . '</div>'
            : '';

        $headerCls = trim('card-header ' . $this->sanitizeClassList($options['header_class'] ?? null));
        $headerHtml = $title !== ''
            ? sprintf(
                '<div class="%s"><%s class="card-title">%s%s</%s>%s</div>',
                $headerCls,
                $hTag,
                $icon,
                $title,
                $hTag,
                $subtitle
            )
            : '';

        $extraCls = $this->sanitizeClassList($options['css_classes'] ?? null);
        $cardCls = $extraCls !== '' ? 'card mb-3 ' . $extraCls : 'card mb-3';

        return sprintf(
            '<%s class="%s">%s<div class="card-body">%s</div></%s>',
            $tag,
            $cardCls,
            $headerHtml,
            $content,
            $tag
        );
    }

    /** @param array<string, mixed> $options */
    private function renderSemanticChrome(string $content, array $options, string $baseClass): string
    {
        $tag = $this->resolveModuleTag($options);
        $hTag = $this->resolveHeadingTag($options);
        $showTitle = !array_key_exists('show_title', $options) || (bool) $options['show_title'];
        $title = $showTitle && isset($options['title'])
            ? htmlspecialchars(trim((string) $options['title']), ENT_QUOTES, 'UTF-8')
            : '';
        $hCls = $this->sanitizeClassList($options['header_class'] ?? null);
        $hAttr = $hCls !== '' ? ' class="' . $hCls . '"' : '';
        $headingHtml = $title !== '' ? sprintf('<%s%s>%s</%s>', $hTag, $hAttr, $title, $hTag) : '';

        $extraCls = $this->sanitizeClassList($options['css_classes'] ?? null);
        $cls = trim($baseClass . ' ' . $extraCls);

        return sprintf('<%s class="%s">%s%s</%s>', $tag, $cls, $headingHtml, $content, $tag);
    }

    /** @param array<string, mixed> $options */
    private function renderBorderedChrome(string $content, array $options = []): string
    {
        $extra = $this->sanitizeClassList($options['css_classes'] ?? null);
        $cls = $extra !== '' ? 'border rounded p-3 mb-3 bg-body ' . $extra : 'border rounded p-3 mb-3 bg-body';

        return sprintf('<div class="%s">%s</div>', $cls, $content);
    }

    /** @param array<string, mixed> $options */
    private function renderHeroChrome(string $content, array $options): string
    {
        $title = isset($options['title'])
            ? '<h2 class="display-6 fw-bold mb-3">'
                . htmlspecialchars((string) $options['title'], ENT_QUOTES, 'UTF-8') . '</h2>'
            : '';

        return sprintf('<div class="p-4 mb-4 rounded-3 bg-light text-dark shadow-sm">%s%s</div>', $title, $content);
    }

    /** @param array<string, mixed> $options */
    private function renderWellChrome(string $content, array $options = []): string
    {
        $extra = $this->sanitizeClassList($options['css_classes'] ?? null);
        $cls = $extra !== '' ? 'bg-body-tertiary p-3 rounded mb-3 ' . $extra : 'bg-body-tertiary p-3 rounded mb-3';

        return sprintf('<div class="%s">%s</div>', $cls, $content);
    }

    /** @param array<string, mixed> $options */
    private function resolveModuleTag(array $options): string
    {
        $raw = strtolower(trim((string) ($options['module_tag'] ?? 'div')));

        return in_array($raw, self::ALLOWED_MODULE_TAGS, true) ? $raw : 'div';
    }

    /** @param array<string, mixed> $options */
    private function resolveHeadingTag(array $options): string
    {
        $raw = strtolower(trim((string) ($options['heading_tag'] ?? 'h3')));

        return in_array($raw, self::ALLOWED_HEADING_TAGS, true) ? $raw : 'h3';
    }

    private function sanitizeClassList(mixed $raw): string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return '';
        }
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        $safe = array_filter(
            $parts,
            static fn(string $t): bool => preg_match('/^[a-zA-Z0-9_:-]{1,64}$/', $t) === 1
        );

        return implode(' ', $safe);
    }
}
