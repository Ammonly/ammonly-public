/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-restore.js
 * @description Universal form state restoration engine from audit revisions.
 * @module EngineForm/RecordRestore
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const cssEscape = (val) => (globalThis.CSS && typeof globalThis.CSS.escape === "function"
        ? globalThis.CSS.escape(String(val))
        : String(val).replaceAll(/(["\\[\]])/g, "\\$1"));
    const COMPONENT_KEY_PREFIX = "ammonly_restore_";
    const MAX_AGE_MS = 15 * 60 * 1000;
    const originalFormStates = new WeakMap();

    function setSanitizedEditorHtml(targetEl, rawHtml) {
        if (!targetEl) {
            return;
        }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
            return;
        }
        if (globalThis.AmmonlyEditorSync?.setSanitizedHtml) {
            globalThis.AmmonlyEditorSync.setSanitizedHtml(targetEl, rawHtml);
            return;
        }
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        targetEl.textContent = rawHtml;
    }

    /**
     * Captures current form state before applying any restoration.
     *
     * @param {HTMLFormElement} form
     */
    function captureOriginalFormState(form) {
        if (!form || originalFormStates.has(form)) {
            return;
        }
        const snapshot = {};
        form.querySelectorAll("input, select, textarea").forEach((el) => {
            const name = el.name || el.id;
            if (!name) return;
            if (el.type === "checkbox") {
                snapshot[name] = el.checked;
            } else if (el.type === "radio") {
                if (el.checked) {
                    snapshot[name] = el.value;
                }
            } else {
                snapshot[name] = el.value;
            }
        });
        originalFormStates.set(form, snapshot);
    }

    /**
     * Updates an editable surface if the field is governed by a rich text editor.
     *
     * @param {HTMLElement} el
     * @param {string} val
     */
    function updateEditorSurfaceIfPresent(el, val) {
        const cleanId = el.id ? el.id.replace("field-", "") : "";
        const container = el.closest(".editor-fullscreen-wrapper") ||
            (el.name ? document.querySelector(`[data-field-key="${cssEscape(el.name)}"]`) : null) ||
            (cleanId ? document.querySelector(`[data-field-key="${cssEscape(cleanId)}"]`) : null);

        if (container) {
            const surface = container.querySelector(".js-editor-surface");
            if (surface) {
                setSanitizedEditorHtml(surface, val);
                surface.dataset.hydrated = "1";
            }
            const stats = container.querySelector(".js-editor-stats");
            if (stats && surface) {
                const text = (surface.innerText || surface.textContent || "").trim();
                const words = text.length > 0 ? text.split(/\s+/).length : 0;
                stats.textContent = `${words} ${__t("words /")} ${text.length} ${__t("characters")}`;
            }
        }
    }

    /**
     * Sets value on a form control and triggers appropriate events.
     *
     * @param {HTMLFormElement} form
     * @param {string} key
     * @param {*} val
     * @returns {boolean} Whether a matching field was found and updated.
     */
    /**
     * Updates radio group value if matching radio inputs are found.
     *
     * @param {HTMLFormElement} form
     * @param {string} key
     * @param {*} val
     * @returns {boolean}
     */
    function setRadioGroupValue(form, key, val) {
        const radios = form.querySelectorAll(`input[type="radio"][name="${cssEscape(key)}"]`);
        if (radios.length === 0) {
            return false;
        }
        radios.forEach((r) => {
            r.checked = (r.value === String(val));
        });
        return true;
    }

    /**
     * Updates select element value and syncs TomSelect if initialized.
     *
     * @param {HTMLSelectElement} el
     * @param {*} val
     */
    function setSelectValue(el, val) {
        el.value = val !== null && val !== undefined ? String(val) : "";
        if (el.tomselect) {
            try {
                el.tomselect.setValue(val, true);
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        el.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /**
     * Updates general input or textarea value.
     *
     * @param {HTMLElement} el
     * @param {*} val
     */
    function setGeneralInputValue(el, val) {
        const strVal = val !== null && val !== undefined ? String(val) : "";
        el.value = strVal;
        updateEditorSurfaceIfPresent(el, strVal);
        el.dispatchEvent(new Event("input", { bubbles: true }));
        el.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /**
     * Sets value on a form control and triggers appropriate events.
     *
     * @param {HTMLFormElement} form
     * @param {string} key
     * @param {*} val
     * @returns {boolean} Whether a matching field was found and updated.
     */
    function applyFieldValue(form, key, val) {
        const safeKey = cssEscape(key);
        const el = form.querySelector(`[name="${safeKey}"]`) ||
            document.getElementById(`field-${key}`) ||
            form.querySelector(`[name="${safeKey}[]"]`);

        if (!el) {
            return setRadioGroupValue(form, key, val);
        }

        const prevValue = el.type === "checkbox" ? el.checked : el.value;

        if (el.type === "checkbox") {
            el.checked = (val === 1 || val === "1" || val === true || val === "true");
            el.dispatchEvent(new Event("change", { bubbles: true }));
        } else if (el.tagName === "SELECT") {
            setSelectValue(el, val);
        } else {
            setGeneralInputValue(el, val);
        }

        const isChanged = el.type === "checkbox"
            ? (el.checked !== prevValue)
            : (el.value !== prevValue);

        if (isChanged) {
            highlightField(el);
        }

        return true;
    }

    /**
     * Briefly highlights field with pulse animation.
     *
     * @param {HTMLElement} el
     */
    function highlightField(el) {
        const wrapper = el.closest(".form-field-wrapper") || el.closest(".mb-3") || el;
        wrapper.classList.add("record-field-updated");
        setTimeout(() => {
            wrapper.classList.remove("record-field-updated");
        }, 2500);
    }

    /**
     * Renders a modern dismissible alert banner above the form fields.
     *
     * @param {object} meta
     */
    function renderRestoreBanner(meta) {
        const container = document.getElementById("form-alert-container");
        if (!container) return;

        const bannerId = "restore-info-banner";
        const existing = document.getElementById(bannerId);
        if (existing) {
            existing.remove();
        }

        const versionNum = meta.versionNumber || "historical";
        const dateStr = meta.date || "";
        const actorStr = meta.actor || "System";

        const banner = document.createElement("div");
        banner.id = bannerId;
        banner.className = "alert alert-info alert-dismissible fade show border-info-subtle shadow-sm mb-3";
        banner.setAttribute("role", "alert");
        const datePartHtml = dateStr ? ` ${__t("from")} ${escapeHtml(dateStr)}` : "";
        banner.innerHTML = `
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-arrow-counterclockwise fs-3 text-info"></i>
                    <div>
                        <div class="fw-semibold text-body">
                            ${__t("Loaded version")} #${escapeHtml(String(versionNum))}${datePartHtml}
                            (${escapeHtml(actorStr)})
                        </div>
                        <div class="text-secondary small">
                            ${__t("Form fields have been populated with historical values.")}
                            ${__t("Review their contents and click \"Save\" to confirm restoration.")}
                        </div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary js-btn-discard-restore">
                        <i class="bi bi-x-circle me-1"></i> ${__t("Discard restore")}
                    </button>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            </div>
        `;

        container.prepend(banner);

        banner.querySelector(".js-btn-discard-restore")?.addEventListener("click", () => {
            discardRestore();
        });
    }

    /**
     * Discards restored state and resets the form to original server values.
     */
    function discardRestore() {
        const form = document.getElementById("record-form");
        const snapshot = form ? originalFormStates.get(form) : null;
        if (form && snapshot) {
            for (const [key, val] of Object.entries(snapshot)) {
                applyFieldValue(form, key, val);
            }
        }
        document.getElementById("restore-info-banner")?.remove();
        clearStorageKey();
    }

    /**
     * Applies restored state to the active form.
     *
     * @param {object} fields Key-value dictionary of field values.
     * @param {object} meta Metadata of revision (versionNumber, date, actor).
     */
    function applyStateToForm(fields, meta = {}) {
        const form = document.getElementById("record-form");
        if (!form) return;

        captureOriginalFormState(form);

        if (fields && typeof fields === "object") {
            for (const [key, val] of Object.entries(fields)) {
                applyFieldValue(form, key, val);
            }
        }

        renderRestoreBanner(meta);
        form.scrollIntoView({ behavior: "smooth", block: "start" });
    }

    function getStorageKey(moduleName, recordId) {
        return `${COMPONENT_KEY_PREFIX}${moduleName}_${recordId}`;
    }

    function clearStorageKey() {
        const form = document.getElementById("record-form");
        if (!form) return;
        const mod = form.dataset.module;
        const id = form.dataset.id;
        if (mod && id) {
            try {
                sessionStorage.removeItem(getStorageKey(mod, id));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
    }

    function escapeHtml(str) {
        if (!str) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function checkAndApplyPendingRestore() {
        const form = document.getElementById("record-form");
        if (form?.dataset?.mode !== "edit") return;

        const mod = form.dataset.module;
        const id = form.dataset.id;
        if (!mod || !id) return;

        const storageKey = getStorageKey(mod, id);
        let raw = null;
        try {
            raw = sessionStorage.getItem(storageKey);
        } catch {
            return;
        }

        if (!raw) return;

        try {
            const data = JSON.parse(raw);
            const now = Date.now();
            if (data.timestamp && (now - data.timestamp < MAX_AGE_MS)) {
                applyStateToForm(data.fields || {}, data);
            } else {
                sessionStorage.removeItem(storageKey);
            }
        } catch {
            sessionStorage.removeItem(storageKey);
        }

        form.addEventListener("submit", () => {
            clearStorageKey();
        });
    }

    globalThis.AmmonlyRecordRestore = {
        applyStateToForm,
        discardRestore,
        clearStorageKey,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", checkAndApplyPendingRestore);
    } else {
        checkAndApplyPendingRestore();
    }
})();
