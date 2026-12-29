<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Storefront Trust & Feature Pillars Widget Block (`card`|`default`|`compact`|`usp_bar`)
 * built on Design System v2 tokens with zero raw Bootstrap color/badge CSS leakage.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class FeaturePillarsWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['card', 'default', 'compact', 'usp_bar'];

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawPillars = isset($options['pillars']) && is_array($options['pillars']) ? $options['pillars'] : [];
        $pillars = $this->normalizePillars($rawPillars);
        if ($pillars === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $columns = max(1, min(4, (int) ($options['columns'] ?? count($pillars))));
        $colClass = match ($columns) {
            1       => 'col-12',
            2       => 'col-12 col-md-6',
            3       => 'col-12 col-md-4',
            default => 'col-12 col-sm-6 col-lg-3',
        };
        $title = trim((string) ($options['title'] ?? ''));

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/feature_pillars.twig', [
            'variant'   => $variant,
            'col_class' => $colClass,
            'pillars'   => $pillars,
            'title'     => $title,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $colClass, $pillars, $title);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'card')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'card';
    }

    /**
     * @param array<mixed> $rawPillars
     * @return list<array{title: string, description: string, badge: string, icon: string}>
     */
    private function normalizePillars(array $rawPillars): array
    {
        $out = [];
        foreach ($rawPillars as $pillar) {
            if (!is_array($pillar)) {
                continue;
            }
            $title = trim((string) ($pillar['title'] ?? ''));
            $desc = trim((string) ($pillar['description'] ?? ''));
            if ($title === '' && $desc === '') {
                continue;
            }
            $out[] = [
                'title'       => $title,
                'description' => $desc,
                'badge'       => trim((string) ($pillar['badge'] ?? '')),
                'icon'        => CmsBlockSupport::sanitizeIcon((string) ($pillar['icon'] ?? ''), 'bi bi-shield-check'),
            ];
        }

        return $out;
    }

    /**
     * @param list<array{title: string, description: string, badge: string, icon: string}> $pillars
     */
    private function renderFallback(string $variant, string $colClass, array $pillars, string $title): string
    {
        $e = CmsBlockSupport::esc(...);
        $headHtml = $title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

        if ($variant === 'usp_bar') {
            $items = '';
            foreach ($pillars as $p) {
                $descHtml = $p['description'] !== ''
                    ? '<span class="shop-pillar__desc">' . $e($p['description']) . '</span>'
                    : '';
                $items .= '<li class="shop-usp-strip__item"><span class="shop-pillar__icon" aria-hidden="true">'
                    . '<i class="' . $e($p['icon']) . '"></i></span><div class="shop-usp-strip__copy">'
                    . '<strong class="shop-pillar__title">' . $e($p['title']) . '</strong>'
                    . $descHtml
                    . '</div></li>';
            }

            return '<section class="shop-pillars shop-pillars--usp_bar">' . $headHtml
                . '<ul class="shop-usp-strip">' . $items . '</ul></section>';
        }

        $cards = '';
        foreach ($pillars as $p) {
            $badgeHtml = $p['badge'] !== ''
                ? '<span class="shop-badge shop-badge--neutral">' . $e($p['badge']) . '</span>'
                : '';
            $cards .= '<div class="' . $e($colClass) . '"><article class="shop-card shop-pillar-card">'
                . '<div class="shop-pillar__icon" aria-hidden="true"><i class="' . $e($p['icon']) . '"></i></div>'
                . '<div class="shop-pillar__body">' . $badgeHtml
                . '<h4 class="shop-pillar__title">' . $e($p['title']) . '</h4>'
                . '<p class="shop-pillar__desc">' . $e($p['description']) . '</p></div></article></div>';
        }

        return '<section class="shop-pillars shop-pillars--' . $e($variant) . '">' . $headHtml
            . '<div class="row g-3 shop-pillars__grid">' . $cards . '</div></section>';
    }
}
