/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file editor-sync.js
 * @description Synchronization, direct API persistence, statistics calculation, and input event handlers.
 * @module EngineEditor/Sync
 */

(function () {
    const COMPONENT_CLASS = "js-editor-fullscreen-component";
    const ZEN_ACTIVE_CLASS = "is-zen-active";
    const PLACEHOLDER_CLASS = "editor-fullscreen-placeholder";

    function hydrateSurfaceFromInput(surface, backingInput) {
        if (surface.dataset.hydrated === "1") {
            return;
        }
        surface.dataset.hydrated = "1";
        if (backingInput?.value && surface.childNodes.length === 0) {
            setSanitizedHtml(surface, backingInput.value);
        }
    }

    function updateEditorStats(surface, targetContainer, fieldKey) {
        const text = (surface.innerText || "").trim();
        const words = text.length > 0 ? text.split(/\s+/).length : 0;
        const chars = text.length;
        const statsLabel = targetContainer
            ? targetContainer.querySelector(".js-editor-stats")
            : document.getElementById("stats-" + fieldKey);
        const zenStatsLabel = surface.closest(".editor-fullscreen-card")?.querySelector(".js-zen-stats") || null;

        if (statsLabel) {
            statsLabel.textContent = `${words} words / ${chars} chars`;
        }
        if (zenStatsLabel) {
            zenStatsLabel.textContent = `${words} words (${chars} chars)`;
        }
    }

    /**
     * Synchronizes surface content to backing form input and updates word statistics.
     *
     * @param {HTMLElement|null} container Editor wrapper container.
     * @param {HTMLElement|null} [surfaceEl=null] Optional specific contenteditable surface.
     */
    function syncEditorData(container, surfaceEl = null) {
        const targetContainer = container || surfaceEl?.closest("." + COMPONENT_CLASS) || null;
        const surface = surfaceEl || targetContainer?.querySelector(".js-editor-surface") || null;
        if (!surface) {
            return;
        }

        const fieldKey = targetContainer
            ? (targetContainer.dataset.fieldKey || "")
            : surface.id.replace("surface-", "");
        const backingInput = /** @type {HTMLInputElement|null} */ (targetContainer
            ? targetContainer.querySelector(".js-editor-backing-input")
            : document.getElementById("field-" + fieldKey));

        hydrateSurfaceFromInput(surface, backingInput);
        if (backingInput) {
            backingInput.value = surface.innerHTML;
        }
        updateEditorStats(surface, targetContainer, fieldKey);
    }

    /**
     * Synchronizes all active editor instances currently in the DOM.
     */
    function syncAllEditors() {
        document.querySelectorAll("." + COMPONENT_CLASS).forEach((container) => {
            if (container instanceof HTMLElement) {
                syncEditorData(container);
            }
        });
    }

    function setButtonFeedback(btn, originalHtml, statusHtml, timeoutMs) {
        if (!btn) {
            return;
        }
        btn.innerHTML = statusHtml;
        globalThis.setTimeout(() => {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }, timeoutMs);
    }

    async function submitZenDirectUpdate(container, fieldKey, content) {
        const moduleName = container?.dataset.module || "";
        const recordId = container?.dataset.recordId || "";
        if (!moduleName || !recordId || !fieldKey) {
            return false;
        }
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const response = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/${moduleName}/${recordId}`, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": token,
                "X-Requested-With": "XMLHttpRequest",
            },
            body: JSON.stringify({ [fieldKey]: content }),
        });
        if (!response.ok) {
            throw new Error("HTTP error " + response.status);
        }
        return true;
    }

    function resolveZenSaveTargets(activeCard) {
        const fieldKey = activeCard.dataset.originFieldKey || "";
        const placeholder = document.body.querySelector(`.${PLACEHOLDER_CLASS}[data-for-field="${fieldKey}"]`)
            || document.querySelector("." + PLACEHOLDER_CLASS);
        const container = /** @type {HTMLElement|null} */ (placeholder?.closest("." + COMPONENT_CLASS) || null);
        const surface = /** @type {HTMLElement|null} */ (activeCard.querySelector(".js-editor-surface"));
        const form = /** @type {HTMLFormElement|null} */ (placeholder
            ? placeholder.closest("form#record-form")
            : document.getElementById("record-form"));
        return { fieldKey, container, surface, form };
    }

    function submitZenParentForm(form) {
        globalThis.AmmonlyEditorFullscreen?.close();
        if (typeof form.requestSubmit === "function") {
            form.requestSubmit();
        } else {
            form.dispatchEvent(new Event("submit", { cancelable: true, bubbles: true }));
        }
    }

    async function handleZenSave(saveBtn) {
        const activeCard = /** @type {HTMLElement|null} */ (
            document.body.querySelector(".editor-fullscreen-card." + ZEN_ACTIVE_CLASS)
        );
        if (!activeCard) {
            return;
        }

        const { fieldKey, container, surface, form } = resolveZenSaveTargets(activeCard);
        if (container && surface) {
            syncEditorData(container, surface);
        }

        const btn = saveBtn || activeCard.querySelector(".js-btn-zen-save");
        if (btn?.disabled) {
            return;
        }
        const originalHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>' +
                '<span>Saving...</span>';
        }

        try {
            if (form) {
                submitZenParentForm(form);
                return;
            }

            const content = surface ? surface.innerHTML : "";
            const directSuccess = await submitZenDirectUpdate(container, fieldKey, content);
            const statusHtml = directSuccess
                ? '<i class="bi bi-check2 me-1"></i><span>Saved!</span>'
                : '<i class="bi bi-exclamation-triangle me-1"></i><span>Save error</span>';
            setButtonFeedback(btn, originalHtml, statusHtml, directSuccess ? 1500 : 2000);
        } catch (err) {
            console.error("Zen save error:", err);
            const errHtml = '<i class="bi bi-exclamation-triangle me-1"></i><span>Save error</span>';
            setButtonFeedback(btn, originalHtml, errHtml, 2000);
        }
    }

    /**
     * Sanitizes raw HTML and inserts nodes directly into target container, preventing DOM XSS.
     *
     * @param {HTMLElement} targetEl Destination DOM element.
     * @param {string} rawHtml Raw HTML string.
     */
    function setSanitizedHtml(targetEl, rawHtml) {
        if (!targetEl) {
            return;
        }
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
            return;
        }
        targetEl.textContent = rawHtml;
    }

    function sanitizeRichHtml(rawHtml) {
        if (globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml) {
            return globalThis.AmmonlyHtmlSanitizer.sanitizeRichHtml(rawHtml);
        }
        const div = document.createElement("div");
        setSanitizedHtml(div, rawHtml);
        return div.innerHTML;
    }

    // Input & Blur synchronization listeners
    document.addEventListener("input", function handleSurfaceOrSourceInput(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const surface = /** @type {HTMLElement|null} */ (target.closest(".js-editor-surface"));
        if (surface) {
            syncEditorData(null, surface);
            return;
        }

        const source = /** @type {HTMLTextAreaElement|null} */ (target.closest(".js-editor-source-surface"));
        if (source) {
            const mgr = globalThis.AmmonlyEditorFullscreen;
            const container = mgr?.getEditorContainer(source);
            const targetSurface = mgr?.resolveActiveSurface(source, container);
            if (targetSurface) {
                setSanitizedHtml(targetSurface, source.value);
                syncEditorData(container, targetSurface);
            }
        }
    });

    document.addEventListener("blur", function handleSurfaceBlur(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const surface = /** @type {HTMLElement|null} */ (target.closest(".js-editor-surface"));
        if (surface) {
            syncEditorData(null, surface);
        }
    }, true);

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", syncAllEditors);
    } else {
        syncAllEditors();
    }

    document.addEventListener("htmx:afterOnLoad", syncAllEditors);
    document.addEventListener("htmx:afterSwap", syncAllEditors);
    document.addEventListener("htmx:load", syncAllEditors);

    globalThis.AmmonlyEditorSync = {
        setSanitizedHtml,
        sanitizeRichHtml,
        syncEditorData,
        syncAllEditors,
        handleZenSave,
    };
})();
