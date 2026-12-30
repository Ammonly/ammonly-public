<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\UspBar\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;

/**
 * Horizontal Storefront USP / Trust Benefits Bar Page Plugin (`usp_bar`).
 */
final readonly class UspBarWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'compact', 'card'];

    public function __construct(?TwigEnvironment $twig = null)
    {
        parent::__construct($twig);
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
        $fallbackItems = isset($options['pillars']) && is_array($options['pillars']) ? $options['pillars'] : [];
        $rawItems = isset($options['items']) && is_array($options['items']) ? $options['items'] : $fallbackItems;
        $items = $this->normalizeItems($rawItems);
        if ($items === []) {
            return '';
        }

        return $this->renderPluginTemplate(
            'usp_bar',
            [
                'variant' => $this->resolveVariant($options),
                'items'   => $items,
            ],
            'cms/plugins/usp_bar.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<mixed> $rawItems
     * @return list<array{icon: string, title: string, subtitle: string, url: string}>
     */
    private function normalizeItems(array $rawItems): array
    {
        $out = [];
        foreach (array_slice($rawItems, 0, 6) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $title = trim((string) ($entry['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $rawUrl = trim((string) ($entry['url'] ?? ''));
            $out[] = [
                'icon'     => CmsBlockSupport::sanitizeIcon((string) ($entry['icon'] ?? ''), 'bi bi-shield-check'),
                'title'    => $title,
                'subtitle' => trim((string) ($entry['subtitle'] ?? $entry['description'] ?? '')),
                'url'      => $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '#') : '',
            ];
        }

        return $out;
    }
}
