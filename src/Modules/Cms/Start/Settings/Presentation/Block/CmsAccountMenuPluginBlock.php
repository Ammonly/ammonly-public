<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Storefront Customer Account & Guest Login Dropdown UI Plugin Block (`status` position).
 *
 * Delegates markup to overrideable `shop/blocks/storefront_account_menu.twig` so catalog-only
 * shops can disable customer account menus through `#1081 layout_widgets`.
 *
 * @package App\Modules\Cms\Presentation\Block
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

        $rendered = $this->renderBlockTemplate(
            'cms/blocks/storefront_account_menu.twig',
            array_merge($options, [
                'variant'       => $variant,
                'show_account'  => true,
                'account_label' => $accountLabel,
            ])
        );
        if ($rendered !== null) {
            return $rendered;
        }

        $ariaEsc = $this->esc($accountLabel);
        $labelHtml = $variant === 'icon_only' ? '' : '<span class="d-none d-md-inline">Account</span>';

        return sprintf(
            '<a href="/cms/login" class="shop-action-pill d-inline-flex align-items-center gap-2 '
            . 'text-decoration-none ammonly-plugin-shop-account" title="%s" aria-label="%s">'
            . '<i class="bi bi-person-circle fs-5" aria-hidden="true"></i>%s</a>',
            $ariaEsc,
            $ariaEsc,
            $labelHtml
        );
    }
}
