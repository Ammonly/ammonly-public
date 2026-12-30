<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\FaqAccordion\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Native Accessible FAQ Accordion Page Plugin (`faq_accordion`) using `<details>`/`<summary>`.
 */
final readonly class FaqAccordionWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card', 'compact'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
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
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'faq_title',
            'Frequently asked questions',
            [],
            $locale,
        )));
        $openFirst = (bool) ($options['open_first'] ?? false);

        return $this->renderPluginTemplate(
            'faq_accordion',
            [
                'variant'    => $variant,
                'eyebrow'    => $eyebrow,
                'title'      => $title,
                'open_first' => $openFirst,
                'items'      => $items,
            ],
            'cms/plugins/faq_accordion.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
}
