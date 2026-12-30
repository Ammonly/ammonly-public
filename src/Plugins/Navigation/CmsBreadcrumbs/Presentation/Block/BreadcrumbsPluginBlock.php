<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\CmsBreadcrumbs\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;

/**
 * Storefront & CMS Breadcrumbs Page Plugin.
 */
final readonly class BreadcrumbsPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['standard', 'compact', 'card'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        /** @var list<array{label?: string, title?: string, url?: string|null}> $rawItems */
        $rawItems = is_array($options['breadcrumbs'] ?? null) ? array_values($options['breadcrumbs']) : [];
        if ($rawItems === [] && isset($options['current_title']) && trim((string) $options['current_title']) !== '') {
            $rawItems = [
                [
                    'label' => (string) ($options['home_label'] ?? 'Store'),
                    'url'   => (string) ($options['home_url'] ?? '/cms'),
                ],
                ['label' => (string) $options['current_title'], 'url' => null],
            ];
        }
        if ($rawItems === []) {
            return '';
        }

        $variant = $this->resolveVariant($options, 'standard');
        $wrapperClass = match ($variant) {
            'card'    => 'card border-0 shop-surface-card px-3 py-2 rounded-3 mb-3',
            'compact' => 'py-1 mb-2',
            default   => 'mb-3',
        };

        $lastIndex = count($rawItems) - 1;
        $crumbs = [];
        foreach ($rawItems as $idx => $item) {
            $label = (string) ($item['label'] ?? $item['title'] ?? '');
            $rawUrl = isset($item['url']) ? trim((string) $item['url']) : '';
            $safeUrl = $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '') : '';
            $isActive = $idx === $lastIndex || $safeUrl === '';
            $crumbs[] = ['label' => $label, 'url' => $safeUrl, 'active' => $isActive];
        }

        return $this->renderPluginTemplate(
            'cms_breadcrumbs',
            [
                'variant'       => $variant,
                'wrapper_class' => $wrapperClass,
                'crumbs'        => $crumbs,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
