<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Native Accessible FAQ Accordion Widget Block (`faq_accordion`) using `<details>`/`<summary>`.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class FaqAccordionWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'card', 'compact'];

    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $fallbackFaqs = isset($options['faqs']) && is_array($options['faqs']) ? $options['faqs'] : [];
        $raw = isset($options['items']) && is_array($options['items']) ? $options['items'] : $fallbackFaqs;
        $items = $this->normalizeItems($raw);
        if ($items === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'faq_eyebrow',
            'Help & answers',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'faq_title',
            'Frequently asked questions',
            [],
            $locale
        )));
        $openFirst = (bool) ($options['open_first'] ?? false);

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/faq_accordion.twig', [
            'variant'    => $variant,
            'eyebrow'    => $eyebrow,
            'title'      => $title,
            'open_first' => $openFirst,
            'items'      => $items,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $title, $openFirst, $items);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<mixed> $raw
     * @return list<array{question: string, answer: string}>
     */
    private function normalizeItems(array $raw): array
    {
        $out = [];
        foreach (array_slice($raw, 0, 20) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $q = trim((string) ($entry['question'] ?? $entry['q'] ?? ''));
            $a = trim((string) ($entry['answer'] ?? $entry['a'] ?? ''));
            if ($q !== '' && $a !== '') {
                $out[] = ['question' => $q, 'answer' => $a];
            }
        }

        return $out;
    }

    /**
     * @param list<array{question: string, answer: string}> $items
     */
    private function renderFallback(string $variant, string $title, bool $openFirst, array $items): string
    {
        $e = CmsBlockSupport::esc(...);
        $list = '';
        foreach ($items as $idx => $it) {
            $openAttr = ($openFirst && $idx === 0) ? ' open' : '';
            $list .= '<details class="shop-card shop-faq__item"' . $openAttr . '>'
                . '<summary class="shop-faq__question"><span>' . $e($it['question']) . '</span>'
                . '<i class="bi bi-chevron-down shop-faq__chevron" aria-hidden="true"></i></summary>'
                . '<div class="shop-faq__answer"><p>' . $e($it['answer']) . '</p></div></details>';
        }

        return '<section class="shop-faq shop-faq--' . $e($variant) . '">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . '<div class="shop-faq__list">' . $list . '</div></section>';
    }
}
