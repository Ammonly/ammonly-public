/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** @file CSRF, HTMX History Cache Lockdown & Logout Storage Hygiene Handler. */

(function () {
    const AUTH_STORAGE_PURGE_KEYS = ['htmx-history-cache', 'ammonly_mail_last_unseen', 'ammonly_mail_mailbox_counts'];
    const getMetaToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    globalThis.getCsrfToken = getMetaToken;

    const updateAllTokens = function (newToken) {
        if (!newToken || typeof newToken !== 'string') return;
        if (typeof globalThis.AmmonlyApiClient?.updateCsrfToken === 'function') {
            globalThis.AmmonlyApiClient.updateCsrfToken(newToken);
            return;
        }
        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', newToken);
        const sel = 'input[name="_csrf"], input[name="csrf_token"]';
        document.querySelectorAll(sel).forEach((i) => { i.value = newToken; });
    };
    globalThis.AmmonlyCsrf = { updateToken: updateAllTokens, getToken: getMetaToken };

    if (
        typeof document !== 'undefined'
        && typeof document.startViewTransition === 'function'
        && !document.startViewTransition.__ammonlySafeWrapped
    ) {
        const nativeStartVt = document.startViewTransition.bind(document);
        const noop = () => null;
        const guardVt = function (tr) {
            if (!tr) return tr;
            ['ready', 'finished', 'updateCallbackDone'].forEach((p) => { tr[p]?.catch?.(noop); });
            return tr;
        };
        const safeStartVt = (cb) => guardVt(nativeStartVt(cb));
        safeStartVt.__ammonlySafeWrapped = true;
        document.startViewTransition = safeStartVt;
        if (typeof globalThis.addEventListener === 'function') {
            ['pageswap', 'pagereveal'].forEach((evtName) => {
                globalThis.addEventListener(evtName, (evt) => {
                    if (evt?.viewTransition) guardVt(evt.viewTransition);
                });
            });
        }
    }

    const prefersReducedMotion = function () {
        if (typeof globalThis.matchMedia !== 'function') return false;
        return Boolean(globalThis.matchMedia('(prefers-reduced-motion: reduce)')?.matches);
    };

    const removeStorageItemSafely = function (storage, key) {
        try { storage?.removeItem?.(key); } catch (err) { globalThis.AmmonlyDebug?.(err); }
    };

    const clearClientAuthStorage = function () {
        AUTH_STORAGE_PURGE_KEYS.forEach((key) => {
            removeStorageItemSafely(globalThis.localStorage, key);
            removeStorageItemSafely(globalThis.sessionStorage, key);
        });
        try { globalThis.sessionStorage?.clear?.(); } catch (err) { globalThis.AmmonlyDebug?.(err); }
    };

    const isSameOriginFormAction = function (rawAction) {
        const trimmed = String(rawAction ?? '').trim();
        if (trimmed === '') return true;
        const lower = trimmed.toLowerCase();
        const isRelPath = lower.startsWith('/') && !lower.startsWith('//') && !lower.startsWith('/\\');
        if (/[\u0000-\u001F\u007F\\]/.test(trimmed)) return false;
        if (isRelPath) return true;
        const origin = globalThis.location?.origin;
        try {
            return Boolean(
                origin
                && (lower.startsWith('https:') || lower.startsWith('http:'))
                && new URL(trimmed, origin).origin === origin
            );
        } catch {
            return false;
        }
    };

    const syncHtmxViewTransitions = function () {
        if (!globalThis.htmx || !globalThis.htmx.config) return;
        const enabled = !prefersReducedMotion();
        globalThis.htmx.config.globalViewTransitions = enabled;
        globalThis.htmx.config.transitions = enabled;
        globalThis.htmx.config.historyCacheSize = 0;
        removeStorageItemSafely(globalThis.localStorage, 'htmx-history-cache');
        removeStorageItemSafely(globalThis.sessionStorage, 'htmx-history-cache');
    };

    syncHtmxViewTransitions();
    if (typeof globalThis.matchMedia === 'function') {
        const motionQuery = globalThis.matchMedia('(prefers-reduced-motion: reduce)');
        if (motionQuery && typeof motionQuery.addEventListener === 'function') {
            motionQuery.addEventListener('change', syncHtmxViewTransitions);
        }
    }

    const onHtmxEvent = function (target, v2Event, v4Event, handler) {
        if (!target || typeof target.addEventListener !== 'function') return;
        target.addEventListener(v2Event, handler);
        if (v4Event && v4Event !== v2Event) target.addEventListener(v4Event, handler);
    };

    globalThis.AmmonlyHtmxBridge = {
        onHtmxEvent: onHtmxEvent,
        syncHtmxViewTransitions: syncHtmxViewTransitions,
        clearClientAuthStorage: clearClientAuthStorage,
    };

    const parseJsonHtmxError = function (responseText, fallbackMsg, errorId) {
        try {
            const parsed = JSON.parse(responseText);
            const rawMsg = parsed?.message || parsed?.error?.message
                || (typeof parsed?.error === 'string' ? parsed.error : '');
            if (typeof rawMsg === 'string' && rawMsg.trim() !== '' && !rawMsg.trim().startsWith('<')) {
                return { message: rawMsg.trim().slice(0, 200), errorId: errorId || String(parsed?.error_id || '') };
            }
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
        return { message: fallbackMsg, errorId };
    };

    const extractHtmxErrorDetails = function (status, responseText) {
        const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
        const errorId = (/Error ID[:\s]+([a-f0-9]{8,24})/i.exec(responseText) || [])[1] || '';
        const statusFallbacks = {
            401: __t('Your session has expired. Please log in again.'),
            403: __t('Access denied. You do not have permission to perform this action.'),
            404: __t('The requested resource was not found.'),
            405: __t('This action is not allowed.'),
            409: __t('Conflict detected. Please refresh and try again.'),
            429: __t('Too many requests. Please wait a moment and try again.'),
        };
        const fallbackMsg = status >= 500
            ? __t('An error occurred while loading this section.')
            : (statusFallbacks[status] || __t('Request could not be completed.'));
        if (!responseText || responseText.startsWith('<')) return { message: fallbackMsg, errorId };
        if (responseText.startsWith('{') || responseText.startsWith('[')) {
            return parseJsonHtmxError(responseText, fallbackMsg, errorId);
        }
        return { message: responseText.slice(0, 200), errorId };
    };

    const isHandledStepUp403 = function (xhr, responseText) {
        const stepUpHandler = globalThis.AmmonlyMfaStepUpModal?.handleStepUpFromHtmx;
        if (typeof stepUpHandler !== 'function') return false;
        const hxTrigger = String(xhr.getResponseHeader?.('HX-Trigger') || '');
        return Boolean(stepUpHandler(xhr.status, hxTrigger, responseText));
    };

    const renderSafeHtmxErrorAlert = function (target, message, errorId) {
        if (!target) return;
        const fullText = errorId ? `${message} (Error ID: ${errorId})` : message;
        if (typeof document === 'undefined' || typeof document.createElement !== 'function') {
            target.textContent = fullText;
            return;
        }
        const alertEl = document.createElement('div');
        alertEl.className = 'alert alert-danger d-flex align-items-center gap-2 my-2';
        alertEl.setAttribute('role', 'alert');
        const iconEl = document.createElement('i');
        iconEl.className = 'bi bi-exclamation-triangle-fill flex-shrink-0';
        iconEl.setAttribute('aria-hidden', 'true');
        const textWrap = document.createElement('span');
        textWrap.className = 'small';
        textWrap.textContent = fullText;
        alertEl.appendChild(iconEl);
        alertEl.appendChild(textWrap);
        if (typeof target.replaceChildren === 'function') target.replaceChildren(alertEl);
        else { target.textContent = ''; target.appendChild?.(alertEl); }
    };

    const handleHtmxResponseError = function (event) {
        const detail = event?.detail;
        const xhr = detail?.xhr;
        if (!xhr) return;
        const status = xhr.status;
        if (status === 401) globalThis.AmmonlyUtils?.markSessionExpired?.();
        const responseText = (xhr.responseText || '').trim();
        const isForm422 = status === 422 && (responseText.startsWith('<') || responseText.startsWith('{'));
        if (status < 400 || detail.shouldSwap || isForm422) return;
        if (status === 403 && isHandledStepUp403(xhr, responseText)) return;
        const { message, errorId } = extractHtmxErrorDetails(status, responseText);
        if (detail.target && status !== 403 && status !== 401 && responseText !== '') {
            renderSafeHtmxErrorAlert(detail.target, message, errorId);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(errorId ? `${message} (Error ID: ${errorId})` : message, 'danger');
        } else if (detail.target) {
            renderSafeHtmxErrorAlert(detail.target, message, errorId);
        }
    };

    const extractResponseCsrfToken = (detail) =>
        detail?.xhr?.getResponseHeader?.('X-CSRF-Token') || detail?.response?.headers?.get?.('X-CSRF-Token') || null;

    const submitFormWithoutClobbering = function (form) {
        if (typeof globalThis.HTMLFormElement === 'function'
            && typeof globalThis.HTMLFormElement.prototype?.submit === 'function') {
            globalThis.HTMLFormElement.prototype.submit.call(form);
        } else if (typeof form.submit === 'function') {
            form.submit();
        }
    };

    const toggleEncryptedInputVisibility = function (toggleEyeBtn) {
        const targetId = toggleEyeBtn.getAttribute('data-target');
        const input = targetId ? document.getElementById(targetId) : null;
        if (input?.tagName !== 'INPUT' || (input.type !== 'password' && input.type !== 'text')) return;
        const isPwd = input.type === 'password';
        input.type = isPwd ? 'text' : 'password';
        const icon = toggleEyeBtn.querySelector('i');
        if (icon) {
            icon.classList.toggle('bi-eye', !isPwd);
            icon.classList.toggle('bi-eye-slash', isPwd);
        }
    };

    const confirmAndResubmitForm = function (form, btn) {
        const askConfirm = globalThis.AmmonlyModal?.confirm || globalThis.AmmonlyUtils?.confirm;
        Promise.resolve(askConfirm ? askConfirm(btn.dataset.confirm) : true).then(function (ok) {
            if (!ok || !form) return;
            form.dataset.ammonlyConfirmedOnce = '1';
            try {
                if (typeof form.requestSubmit === 'function') form.requestSubmit(btn);
                else submitFormWithoutClobbering(form);
            } finally {
                delete form.dataset.ammonlyConfirmedOnce;
            }
        });
    };

    const isPreventedSubmitForm = (form) => Boolean(
        form && (form.matches('[data-prevent-submit="true"]')
            || form.id === 'form-picklist-val-edit'
            || (typeof form.id === 'string' && form.id.startsWith('form-bulk-edit')))
    );

    const initHtmxCsrfHandlers = function () {
        onHtmxEvent(document.body, 'htmx:configRequest', 'htmx:config:request', function (event) {
            if (!event.detail || !event.detail.headers) return;
            if (typeof event.detail.path === 'string' && /^\/(?:htmx|api\/v1)\//.test(event.detail.path)) {
                const rewrite = globalThis.AmmonlyUtils?.prefixApiPath || globalThis.AmmonlyUtils?.prefixPath;
                if (typeof rewrite === 'function') event.detail.path = rewrite(event.detail.path);
            }
            const token = getMetaToken();
            if (token) event.detail.headers['X-CSRF-Token'] = token;
            const appTier = document.body?.dataset ? document.body.dataset.appTier : '';
            if (appTier && !event.detail.headers['X-App-Tier']) event.detail.headers['X-App-Tier'] = appTier;
        });

        onHtmxEvent(document.body, 'htmx:beforeRequest', 'htmx:before:request', function (event) {
            const elt = event.detail?.elt;
            if (!elt) return;
            const lockBtn = (b) => {
                b.disabled = true;
                b.classList.add('disabled');
                b.setAttribute('data-htmx-locked', 'true');
            };
            if (elt.tagName === 'BUTTON' || (elt.tagName === 'INPUT' && elt.type === 'submit')) {
                lockBtn(elt);
            } else if (elt.tagName === 'FORM') {
                elt.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(lockBtn);
            }
        });

        const unlockHtmxElement = function (event) {
            const elt = event?.detail?.elt;
            if (!elt) return;
            const unlock = (b) => {
                b.disabled = false;
                b.classList.remove('disabled');
                b.removeAttribute('data-htmx-locked');
            };
            if (elt.hasAttribute?.('data-htmx-locked')) unlock(elt);
            else if (elt.tagName === 'FORM') elt.querySelectorAll('[data-htmx-locked="true"]').forEach(unlock);
        };
        onHtmxEvent(document.body, 'htmx:afterRequest', 'htmx:after:request', unlockHtmxElement);
        ['htmx:sendError', 'htmx:sendAbort', 'htmx:timeout'].forEach((evtName) => {
            document.body.addEventListener(evtName, unlockHtmxElement);
        });

        onHtmxEvent(document.body, 'htmx:afterOnLoad', 'htmx:after:swap', function (event) {
            const refreshedToken = extractResponseCsrfToken(event.detail);
            if (refreshedToken) updateAllTokens(refreshedToken);
        });

        onHtmxEvent(document.body, 'htmx:beforeSwap', 'htmx:before:swap', function (event) {
            const detail = event?.detail;
            const body = String(detail?.xhr?.responseText || '').trim();
            if (detail?.xhr?.status === 422 && body.startsWith('<')) {
                detail.shouldSwap = true;
                detail.isError = false;
            }
        });

        onHtmxEvent(document.body, 'htmx:responseError', 'htmx:error', handleHtmxResponseError);

        document.body.addEventListener('triggerConfetti', function (event) {
            if (typeof globalThis.confetti === 'function') {
                const count = (event.detail && event.detail.particleCount) || 80;
                const opts = { particleCount: count, spread: 70, origin: { y: 0.6 }, disableForReducedMotion: true };
                globalThis.confetti(opts);
            }
        });

        document.body.addEventListener('click', function (event) {
            const toggleEyeBtn = event.target?.closest?.('.js-toggle-encrypted-visibility');
            if (toggleEyeBtn) {
                toggleEncryptedInputVisibility(toggleEyeBtn);
                return;
            }
            const dismissBtn = event.target?.closest?.('[data-bs-dismiss="modal"]');
            const container = dismissBtn?.closest?.(
                '#tax-modal-container, #discount-modal-container, #line-items-modal-container'
            );
            if (container) {
                if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(container);
                else container.textContent = '';
            }
        });

        document.body.addEventListener('change', function (event) {
            if (event && event.isTrusted === false) return;
            const autoSubmitInput = event.target?.closest?.('[data-auto-submit="true"], [data-auto-submit="change"]');
            const form = autoSubmitInput?.form;
            if (!form || form.tagName !== 'FORM') return;
            const rawAction = typeof form.getAttribute === 'function' ? (form.getAttribute('action') || '') : '';
            if (isSameOriginFormAction(rawAction)) submitFormWithoutClobbering(form);
        });

        document.body.addEventListener('submit', function (event) {
            const form = event.target;
            if (isPreventedSubmitForm(form)) {
                event.preventDefault();
                return;
            }
            const rawFormAction = typeof form?.getAttribute === 'function' ? form.getAttribute('action') : '';
            const formAction = String(rawFormAction || '');
            if (/\/logout(?:[/?#]|$)/i.test(formAction) || form?.hasAttribute?.('data-ammonly-logout')) {
                clearClientAuthStorage();
            }
            const btn = event.submitter;
            if (btn?.dataset?.confirm && form?.dataset?.ammonlyConfirmedOnce !== '1') {
                event.preventDefault();
                confirmAndResubmitForm(form, btn);
            }
        });

        document.body.addEventListener('closeModal', function () {
            document.querySelectorAll('#tax-modal-container, #discount-modal-container, #line-items-modal-container')
                .forEach((el) => {
                    if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(el);
                    else el.textContent = '';
                });
            if (typeof globalThis.AmmonlyModal?.cleanupOrphanBackdrops === 'function') {
                globalThis.AmmonlyModal.cleanupOrphanBackdrops();
            } else {
                document.querySelectorAll('.modal-backdrop').forEach((el) => { el.remove(); });
            }
        });
    };

    const installTierAwareFetchInterceptor = function () {
        if (typeof globalThis.fetch !== 'function' || globalThis.fetch.__ammonlyTierWrapped) return;
        const baseFetch = globalThis.fetch.bind(globalThis);
        const isScopedTierApiUrl = function (input) {
            if (typeof input !== 'string') return false;
            const activeBase = globalThis.AmmonlyUtils?.resolveBasePath?.() || '';
            if (activeBase !== ''
                && (input.startsWith(`${activeBase}/api/v1/`) || input.startsWith(`${activeBase}/htmx/`))) {
                return true;
            }
            const segMatch = /^\/([a-z][a-z0-9_-]{1,31})\/(?:htmx|api\/v1)\//.exec(input);
            return Boolean(segMatch && globalThis.AmmonlyUtils?.isValidTierSlug?.(segMatch[1]));
        };
        const tierFetch = function (input, init) {
            const mergedInit = init?.credentials ? init : { credentials: 'same-origin', ...init };
            if (typeof input === 'string' && /^\/(?:htmx|api\/v1)\//.test(input)) {
                const rewrite = globalThis.AmmonlyUtils?.prefixApiPath;
                return baseFetch(typeof rewrite === 'function' ? rewrite(input) : input, mergedInit);
            }
            return baseFetch(input, isScopedTierApiUrl(input) ? mergedInit : init);
        };
        tierFetch.__ammonlyTierWrapped = true;
        globalThis.fetch = tierFetch;
    };
    installTierAwareFetchInterceptor();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initHtmxCsrfHandlers);
    else initHtmxCsrfHandlers();
    globalThis.addEventListener?.('pageshow', (event) => { if (event.persisted) globalThis.location.reload(); });
})();
