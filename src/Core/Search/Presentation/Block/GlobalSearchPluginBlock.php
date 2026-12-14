<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Global Search UI Plugin Block (`search` position across all 4 tiers).
 *
 * Renders overrideable `blocks/global_search.twig` and registers search & keyboard-shortcuts
 * modal companions (`global_search_modal`, `search_settings_modal`, `keyboard_shortcuts_modal`).
 */
final readonly class GlobalSearchPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'storefront'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $isShop = $this->isStorefrontSurface($options) || $variant === 'storefront';
        $searchLabel = trim((string) ($options['search_label'] ?? ''))
            ?: $this->translate('app.search', 'Search');

        if (!$isShop) {
            $this->registerCompanionTemplate(
                $options,
                'global_search_modal',
                'search/global_search_modal.twig',
                $options
            );
            $this->registerCompanionTemplate(
                $options,
                'search_settings_modal',
                'search/search_settings_modal.twig',
                $options
            );
            $this->registerCompanionTemplate(
                $options,
                'keyboard_shortcuts_modal',
                'layouts/_keyboard_shortcuts_modal.twig',
                $options
            );
        }

        $basePath = rtrim((string) ($options['base_path'] ?? ($isShop ? '/shop' : '')), '/');
        $placeholder = trim((string) ($options['placeholder'] ?? ''))
            ?: $this->translate('search_placeholder', 'Search store...', 'shop');

        $viewData = array_merge($options, [
            'variant'      => $variant,
            'is_shop'      => $isShop,
            'search_label' => $searchLabel,
            'placeholder'  => $placeholder,
            'search_query' => (string) ($options['search_query'] ?? ''),
            'shop_action'  => $basePath . '/search',
            'shop_suggest' => $basePath . '/search/suggest',
        ]);

        $rendered = $this->renderBlockTemplate('blocks/global_search.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        if ($isShop) {
            return $this->renderStorefrontFallback($viewData);
        }

        return $this->renderWorkspaceFallback($options, $searchLabel);
    }

    /** @param array<string, mixed> $options */
    private function renderWorkspaceFallback(array $options, string $searchLabel): string
    {
        $isWcag = $this->isWcag($options);
        $labelEsc = $this->esc($searchLabel);
        $mobileBtnCls = $isWcag
            ? 'btn btn-ghost-dark border-0 rounded-1 d-sm-none px-2 py-1'
            : 'btn btn-icon btn-ghost-secondary rounded-circle d-sm-none';

        $mobileBtn = sprintf(
            '<button class="%s" type="button" id="btn-topbar-mobile-search" '
            . 'data-bs-toggle="modal" data-bs-target="#global-search-modal" title="%s" aria-label="%s">'
            . '<i class="bi bi-search fs-3 text-body" aria-hidden="true"></i></button>',
            $mobileBtnCls,
            $labelEsc,
            $labelEsc
        );

        $headerPartial = $this->renderBlockTemplate('layouts/partials/_header_search.twig', $options);
        if ($headerPartial !== null) {
            return $mobileBtn . ($isWcag
                ? '<div class="d-none d-sm-flex flex-grow-1 w-100">' . $headerPartial . '</div>'
                : $headerPartial);
        }

        return $mobileBtn . sprintf(
            '<search class="topbar-search d-none d-sm-flex position-relative align-items-center" '
            . 'id="topbar-search-box" aria-label="%s">'
            . '<input type="search" class="topbar-search__input form-control form-control-sm" '
            . 'id="topbar-global-search" placeholder="%s" aria-label="%s" autocomplete="off"></search>',
            $labelEsc,
            $labelEsc,
            $labelEsc
        );
    }

    /** @param array<string, mixed> $d */
    private function renderStorefrontFallback(array $d): string
    {
        $phEsc = $this->esc((string) $d['placeholder']);
        $lblEsc = $this->esc((string) $d['search_label']);

        return sprintf(
            '<form class="d-flex my-2 my-lg-0 position-relative shop-search-box" '
            . 'action="%s" method="GET" role="search">'
            . '<div class="shop-search-wrap">'
            . '<input type="search" name="q" class="shop-search-input" autocomplete="off" '
            . 'hx-get="%s" hx-trigger="input changed delay:220ms, search" '
            . 'hx-target="#shop-search-suggestions" hx-swap="innerHTML" '
            . 'placeholder="%s" value="%s" aria-label="%s">'
            . '<kbd class="shop-kbd-hint me-1" aria-hidden="true">/</kbd>'
            . '<button class="shop-search-btn" type="submit" title="%s" aria-label="%s">'
            . '<i class="bi bi-search" aria-hidden="true"></i></button></div>'
            . '<div id="shop-search-suggestions" class="shop-search-dropdown" '
            . 'role="region" aria-live="polite"></div></form>',
            $this->esc((string) $d['shop_action']),
            $this->esc((string) $d['shop_suggest']),
            $phEsc,
            $this->esc((string) $d['search_query']),
            $phEsc,
            $lblEsc,
            $lblEsc
        );
    }
}
