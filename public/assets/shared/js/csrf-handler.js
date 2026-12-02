/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file CSRF & HTMX Token Synchronization Handler.
 * @description Automatically attaches X-CSRF-Token to all outgoing HTMX requests
 *              and updates DOM meta/form inputs when a new token is received in response headers.
 * @package Ammonly\Assets\Shared
 */

(function () {
    const getMetaToken = function () {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    };

    // Expose global helper for pure JS fetch/XHR handlers
    globalThis.getCsrfToken = getMetaToken;

    const updateAllTokens = function (newToken) {
        if (!newToken || typeof newToken !== 'string') return;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', newToken);
        document.querySelectorAll('input[name="_csrf"], input[name="csrf_token"]').forEach(function (input) {
            input.value = newToken;
        });
        if (document.body && document.body.hasAttribute('hx-headers')) {
            const headersPayload = { 'X-CSRF-Token': newToken };
            const appTier = document.body.dataset ? document.body.dataset.appTier : '';
            if (appTier) headersPayload['X-App-Tier'] = appTier;
            document.body.setAttribute('hx-headers', JSON.stringify(headersPayload));
        }
    };

    if (
        typeof document !== 'undefined'
        && typeof document.startViewTransition === 'function'
        && !document.startViewTransition.__ammonlySafeWrapped
    ) {
        const nativeStartVt = document.startViewTransition.bind(document);
        const swallowSkippedTransition = () => null;
        const guardViewTransitionPromises = function (transition) {
            if (!transition) return transition;
            ['ready', 'finished', 'updateCallbackDone'].forEach(function (prop) {
                if (transition[prop] && typeof transition[prop].catch === 'function') {
                    transition[prop].catch(swallowSkippedTransition);
                }
            });
            return transition;
        };
        const safeStartVt = (updateCallback) => guardViewTransitionPromises(nativeStartVt(updateCallback));
        safeStartVt.__ammonlySafeWrapped = true;
        document.startViewTransition = safeStartVt;
        if (typeof globalThis.addEventListener === 'function') {
            ['pageswap', 'pagereveal'].forEach(function (evtName) {
                globalThis.addEventListener(evtName, function (evt) {
                    if (evt?.viewTransition) guardViewTransitionPromises(evt.viewTransition);
                });
            });
        }
    }

    const prefersReducedMotion = function () {
        if (typeof globalThis.matchMedia !== 'function') {
            return false;
        }
        const query = globalThis.matchMedia('(prefers-reduced-motion: reduce)');
        return Boolean(query?.matches);
    };

    const syncHtmxViewTransitions = function () {
        if (!globalThis.htmx || !globalThis.htmx.config) {
            return;
        }
        const enabled = !prefersReducedMotion();
        globalThis.htmx.config.globalViewTransitions = enabled;
        globalThis.htmx.config.transitions = enabled;
    };

    syncHtmxViewTransitions();
    if (typeof globalThis.matchMedia === 'function') {
        const motionQuery = globalThis.matchMedia('(prefers-reduced-motion: reduce)');
        if (motionQuery && typeof motionQuery.addEventListener === 'function') {
            motionQuery.addEventListener('change', syncHtmxViewTransitions);
        }
    }

    const onHtmxEvent = function (target, v2Event, v4Event, handler) {
        if (!target || typeof target.addEventListener !== 'function') {
            return;
        }
        target.addEventListener(v2Event, handler);
        if (v4Event && v4Event !== v2Event) {
            target.addEventListener(v4Event, handler);
        }
    };

    globalThis.AmmonlyHtmxBridge = {
        onHtmxEvent: onHtmxEvent,
        syncHtmxViewTransitions: syncHtmxViewTransitions,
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
        const fallbackMsg = status >= 500
            ? __t('An error occurred while loading this section.')
            : __t('Request could not be completed.');
        if (!responseText || responseText.startsWith('<')) {
            return { message: fallbackMsg, errorId };
        }
        if (responseText.startsWith('{') || responseText.startsWith('[')) {
            return parseJsonHtmxError(responseText, fallbackMsg, errorId);
        }
        return { message: responseText.slice(0, 200), errorId };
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
        if (typeof target.replaceChildren === 'function') {
            target.replaceChildren(alertEl);
        } else {
            target.textContent = '';
            target.appendChild?.(alertEl);
        }
    };

    const handleHtmxResponseError = function (event) {
        const detail = event?.detail;
        const xhr = detail?.xhr;
        if (!xhr) return;
        const status = xhr.status;
        const responseText = (xhr.responseText || '').trim();
        const isForm422 = status === 422 && (responseText.startsWith('<') || responseText.startsWith('{'));
        if (status < 400 || status === 403 || detail.shouldSwap || isForm422) return;
        if (responseText === '' && status < 500) return;
        const { message, errorId } = extractHtmxErrorDetails(status, responseText);
        if (detail.target) {
            renderSafeHtmxErrorAlert(detail.target, message, errorId);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(errorId ? `${message} (Error ID: ${errorId})` : message, 'danger');
        }
    };

    const extractResponseCsrfToken = function (detail) {
        if (!detail) return null;
        if (detail.xhr && typeof detail.xhr.getResponseHeader === 'function') {
            return detail.xhr.getResponseHeader('X-CSRF-Token');
        }
        if (detail.response?.headers && typeof detail.response.headers.get === 'function') {
            return detail.response.headers.get('X-CSRF-Token');
        }
        return null;
    };

    const initHtmxCsrfHandlers = function () {
        onHtmxEvent(document.body, 'htmx:configRequest', 'htmx:config:request', function (event) {
            if (!event.detail || !event.detail.headers) {
                return;
            }
            if (typeof event.detail.path === 'string' && /^\/(?:htmx|api\/v1)\//.test(event.detail.path)) {
                const rewrite = globalThis.AmmonlyUtils?.prefixApiPath || globalThis.AmmonlyUtils?.prefixPath;
                if (typeof rewrite === 'function') {
                    event.detail.path = rewrite(event.detail.path);
                }
            }
            const token = getMetaToken();
            if (token) {
                event.detail.headers['X-CSRF-Token'] = token;
            }
            const appTier = document.body?.dataset ? document.body.dataset.appTier : '';
            if (appTier && !event.detail.headers['X-App-Tier']) {
                event.detail.headers['X-App-Tier'] = appTier;
            }
        });

        onHtmxEvent(document.body, 'htmx:beforeRequest', 'htmx:before:request', function (event) {
            const elt = event.detail ? event.detail.elt : null;
            if (!elt) {
                return;
            }
            if (elt.tagName === 'BUTTON' || (elt.tagName === 'INPUT' && elt.type === 'submit')) {
                elt.disabled = true;
                elt.classList.add('disabled');
                elt.setAttribute('data-htmx-locked', 'true');
            } else if (elt.tagName === 'FORM') {
                const submits = elt.querySelectorAll('button[type="submit"], input[type="submit"]');
                submits.forEach(function (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.classList.add('disabled');
                    submitBtn.setAttribute('data-htmx-locked', 'true');
                });
            }
        });

        onHtmxEvent(document.body, 'htmx:afterRequest', 'htmx:after:request', function (event) {
            const elt = event.detail ? event.detail.elt : null;
            if (!elt) {
                return;
            }
            if (elt.hasAttribute('data-htmx-locked')) {
                elt.disabled = false;
                elt.classList.remove('disabled');
                elt.removeAttribute('data-htmx-locked');
            } else if (elt.tagName === 'FORM') {
                const submits = elt.querySelectorAll('[data-htmx-locked="true"]');
                submits.forEach(function (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.classList.remove('disabled');
                    submitBtn.removeAttribute('data-htmx-locked');
                });
            }
        });

        onHtmxEvent(document.body, 'htmx:afterOnLoad', 'htmx:after:swap', function (event) {
            const refreshedToken = extractResponseCsrfToken(event.detail);
            if (refreshedToken) {
                updateAllTokens(refreshedToken);
            }
        });

        onHtmxEvent(document.body, 'htmx:responseError', 'htmx:error', handleHtmxResponseError);

        document.body.addEventListener('triggerConfetti', function (event) {
            if (typeof globalThis.confetti === 'function') {
                const count = (event.detail && event.detail.particleCount) || 80;
                globalThis.confetti({
                    particleCount: count,
                    spread: 70,
                    origin: { y: 0.6 },
                    disableForReducedMotion: true,
                });
            }
        });

        document.body.addEventListener('click', function (event) {
            const toggleEyeBtn = event.target.closest('.js-toggle-encrypted-visibility');
            if (toggleEyeBtn) {
                const targetId = toggleEyeBtn.getAttribute('data-target');
                const input = targetId ? document.getElementById(targetId) : null;
                if (input) {
                    const isPwd = input.type === 'password';
                    input.type = isPwd ? 'text' : 'password';
                    const icon = toggleEyeBtn.querySelector('i');
                    if (icon) {
                        icon.classList.toggle('bi-eye', !isPwd);
                        icon.classList.toggle('bi-eye-slash', isPwd);
                    }
                }
                return;
            }

            const dismissBtn = event.target.closest('[data-bs-dismiss="modal"]');
            if (!dismissBtn) {
                return;
            }
            const container = dismissBtn.closest(
                '#tax-modal-container, #discount-modal-container, #inventory-modal-container'
            );
            if (container) {
                container.innerHTML = '';
            }
        });

        document.body.addEventListener('change', function (event) {
            const autoSubmitInput = event.target.closest('[data-auto-submit="true"]');
            if (autoSubmitInput && autoSubmitInput.form) {
                autoSubmitInput.form.submit();
            }
        });

        document.body.addEventListener('submit', function (event) {
            const form = event.target;
            if (form && (form.matches('[data-prevent-submit="true"]') ||
                form.id === 'form-picklist-val-edit' ||
                (typeof form.id === 'string' && form.id.startsWith('form-bulk-edit')))) {
                event.preventDefault();
                return;
            }

            const btn = event.submitter;
            if (btn && btn.dataset && btn.dataset.confirm) {
                if (!globalThis.confirm(btn.dataset.confirm)) {
                    event.preventDefault();
                }
            }
        });

        document.body.addEventListener('closeModal', function () {
            document.querySelectorAll(
                '#tax-modal-container, #discount-modal-container, #inventory-modal-container'
            ).forEach(function (el) {
                el.innerHTML = '';
            });
            document.querySelectorAll('.modal-backdrop').forEach(function (el) {
                el.remove();
            });
        });
    };

    const installTierAwareFetchInterceptor = function () {
        if (typeof globalThis.fetch !== 'function' || globalThis.fetch.__ammonlyTierWrapped) {
            return;
        }
        const baseFetch = globalThis.fetch.bind(globalThis);
        const isScopedTierApiUrl = function (input) {
            if (typeof input !== 'string') return false;
            const activeBase = globalThis.AmmonlyUtils?.resolveBasePath?.() || '';
            const matchesActiveBase = activeBase !== ''
                && (input.startsWith(`${activeBase}/api/v1/`) || input.startsWith(`${activeBase}/htmx/`));
            if (matchesActiveBase) {
                return true;
            }
            const segMatch = /^\/([a-z][a-z0-9_-]{1,31})\/(?:htmx|api\/v1)\//.exec(input);
            if (!segMatch) return false;
            return Boolean(
                globalThis.AmmonlyUtils?.isValidTierSlug?.(segMatch[1])
                || ['panel', 'helpdesk', 'crm', 'shop'].includes(segMatch[1])
            );
        };
        const tierFetch = function (input, init) {
            if (typeof input === 'string' && /^\/(?:htmx|api\/v1)\//.test(input)) {
                const rewrite = globalThis.AmmonlyUtils?.prefixApiPath;
                const resolvedUrl = typeof rewrite === 'function' ? rewrite(input) : input;
                const mergedInit = init?.credentials ? init : { credentials: 'same-origin', ...init };
                return baseFetch(resolvedUrl, mergedInit);
            }
            if (isScopedTierApiUrl(input)) {
                const mergedInit = init?.credentials ? init : { credentials: 'same-origin', ...init };
                return baseFetch(input, mergedInit);
            }
            return baseFetch(input, init);
        };
        tierFetch.__ammonlyTierWrapped = true;
        globalThis.fetch = tierFetch;
    };

    installTierAwareFetchInterceptor();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initHtmxCsrfHandlers);
    } else {
        initHtmxCsrfHandlers();
    }

    if (typeof globalThis.addEventListener === 'function') {
        globalThis.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                globalThis.location.reload();
            }
        });
    }
})();
