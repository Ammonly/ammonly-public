<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\CmsAccountMenu\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Storefront Customer Account & Guest Login Dropdown Page Plugin (`status` position).
 */
final readonly class CmsAccountMenuPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'icon_only'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (($options['show_account'] ?? true) === false) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $accountLabel = $this->translate('shop_account_menu_aria', 'Customer account menu', 'cms');

        return $this->renderPluginTemplate(
            'account_menu',
            array_merge($options, [
                'variant'       => $variant,
                'show_account'  => true,
                'account_label' => $accountLabel,
            ]),
            'cms/blocks/storefront_account_menu.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
