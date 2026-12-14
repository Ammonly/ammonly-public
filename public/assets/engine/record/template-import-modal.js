/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Handles asynchronous multipart `.zip` shell template package upload in `#1080` (`view_templates`).
 * Enforces CSRF token header and uses `AmmonlySafeRedirector` on completion.
 */
(function () {
    'use strict';

    function resolveCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? String(meta.getAttribute('content') || '') : '';
    }

    function showImportError(alertEl, message) {
        if (!alertEl) {
            return;
        }
        alertEl.textContent = String(message || 'Template import failed.');
        alertEl.classList.remove('d-none');
    }

    function setImportBusyState(alertEl, submitBtn, isBusy) {
        if (alertEl && isBusy) {
            alertEl.classList.add('d-none');
            alertEl.textContent = '';
        }
        if (submitBtn) {
            submitBtn.disabled = isBusy;
        }
    }

    function reloadCurrentView() {
        const redirector = globalThis.window?.AmmonlySafeRedirector;
        if (redirector && typeof redirector.reload === 'function') {
            redirector.reload();
            return;
        }
        window.location.reload();
    }

    async function handleTemplateImportSubmit(event) {
        const form = event.target;
        if (!form || form.id !== 'form-import-view-template') {
            return;
        }
        event.preventDefault();

        const alertEl = document.getElementById('import-view-template-alert');
        const submitBtn = document.getElementById('btn-submit-template-import');
        setImportBusyState(alertEl, submitBtn, true);

        try {
            const response = await globalThis.AmmonlyApiClient.raw(form.action, {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': resolveCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(form),
                credentials: 'same-origin',
            });
            const payload = await response.json().catch(function () {
                return { success: false, error: 'Invalid server response.' };
            });

            if (!response.ok || !payload.success) {
                showImportError(alertEl, payload.error || 'Template import failed.');
                return;
            }
            reloadCurrentView();
        } catch (err) {
            const msg = err instanceof Error ? err.message : 'Network error.';
            showImportError(alertEl, msg);
        } finally {
            setImportBusyState(alertEl, submitBtn, false);
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('submit', handleTemplateImportSubmit);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { handleTemplateImportSubmit, resolveCsrfToken };
    }
})();
