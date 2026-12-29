/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mobile-app.js
 * @description Core mobile UX coordinator for Ammonly User: navigation, launcher filtering, and gestures.
 * @module AmmonlyMobileApp
 */

(function () {
    const prefixPath = (rawPath) => globalThis.AmmonlyUtils?.prefixPath
        ? globalThis.AmmonlyUtils.prefixPath(rawPath)
        : rawPath;

    function initBackNavigation() {
        const backBtn = document.getElementById('btn-mobile-nav-back');
        if (!backBtn) {
            return;
        }

        const dashboardUrl = prefixPath('/dashboard');
        const rootUrl = prefixPath('/') || '/';
        const isDashboard = globalThis.location.pathname === '/'
            || globalThis.location.pathname === rootUrl
            || globalThis.location.pathname === dashboardUrl;
        if (isDashboard) {
            backBtn.classList.add('d-none');
            return;
        }

        backBtn.addEventListener('click', (event) => {
            event.preventDefault();
            if (globalThis.history.length > 1) {
                globalThis.history.back();
            } else {
                globalThis.AmmonlySafeRedirector?.safeRedirect(dashboardUrl, dashboardUrl);
            }
        });
    }

    function initActiveNavHighlight() {
        const currentPath = globalThis.location.pathname;
        const navItems = document.querySelectorAll('.mobile-bottom-nav .mobile-nav-item[data-nav-route]');

        for (const item of navItems) {
            const route = item.getAttribute('data-nav-route');
            if (route && (currentPath === route || (route !== '/dashboard' && currentPath.startsWith(route)))) {
                item.classList.add('active');
                item.setAttribute('aria-current', 'page');
            } else {
                item.classList.remove('active');
                item.removeAttribute('aria-current');
            }
        }
    }

    function filterMobileModuleGroup(group, query) {
        const cards = group.querySelectorAll('.mobile-module-card');
        let visibleCount = 0;

        for (const card of cards) {
            const matches = query === '' || card.textContent.toLowerCase().includes(query);
            card.style.display = matches ? '' : 'none';
            card.setAttribute('aria-hidden', matches ? 'false' : 'true');
            if (matches) {
                visibleCount += 1;
            }
        }

        const hasVisible = visibleCount > 0;
        group.style.display = hasVisible ? '' : 'none';
        group.setAttribute('aria-hidden', hasVisible ? 'false' : 'true');
    }

    function initModuleSearchFilter() {
        const filterInput = document.getElementById('mobile-module-filter-input');
        if (!filterInput) {
            return;
        }

        filterInput.addEventListener('input', () => {
            const query = filterInput.value.trim().toLowerCase();
            for (const group of document.querySelectorAll('.mobile-module-group')) {
                filterMobileModuleGroup(group, query);
            }
        });
    }

    function initThemeToggle() {
        const themeBtn = document.getElementById('btn-mobile-toggle-theme');
        if (!themeBtn) {
            return;
        }

        themeBtn.addEventListener('click', () => {
            const root = document.documentElement;
            const currentTheme = root.getAttribute('data-bs-theme') || 'light';
            const nextTheme = (currentTheme === 'dark') ? 'light' : 'dark';

            if (globalThis.AmmonlyTheme?.applyThemeMode) {
                globalThis.AmmonlyTheme.applyThemeMode(nextTheme);
            } else {
                root.setAttribute('data-bs-theme', nextTheme);
            }
        });
    }

    function initDrawerModalTransitions() {
        const drawerEl = document.getElementById('offcanvas-mobile-drawer');
        if (!drawerEl) {
            return;
        }

        drawerEl.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-bs-toggle="modal"][data-bs-target]');
            if (!btn) {
                return;
            }

            const targetSelector = btn.getAttribute('data-bs-target');
            if (!targetSelector) {
                return;
            }

            const targetModal = document.querySelector(targetSelector);
            if (!targetModal) {
                return;
            }

            const offcanvasInst = globalThis.bootstrap?.Offcanvas?.getInstance(drawerEl);
            if (!offcanvasInst) {
                return;
            }

            e.preventDefault();
            e.stopPropagation();

            const onHidden = () => {
                drawerEl.removeEventListener('hidden.bs.offcanvas', onHidden);
                const modalInst = globalThis.bootstrap?.Modal?.getOrCreateInstance(targetModal);
                modalInst?.show();
            };

            drawerEl.addEventListener('hidden.bs.offcanvas', onHidden);
            offcanvasInst.hide();
        });
    }

    function initAccessibleStateSync() {
        const quickAddModal = document.getElementById('modal-mobile-quick-create');
        const quickAddBtn = document.getElementById('mobile-nav-quick-add');
        if (quickAddModal && quickAddBtn) {
            quickAddModal.addEventListener('show.bs.modal', () => quickAddBtn.setAttribute('aria-expanded', 'true'));
            quickAddModal.addEventListener('hidden.bs.modal', () => quickAddBtn.setAttribute('aria-expanded', 'false'));
        }

        const drawerEl = document.getElementById('offcanvas-mobile-drawer');
        const moreBtn = document.getElementById('mobile-nav-more');
        if (drawerEl && moreBtn) {
            drawerEl.addEventListener('show.bs.offcanvas', () => moreBtn.setAttribute('aria-expanded', 'true'));
            drawerEl.addEventListener('hidden.bs.offcanvas', () => moreBtn.setAttribute('aria-expanded', 'false'));
        }
    }

    function bootstrapMobileApp() {
        initBackNavigation();
        initActiveNavHighlight();
        initModuleSearchFilter();
        initThemeToggle();
        initDrawerModalTransitions();
        initAccessibleStateSync();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootstrapMobileApp);
    } else {
        bootstrapMobileApp();
    }
})();
