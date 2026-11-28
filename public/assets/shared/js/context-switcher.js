/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file context-switcher.js
 * @description Handles client instance context switching between local admin and remote clients in a modal.
 */

(function () {
    function resetTriggerButton(triggerBtn) {
        if (triggerBtn) {
            triggerBtn.classList.remove('disabled');
            triggerBtn.removeAttribute('aria-busy');
        }
    }

    function handleContextRedirect() {
        const currentUrl = new URL(globalThis.location.href);
        const hadContextParam = currentUrl.searchParams.has('context');
        currentUrl.searchParams.delete('context');
        if (hadContextParam) {
            globalThis.AmmonlySafeRedirector?.safeRedirect(currentUrl.toString(), '/');
            return;
        }
        globalThis.location.reload();
    }

    /**
     * Sends API request to switch active instance context and reloads the page on success.
     *
     * @param {number|string} instanceId 0 for local console, >0 for remote instance.
     * @param {HTMLElement|null} triggerBtn Optional trigger button element.
     * @returns {Promise<void>}
     */
    async function switchInstanceContext(instanceId, triggerBtn = null) {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const parsedId = Number.parseInt(String(instanceId), 10);

        if (triggerBtn) {
            triggerBtn.classList.add('disabled');
            triggerBtn.setAttribute('aria-busy', 'true');
        }

        try {
            const endpoint = typeof globalThis.AmmonlyUtils?.prefixPath === 'function'
                ? globalThis.AmmonlyUtils.prefixPath('/api/v1/system/context/switch')
                : '/api/v1/system/context/switch';
            const res = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({ instance_id: Number.isNaN(parsedId) ? 0 : parsedId }),
            });

            if (res.ok) {
                handleContextRedirect();
                return;
            }
            console.error('Failed to switch instance context. HTTP status:', res.status);
            resetTriggerButton(triggerBtn);
        } catch (err) {
            console.error('Error switching instance context:', err);
            resetTriggerButton(triggerBtn);
        }
    }

    /**
     * Initializes context switcher modal events (search and item click).
     */
    function initContextSwitcher() {
        const searchInput = document.getElementById('contextSearchInput');
        const contextList = document.getElementById('contextModalList');

        if (searchInput && contextList) {
            searchInput.addEventListener('input', () => {
                const term = searchInput.value.toLowerCase().trim();
                const items = contextList.querySelectorAll('.context-option-item');

                items.forEach((item) => {
                    const text = (item.textContent || '').toLowerCase();
                    item.style.display = text.includes(term) ? '' : 'none';
                });
            });
        }

        document.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-switch-instance]');
            if (!btn) {
                return;
            }

            event.preventDefault();
            const targetInstance = btn.dataset.switchInstance;
            if (targetInstance !== undefined) {
                switchInstanceContext(targetInstance, btn);
            }
        });
    }

    globalThis.switchInstanceContext = switchInstanceContext;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initContextSwitcher);
    } else {
        initContextSwitcher();
    }
})();
