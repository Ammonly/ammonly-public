<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\FeaturePillars\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;

/**
 * Storefront Trust & Feature Pillars Page Plugin (`card`|`default`|`compact`|`usp_bar`).
 */
final readonly class FeaturePillarsWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['card', 'default', 'compact', 'usp_bar'];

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
        $rawPillars = isset($options['pillars']) && is_array($options['pillars']) ? $options['pillars'] : [];
        $pillars = $this->normalizePillars($rawPillars);
        if ($pillars === []) {
            return '';
        }

        $variant = $this->resolveVariant($options, 'card');
        $columns = max(1, min(4, (int) ($options['columns'] ?? count($pillars))));
        $colClass = match ($columns) {
            1       => 'col-12',
            2       => 'col-12 col-md-6',
            3       => 'col-12 col-md-4',
            default => 'col-12 col-sm-6 col-lg-3',
        };
        $title = trim((string) ($options['title'] ?? ''));

        return $this->renderPluginTemplate(
            'feature_pillars',
            [
                'variant'   => $variant,
                'col_class' => $colClass,
                'pillars'   => $pillars,
                'title'     => $title,
            ],
            'cms/plugins/feature_pillars.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
}
