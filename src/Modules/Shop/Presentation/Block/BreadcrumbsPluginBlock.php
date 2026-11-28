<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;

/**
 * Breadcrumbs UI & CMS Plugin Block (Joomla 6 mod_breadcrumbs equivalent).
 *
 * Supports display variants: 'standard', 'compact', 'card'.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class BreadcrumbsPluginBlock implements BlockInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        /** @var list<array{label?: string, title?: string, url?: string|null}> $items */
        $items = is_array($options['breadcrumbs'] ?? null) ? array_values($options['breadcrumbs']) : [];
        if ($items === [] && isset($options['current_title']) && trim((string) $options['current_title']) !== '') {
            $homeLabel = (string) ($options['home_label'] ?? 'Store');
            $homeUrl = (string) ($options['home_url'] ?? '/shop');
            $items = [
                ['label' => $homeLabel, 'url' => $homeUrl],
                ['label' => (string) $options['current_title'], 'url' => null],
            ];
        }

        if ($items === []) {
            return '';
        }

        $variant = (string) ($options['display_variant'] ?? $options['variant'] ?? 'standard');
        $listHtml = $this->renderItems($items);

        $wrapperClass = match ($variant) {
            'card'    => 'card border-0 shop-surface-card px-3 py-2 rounded-3 mb-3',
            'compact' => 'py-1 mb-2',
            default   => 'mb-3',
        };

        return sprintf(
            '<nav aria-label="Breadcrumb" class="cms-plugin-breadcrumbs %s">'
            . '<ol class="breadcrumb mb-0 small">%s</ol></nav>',
            $wrapperClass,
            $listHtml
        );
    }

    /**
     * @param list<array{label?: string, title?: string, url?: string|null}> $items
     */
    private function renderItems(array $items): string
    {
        $html = '';
        $lastIndex = count($items) - 1;

        foreach ($items as $idx => $item) {
            $rawLabel = (string) ($item['label'] ?? $item['title'] ?? '');
            $label = htmlspecialchars($rawLabel, ENT_QUOTES, 'UTF-8');
            $rawUrl = isset($item['url']) ? trim((string) $item['url']) : '';
            $safeUrl = $rawUrl !== '' ? SafeStorefrontUrlFilter::sanitize($rawUrl, '') : '';
            $url = $safeUrl !== '' ? htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8') : null;
            $isLast = $idx === $lastIndex;

            if ($isLast || $url === null) {
                $html .= sprintf(
                    '<li class="breadcrumb-item active shop-text-heading" aria-current="page">%s</li>',
                    $label
                );
            } else {
                $html .= sprintf(
                    '<li class="breadcrumb-item"><a href="%s" class="shop-text-muted text-decoration-none">%s</a></li>',
                    $url,
                    $label
                );
            }
        }

        return $html;
    }
}
