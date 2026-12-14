/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file editor-fullscreen.js
 * @description Interactive Fullscreen Zen Mode document editor with modal safety and focus trapping.
 * @module EngineEditor/Fullscreen
 */

(function initEditorFullscreen() {
    const COMPONENT_CLASS = "js-editor-fullscreen-component";
    const ZEN_ACTIVE_CLASS = "is-zen-active";
    const BODY_LOCK_CLASS = "editor-zen-body-lock";
    const PLACEHOLDER_CLASS = "editor-fullscreen-placeholder";

    let suspendedFocusTrap = null;

    /**
     * Resolves the associated editor component container for a trigger element.
     *
     * @param {HTMLElement|null} triggerEl Element triggering the action.
     * @returns {HTMLElement|null} Resolved editor container.
     */
    function getEditorContainer(triggerEl) {
        if (!triggerEl) {
            return null;
        }

        const direct = triggerEl.closest("." + COMPONENT_CLASS);
        if (direct) {
            return direct;
        }

        const zenCard = triggerEl.closest(".editor-fullscreen-card");
        if (zenCard?.dataset.originFieldKey) {
            const resolved = document.getElementById("editor-wrapper-" + zenCard.dataset.originFieldKey);
            if (resolved) {
                return resolved;
            }
        }

        const descriptiveCard = triggerEl.closest(".engine-descriptive-field-card");
        if (descriptiveCard) {
            const nested = descriptiveCard.querySelector("." + COMPONENT_CLASS);
            if (nested) {
                return nested;
            }
        }

        const targetField = triggerEl.dataset.targetField;
        return targetField ? document.getElementById("editor-wrapper-" + targetField) : null;
    }

    /**
     * Resolves the active editable surface associated with a trigger element or container.
     *
     * @param {HTMLElement|null} triggerEl Trigger button or select.
     * @param {HTMLElement|null} container Editor wrapper container.
     * @returns {HTMLElement|null} Active editable surface element.
     */
    function resolveActiveSurface(triggerEl, container) {
        const zenCard = triggerEl ? triggerEl.closest(".editor-fullscreen-card") : null;
        if (zenCard) {
            const activeSurface = zenCard.querySelector(".js-editor-surface");
            if (activeSurface) {
                return activeSurface;
            }
        }
        return container ? container.querySelector(".js-editor-surface") : null;
    }

    /**
     * Places the text caret at the end of the contenteditable surface.
     *
     * @param {HTMLElement|null} el Surface element.
     */
    function placeCaretAtEnd(el) {
        if (!el) {
            return;
        }
        el.focus();
        const sel = globalThis.getSelection ? globalThis.getSelection() : null;
        if (!sel) {
            return;
        }
        const range = document.createRange();
        range.selectNodeContents(el);
        range.collapse(false);
        sel.removeAllRanges();
        sel.addRange(range);
    }

    /**
     * Deactivates Bootstrap Modal or Offcanvas focus trap to prevent stealing focus.
     */
    function deactivateModalFocusTrap() {
        const openModal = document.querySelector(".modal.show, .offcanvas.show");
        if (!openModal || !globalThis.bootstrap) {
            return;
        }

        const modalInstance = globalThis.bootstrap.Modal?.getInstance(openModal)
            || globalThis.bootstrap.Offcanvas?.getInstance(openModal);

        if (modalInstance?._focustrap) {
            modalInstance._focustrap.deactivate();
            suspendedFocusTrap = modalInstance._focustrap;
        }
    }

    /**
     * Reactivates previously suspended Bootstrap focus trap upon exiting Zen mode.
     */
    function reactivateModalFocusTrap() {
        if (suspendedFocusTrap) {
            suspendedFocusTrap.activate();
            suspendedFocusTrap = null;
        }
    }

    /**
     * Checks if the editor surface is currently editable.
     *
     * @param {HTMLElement|null} container Editor wrapper.
     * @returns {boolean} True if editable.
     */
    function isEditable(container) {
        if (document.body.classList.contains(BODY_LOCK_CLASS)) {
            return true;
        }
        return container ? container.dataset.readonly !== "1" : true;
    }

    function handleCardFocus(event) {
        if (document.body.classList.contains(BODY_LOCK_CLASS)) {
            event.stopPropagation();
        }
    }

    function isSaveShortcut(event) {
        if (!(event.ctrlKey || event.metaKey)) {
            return false;
        }
        if (event.altKey || event.getModifierState?.("AltGraph")) {
            return false;
        }
        return event.key.toLowerCase() === "s";
    }

    function handleCardKeyDown(event) {
        if (!document.body.classList.contains(BODY_LOCK_CLASS)) {
            return;
        }
        if (event.key === "Tab") {
            event.stopPropagation();
        } else if (event.key === "Escape") {
            event.preventDefault();
            event.stopPropagation();
            closeZenMode();
        } else if (isSaveShortcut(event)) {
            event.preventDefault();
            event.stopPropagation();
            const activeCard = document.body.querySelector(".editor-fullscreen-card." + ZEN_ACTIVE_CLASS);
            const saveBtn = activeCard ? activeCard.querySelector(".js-btn-zen-save") : null;
            if (saveBtn) {
                globalThis.AmmonlyEditorSync?.handleZenSave(saveBtn);
            }
        }
    }

    /**
     * Activates Fullscreen Zen Mode for the targeted editor container.
     *
     * @param {HTMLElement} container Editor component container.
     */
    function openZenMode(container) {
        if (!container || container.classList.contains(ZEN_ACTIVE_CLASS)) {
            return;
        }

        const card = container.querySelector(".editor-fullscreen-card");
        if (!card) {
            return;
        }

        globalThis.AmmonlyEditorSync?.syncEditorData(container);
        deactivateModalFocusTrap();

        const fieldKey = container.dataset.fieldKey || "";
        const placeholder = document.createElement("div");
        placeholder.className = PLACEHOLDER_CLASS;
        placeholder.style.display = "none";
        placeholder.dataset.forField = fieldKey;
        card.parentNode.insertBefore(placeholder, card);

        card.dataset.originFieldKey = fieldKey;
        card.addEventListener("focusin", handleCardFocus);
        card.addEventListener("focusout", handleCardFocus);
        card.addEventListener("keydown", handleCardKeyDown);

        container.classList.add(ZEN_ACTIVE_CLASS);
        card.classList.add(ZEN_ACTIVE_CLASS);
        document.body.classList.add(BODY_LOCK_CLASS);
        document.body.appendChild(card);

        const surface = card.querySelector(".js-editor-surface");
        if (surface) {
            surface.contentEditable = "true";
            surface.setAttribute("contenteditable", "true");
            globalThis.setTimeout(function () {
                placeCaretAtEnd(surface);
            }, 60);
        }
    }

    /**
     * Deactivates Fullscreen Zen Mode and restores the editor to its inline form position.
     */
    function closeZenMode() {
        const activeCard = document.body.querySelector(".editor-fullscreen-card." + ZEN_ACTIVE_CLASS);
        if (!activeCard) {
            return;
        }

        activeCard.removeEventListener("focusin", handleCardFocus);
        activeCard.removeEventListener("focusout", handleCardFocus);
        activeCard.removeEventListener("keydown", handleCardKeyDown);

        const fieldKey = activeCard.dataset.originFieldKey || "";
        const placeholder = document.body.querySelector(
            `.${PLACEHOLDER_CLASS}[data-for-field="${fieldKey}"]`
        ) || document.querySelector("." + PLACEHOLDER_CLASS);

        const container = placeholder ? placeholder.closest("." + COMPONENT_CLASS) : null;

        activeCard.classList.remove(ZEN_ACTIVE_CLASS);
        if (container) {
            container.classList.remove(ZEN_ACTIVE_CLASS);
        }
        document.body.classList.remove(BODY_LOCK_CLASS);

        if (placeholder?.parentNode) {
            placeholder.parentNode.insertBefore(activeCard, placeholder);
            placeholder.remove();
        }

        reactivateModalFocusTrap();

        if (container) {
            globalThis.AmmonlyEditorSync?.syncEditorData(container);
            const surface = container.querySelector(".js-editor-surface");
            if (surface) {
                surface.focus();
            }
        }
    }

    document.addEventListener("click", function handleGlobalEditorClicks(event) {
        const toggleBtn = event.target.closest(".js-btn-toggle-fullscreen");
        if (toggleBtn) {
            event.preventDefault();
            event.stopPropagation();
            const container = getEditorContainer(toggleBtn);
            if (container) {
                openZenMode(container);
            }
            return;
        }

        const exitBtn = event.target.closest(".js-btn-exit-fullscreen");
        if (exitBtn) {
            event.preventDefault();
            event.stopPropagation();
            closeZenMode();
            return;
        }

        const saveBtn = event.target.closest(".js-btn-zen-save");
        if (saveBtn) {
            event.preventDefault();
            event.stopPropagation();
            globalThis.AmmonlyEditorSync?.handleZenSave(saveBtn);
            return;
        }

        const surface = event.target.closest(".js-editor-surface");
        if (surface?.getAttribute("contenteditable") === "true") {
            surface.focus();
            return;
        }

        if (document.body.classList.contains(BODY_LOCK_CLASS)) {
            const card = event.target.closest(".editor-fullscreen-card." + ZEN_ACTIVE_CLASS);
            if (card && (event.target === card || event.target.classList.contains("editor-content-area"))) {
                const activeSurface = card.querySelector(".js-editor-surface:not(.d-none)");
                if (activeSurface?.getAttribute("contenteditable") === "true") {
                    placeCaretAtEnd(activeSurface);
                }
            }
        }
    });

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    registerScopedKeydown("editor_fullscreen", function handleZenKeyboard(event) {
        if (!document.body.classList.contains(BODY_LOCK_CLASS)) {
            return false;
        }
        let handled = false;
        if (event.key === "Escape") {
            closeZenMode();
            handled = true;
        } else if (isSaveShortcut(event)) {
            event.preventDefault();
            globalThis.AmmonlyEditorSync?.handleZenSave();
            handled = true;
        }
        return handled;
    });

    document.addEventListener("submit", function handleFormSubmitBeforeZen() {
        if (document.body.classList.contains(BODY_LOCK_CLASS)) {
            closeZenMode();
        }
    });

    globalThis.AmmonlyEditorFullscreen = {
        open: openZenMode,
        close: closeZenMode,
        syncAll: () => globalThis.AmmonlyEditorSync?.syncAllEditors(),
        syncEditorData: (container, surfaceEl) => globalThis.AmmonlyEditorSync?.syncEditorData(container, surfaceEl),
        getEditorContainer,
        resolveActiveSurface,
        placeCaretAtEnd,
        isEditable
    };
})();
