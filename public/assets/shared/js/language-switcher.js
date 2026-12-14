/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file language-switcher.js
 * @description Language modal selector, live search filter, and async locale switcher.
 */
(function () {
    /**
     * Initializes language switcher modal events.
     *
     * @returns {void}
     */
    function initLanguageSwitcher() {
        const searchInput = document.getElementById('languageSearchInput');
        const languageList = document.getElementById('languageModalList');

        if (searchInput && languageList) {
            searchInput.addEventListener('input', function () {
                const term = searchInput.value.toLowerCase().trim();
                const items = languageList.querySelectorAll('.language-option-item');

                items.forEach(function (item) {
                    const text = (item.textContent || '').toLowerCase();
                    item.style.display = text.includes(term) ? '' : 'none';
                });
            });
        }

        document.addEventListener('click', function (event) {
            const btn = event.target.closest('[data-switch-locale]');
            if (!btn) {
                return;
            }

            event.preventDefault();
            const targetLocale = btn.dataset.switchLocale;
            if (targetLocale) {
                switchLocale(targetLocale, btn);
            }
        });
    }

    /**
     * Sends API request to update active locale and reloads page.
     *
     * @param {string} locale Language code to activate.
     * @param {HTMLElement} triggerBtn Trigger element.
     * @returns {Promise<void>}
     */
    async function switchLocale(locale, triggerBtn) {
        triggerBtn.setAttribute('aria-busy', 'true');
        triggerBtn.classList.add('disabled');

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const rawTier = document.documentElement?.getAttribute('data-tier') || '';
            const tierSeg = /^[a-z][a-z0-9_-]{1,23}$/.test(rawTier) ? ('/' + rawTier) : '';
            const pathname = globalThis.location?.pathname || '';
            const isGuestAuthScreen = document.querySelector('.auth-login-layout') !== null
                || /^\/(?:[a-z][a-z0-9_-]{1,23}\/)?(?:login|mfa|forgot-password|reset-password)(?:\/|$)/.test(
                    pathname
                );
            const endpoint = isGuestAuthScreen
                ? (`/api/v1${tierSeg}/guest/ui/preferences`)
                : (`/api/v1${tierSeg}/user/locale`);
            const response = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ locale: locale })
            });

            if (response.ok) {
                globalThis.location.reload();
            } else {
                console.error('Failed to update locale:', await response.text());
                triggerBtn.classList.remove('disabled');
                triggerBtn.removeAttribute('aria-busy');
            }
        } catch (error) {
            console.error('Language switch error:', error);
            triggerBtn.classList.remove('disabled');
            triggerBtn.removeAttribute('aria-busy');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initLanguageSwitcher);
    } else {
        initLanguageSwitcher();
    }
})();
