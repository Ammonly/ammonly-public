/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file toast.js
 * @description Central Toast Notification Service for asynchronous alerts and operation feedback.
 * @module Shared/Toast
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const KNOWN_TYPES = new Set(['success', 'danger', 'warning', 'info', 'error']);

    /**
     * Resolves toast parameters regardless of whether caller passed (type, message, title)
     * or (message, type, title) or just (message).
     *
     * @param {string} arg1 First argument (type or message).
     * @param {string} arg2 Second argument (message or type).
     * @param {string} arg3 Third argument (title).
     * @returns {{type: string, message: string, title: string}}
     */
    function coerceToastText(val) {
        if (typeof val === 'string') return val;
        if (val && typeof val === 'object') {
            if (typeof val.message === 'string' && val.message !== '') return val.message;
            if (val.error && typeof val.error === 'object' && typeof val.error.message === 'string') {
                return val.error.message;
            }
            if (typeof val.error === 'string') return val.error;
            return '';
        }
        return String(val ?? '');
    }

    function normalizeToastArgs(arg1, arg2, arg3) {
        const str1 = coerceToastText(arg1);
        const str2 = coerceToastText(arg2);
        const str3 = coerceToastText(arg3);

        let type;
        let message = '';
        let title = '';

        if (KNOWN_TYPES.has(str1.toLowerCase())) {
            type = str1.toLowerCase() === 'error' ? 'danger' : str1.toLowerCase();
            message = str2;
            title = str3;
        } else if (KNOWN_TYPES.has(str2.toLowerCase())) {
            type = str2.toLowerCase() === 'error' ? 'danger' : str2.toLowerCase();
            message = str1;
            title = str3;
        } else {
            message = str1 || str2;
            type = 'info';
            title = str3;
        }

        return { type, message, title };
    }

    function ensureToastContainer() {
        let container = document.getElementById('global-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'global-toast-container';
            container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
            if (container.style) container.style.zIndex = '1090';
            container.setAttribute('aria-live', 'polite');
            container.setAttribute('aria-atomic', 'true');
            document.body.appendChild(container);
        } else if (container.style) {
            container.style.zIndex = '1090';
        }
        return container;
    }

    /**
     * Displays a clean Bootstrap 5 toast notification at bottom-right.
     *
     * @param {string} arg1 Visual style or message.
     * @param {string} arg2 Message or visual style.
     * @param {string} arg3 Optional title text.
     * @returns {void}
     */
    function showToastNotification(arg1 = 'success', arg2 = '', arg3 = '') {
        const { type, message, title } = normalizeToastArgs(arg1, arg2, arg3);
        if (!message) {
            return;
        }
        if (document.getElementById('store-toast-container')
            && typeof globalThis.showToastNotification === 'function'
            && globalThis.showToastNotification !== showToastNotification) {
            globalThis.showToastNotification(type, message, title);
            return;
        }

        const container = ensureToastContainer();

        const iconMap = {
            success: 'bi-check-circle-fill',
            danger: 'bi-exclamation-triangle-fill',
            warning: 'bi-exclamation-circle-fill',
            info: 'bi-info-circle-fill',
        };
        const iconClass = iconMap[type] || 'bi-info-circle-fill';

        const bgMap = {
            success: 'bg-success text-white',
            danger: 'bg-danger text-white',
            warning: 'bg-warning text-dark',
            info: 'bg-info text-dark',
        };
        const bgClass = bgMap[type] || 'bg-info text-dark';
        const closeBtnClass = (type === 'warning' || type === 'info') ? 'btn-close' : 'btn-close btn-close-white';
        const defaultTitleMap = {
            success: __t("Success"),
            danger: __t("Error"),
            warning: __t("Warning"),
            info: __t("Information"),
        };
        const displayTitle = title || defaultTitleMap[type] || __t("Notification");

        const toastEl = document.createElement('div');
        toastEl.className = `toast align-items-center ${bgClass} border-0 shadow-lg mb-2`;
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'assertive');
        toastEl.setAttribute('aria-atomic', 'true');

        const wrapper = document.createElement('div');
        wrapper.className = 'd-flex p-1';

        const body = document.createElement('div');
        body.className = 'toast-body d-flex align-items-center gap-2 py-2 px-3';

        const icon = document.createElement('i');
        icon.className = `bi ${iconClass} fs-4 flex-shrink-0`;
        icon.setAttribute('aria-hidden', 'true');

        const textContainer = document.createElement('div');

        const titleDiv = document.createElement('div');
        titleDiv.className = 'fw-semibold small';
        titleDiv.textContent = displayTitle;

        const msgDiv = document.createElement('div');
        msgDiv.className = 'small opacity-90';
        msgDiv.textContent = message;

        textContainer.appendChild(titleDiv);
        textContainer.appendChild(msgDiv);

        body.appendChild(icon);
        body.appendChild(textContainer);

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = `${closeBtnClass} me-2 m-auto`;
        if (closeBtn.dataset) closeBtn.dataset.bsDismiss = 'toast';
        const closeLabel = __t('Close');
        closeBtn.setAttribute('title', closeLabel);
        closeBtn.setAttribute('aria-label', closeLabel);

        wrapper.appendChild(body);
        wrapper.appendChild(closeBtn);
        toastEl.appendChild(wrapper);

        container.appendChild(toastEl);

        if (globalThis.bootstrap?.Toast) {
            const toast = new globalThis.bootstrap.Toast(toastEl, { delay: 5000, autohide: true });
            toast.show();
            toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
        } else {
            toastEl.classList.add('show');
            setTimeout(() => {
                toastEl.classList.remove('show');
                setTimeout(() => toastEl.remove(), 250);
            }, 5000);
        }
    }

    /**
     * Scans for [data-auto-toast] elements and triggers toast notifications.
     *
     * @param {ParentNode} [root=document] Root element to query.
     */
    function processAutoToasts(root = document) {
        if (!root || typeof root.querySelectorAll !== 'function') {
            return;
        }
        const elements = root.querySelectorAll('[data-auto-toast]');
        elements.forEach((el) => {
            const type = el.dataset.autoToast || 'success';
            const msg = el.dataset.toastMsg || el.textContent.trim();
            const title = el.dataset.toastTitle || '';
            if (msg) {
                showToastNotification(type, msg, title);
            }
            el.remove();
        });
    }

    function safeReadBannerFlag(storage, key) {
        try {
            return storage?.getItem(key) === '1';
        } catch (err) {
            globalThis.console?.debug?.('[toast] banner storage read skipped', err);
            return false;
        }
    }

    function safeWriteBannerFlag(storage, key) {
        try {
            storage?.setItem(key, '1');
        } catch (err) {
            globalThis.console?.debug?.('[toast] banner storage write skipped', err);
        }
    }

    /**
     * Binds dismissible top notification banners rendered by NotificationBannerPluginBlock across workspace tiers.
     *
     * @param {Document|Element} [root=document] DOM scope to inspect.
     */
    function initDismissibleBanners(root = document) {
        if (!root || typeof root.querySelectorAll !== 'function') {
            return;
        }
        root.querySelectorAll('[data-announcement-bar]').forEach((bar) => {
            if (bar.dataset?.announcementDismissBound === '1') {
                return;
            }
            if (bar.dataset) {
                bar.dataset.announcementDismissBound = '1';
            }
            const key = `ammonly_bar_dismissed_${bar.dataset?.announcementBar || 'default'}`;
            if (safeReadBannerFlag(globalThis.sessionStorage, key)
                || safeReadBannerFlag(globalThis.localStorage, key)) {
                bar.hidden = true;
                bar.classList?.add('d-none');
                return;
            }
            bar.querySelector?.('[data-announcement-dismiss]')?.addEventListener('click', () => {
                bar.hidden = true;
                bar.classList?.add('d-none');
                safeWriteBannerFlag(globalThis.sessionStorage, key);
                safeWriteBannerFlag(globalThis.localStorage, key);
            });
        });
        globalThis.AmmonlyShopHeaderV2?.bindAnnouncementBars?.(root);
    }

    document.addEventListener('DOMContentLoaded', () => {
        processAutoToasts(document);
        initDismissibleBanners(document);
    });

    document.addEventListener('htmx:afterSwap', (event) => {
        const target = event.detail?.target || document;
        processAutoToasts(target);
        initDismissibleBanners(target);
    });

    document.addEventListener('htmx:load', (event) => {
        const elt = event.detail?.elt || document;
        processAutoToasts(elt);
        initDismissibleBanners(elt);
    });

    document.addEventListener('showToast', (event) => {
        if (document.getElementById('store-toast-container')
            && typeof globalThis.showToastNotification === 'function'
            && globalThis.showToastNotification !== showToastNotification) {
            return;
        }
        const detail = event.detail || {};
        if (typeof detail === 'string') {
            showToastNotification('success', detail);
            return;
        }
        const type = detail.type || 'success';
        const msg = detail.message || detail.msg || detail.value || '';
        const title = detail.title || '';
        if (msg) {
            showToastNotification(type, msg, title);
        }
    });

    const AmmToast = {
        success: (msg, title) => showToastNotification('success', msg, title),
        danger: (msg, title) => showToastNotification('danger', msg, title),
        error: (msg, title) => showToastNotification('danger', msg, title),
        warning: (msg, title) => showToastNotification('warning', msg, title),
        info: (msg, title) => showToastNotification('info', msg, title),
        show: showToastNotification,
    };

    globalThis.AmmToast = AmmToast;
    globalThis.AmmonlyToast = AmmToast;
    globalThis.showToast = showToastNotification;
    globalThis.showToastNotification = showToastNotification;
    globalThis.processAutoToasts = processAutoToasts;
})();

