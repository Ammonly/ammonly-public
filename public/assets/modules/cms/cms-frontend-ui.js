/**
 * @file public/assets/modules/cms/cms-frontend-ui.js
 * @description Accessible WAI-ARIA tab keyboard navigation, gallery thumbnail switcher,
 *   and progressive disclosure toggles for CMS & E-Commerce templates (Zero Inline Script).
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    'use strict';

    /**
     * Activates a WAI-ARIA tab button and synchronizes associated `[role="tabpanel"]` states.
     *
     * @param {HTMLElement} tablist
     * @param {HTMLButtonElement} targetTab
     * @param {boolean} moveFocus
     */
    function activateTab(tablist, targetTab, moveFocus) {
        const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
        for (const tab of tabs) {
            const isSelected = tab === targetTab;
            tab.classList.toggle('active', isSelected);
            tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tab.setAttribute('tabindex', isSelected ? '0' : '-1');

            const controlsId = tab.getAttribute('aria-controls')
                || (tab.dataset.bsTarget ? tab.dataset.bsTarget.replace(/^#/, '') : '');
            const pane = controlsId ? document.getElementById(controlsId) : null;
            if (pane) {
                pane.classList.toggle('show', isSelected);
                pane.classList.toggle('active', isSelected);
                pane.hidden = !isSelected;
            }
        }
        if (moveFocus) {
            targetTab.focus();
        }
    }

    function resolveNextTabIndex(key, idx, total) {
        if (key === 'ArrowRight') {
            return (idx + 1) % total;
        }
        if (key === 'ArrowLeft') {
            return (idx - 1 + total) % total;
        }
        if (key === 'Home') {
            return 0;
        }
        if (key === 'End') {
            return total - 1;
        }
        return -1;
    }

    function handleTablistClick(tablist, evt) {
        const btn = evt.target instanceof Element ? evt.target.closest('[role="tab"]') : null;
        if (btn instanceof HTMLButtonElement && tablist.contains(btn)) {
            evt.preventDefault();
            activateTab(tablist, btn, false);
        }
    }

    function handleTablistKeydown(tablist, evt) {
        const current = evt.target instanceof Element ? evt.target.closest('[role="tab"]') : null;
        if (!(current instanceof HTMLButtonElement) || !tablist.contains(current)) {
            return;
        }
        const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
        const idx = tabs.indexOf(current);
        if (idx === -1 || tabs.length === 0) {
            return;
        }

        const nextIdx = resolveNextTabIndex(evt.key, idx, tabs.length);
        if (nextIdx !== -1 && tabs[nextIdx] instanceof HTMLButtonElement) {
            evt.preventDefault();
            activateTab(tablist, tabs[nextIdx], true);
        }
    }

    /**
     * Initializes WAI-ARIA keyboard (`ArrowLeft`, `ArrowRight`, `Home`, `End`) and click handlers
     * on `[role="tablist"]` containers across storefront product and category views.
     *
     * @param {ParentNode} root
     */
    function initAccessibleTabs(root) {
        const tablists = root.querySelectorAll('[role="tablist"]');
        for (const tablist of tablists) {
            if (tablist.dataset.shopAriaBound === '1') {
                continue;
            }
            tablist.dataset.shopAriaBound = '1';
            tablist.addEventListener('click', (evt) => handleTablistClick(tablist, evt));
            tablist.addEventListener('keydown', (evt) => handleTablistKeydown(tablist, evt));
        }
    }

    /**
     * Initializes declarative `[data-shop-gallery-thumb]` image preview switching.
     *
     * @param {ParentNode} root
     */
    function initGallerySwitchers(root) {
        const thumbs = root.querySelectorAll('[data-shop-gallery-thumb]');
        for (const thumb of thumbs) {
            if (thumb.dataset.shopThumbBound === '1') {
                continue;
            }
            thumb.dataset.shopThumbBound = '1';
            thumb.addEventListener('click', function () {
                const targetId = thumb.dataset.shopGalleryTarget || 'pdp-main-image';
                const mainImg = document.getElementById(targetId);
                const fullSrc = thumb.dataset.shopGalleryThumb || '';
                if (mainImg instanceof HTMLImageElement && fullSrc !== '') {
                    mainImg.src = fullSrc;
                }
            });
        }
    }

    function shouldUseHistoryBack(anchor, evt) {
        if (evt.defaultPrevented || evt.button !== 0 || evt.ctrlKey || evt.metaKey || evt.shiftKey || evt.altKey) {
            return false;
        }
        const rawRef = typeof document.referrer === 'string' ? document.referrer.trim() : '';
        const rawHref = anchor.getAttribute('href') || '';
        if (rawRef === '' || rawHref === '' || (globalThis.history?.length || 0) <= 1) {
            return false;
        }
        try {
            const baseOrigin = globalThis.location?.origin || 'http://localhost';
            const refUrl = new URL(rawRef, baseOrigin);
            const targetUrl = new URL(rawHref, baseOrigin);
            return refUrl.origin === baseOrigin && refUrl.pathname === targetUrl.pathname;
        } catch {
            return false;
        }
    }

    function initContextualBackLinks(root) {
        const backLinks = root.querySelectorAll('a[data-cms-back="1"]');
        for (const link of backLinks) {
            if (link.dataset.cmsBackBound === '1') {
                continue;
            }
            link.dataset.cmsBackBound = '1';
            link.addEventListener('click', function (evt) {
                if (shouldUseHistoryBack(link, evt)) {
                    evt.preventDefault();
                    globalThis.history.back();
                }
            });
        }
    }

    function initAccountMobileTabsScroll(root) {
        const tracks = root.querySelectorAll('.shop-account-mobile-tabs__track');
        for (const track of tracks) {
            const activePill = track.querySelector('.shop-account-pill.is-active');
            if (!(activePill instanceof HTMLElement) || track.clientWidth <= 0) {
                continue;
            }
            const targetLeft = activePill.offsetLeft
                - Math.max(0, (track.clientWidth - activePill.offsetWidth) / 2);
            if (targetLeft > 4) {
                track.scrollLeft = Math.round(targetLeft);
            }
        }
    }

    function initStorefrontUi(root) {
        const scope = root instanceof Element || root instanceof Document ? root : document;
        initAccessibleTabs(scope);
        initGallerySwitchers(scope);
        initContextualBackLinks(scope);
        initAccountMobileTabsScroll(scope);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initStorefrontUi(document);
        });
    } else {
        initStorefrontUi(document);
    }

    document.addEventListener('htmx:afterSwap', function (evt) {
        initStorefrontUi(evt.target || document);
    });

    globalThis.AmmonlyShopStorefrontUi = { initStorefrontUi, initContextualBackLinks, activateTab };
})();
