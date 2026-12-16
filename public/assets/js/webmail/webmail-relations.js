/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file webmail-relations.js
 * @description Interactive client handlers for Webmail CRM polymorphic relations bar.
 * @module Webmail/Relations
 */

"use strict";

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    /**
     * Initializes contextual event delegation for relation search fields and dropdowns.
     */
    function initWebmailRelations() {
        document.addEventListener("click", handleDocumentClick);
        registerScopedKeydown("webmail_relations", handleDocumentKeydown);
    }

    /**
     * Global click delegation handler for relation type selection, picker focus and outside clicks.
     *
     * @param {MouseEvent} event
     */
    function handleDocumentClick(event) {
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }

        // 1. Module type switch within polymorphic dropdown
        const typeOption = target.closest(".webmail-rel-type-option");
        if (typeOption) {
            event.preventDefault();
            handleTypeSwitch(typeOption);
            return;
        }

        // 2. Search / magnifying glass button or omnibox icon click
        const pickerBtn = target.closest(".webmail-rel-picker-btn, .webmail-rel-omnibox__icon");
        if (pickerBtn) {
            event.preventDefault();
            handlePickerClick(pickerBtn);
            return;
        }

        // 3. Close open search dropdowns if clicked outside
        if (!target.closest(".webmail-rel-group")) {
            closeAllResultsDropdowns();
        }
    }

    /**
     * Handles keyboard events (e.g. Escape to dismiss search dropdowns).
     *
     * @param {KeyboardEvent} event
     */
    function handleDocumentKeydown(event) {
        if (event.key === "Escape") {
            closeAllResultsDropdowns();
        }
    }

    function updateRelationToggleButton(group, newIcon, newLabel) {
        const toggleBtn = group.querySelector(".webmail-rel-type-toggle");
        if (!toggleBtn) {
            return;
        }
        const iconEl = toggleBtn.querySelector("i");
        const labelEl = toggleBtn.querySelector(".webmail-rel-type-label");
        if (iconEl) {
            iconEl.className = "bi " + newIcon + " me-1 opacity-75";
        }
        if (labelEl) {
            labelEl.textContent = newLabel;
        }
    }

    function updateRelationSearchInput(group, newPlaceholder, newType) {
        const input = group.querySelector(".webmail-rel-search-input");
        if (!input) {
            return;
        }
        input.setAttribute("placeholder", newPlaceholder);
        input.value = "";

        const currentHxGet = input.getAttribute("hx-get") || "";
        if (currentHxGet) {
            const encodedType = encodeURIComponent(newType);
            const updatedHxGet = currentHxGet.replace(/([?&])type=[^&]+/, "$1type=" + encodedType);
            input.setAttribute("hx-get", updatedHxGet);
            if (typeof globalThis.htmx?.process === "function") {
                globalThis.htmx.process(input);
            }
        }

        input.focus();
    }

    /**
     * Updates relation field attributes when a new target module is selected.
     *
     * @param {Element} optionElement
     */
    function handleTypeSwitch(optionElement) {
        const group = optionElement.closest(".webmail-rel-group");
        if (!group) {
            return;
        }

        const newType = optionElement.dataset.type || "";
        const newLabel = optionElement.dataset.label || "";
        const newIcon = optionElement.dataset.icon || "bi-tag";
        const newPlaceholder = optionElement.dataset.placeholder || ((__t("Search") + " ") + newLabel + "...");

        updateRelationToggleButton(group, newIcon, newLabel);

        const allOptions = group.querySelectorAll(".webmail-rel-type-option");
        for (const opt of allOptions) {
            opt.classList.toggle("active", opt === optionElement);
        }

        updateRelationSearchInput(group, newPlaceholder, newType);

        const results = group.querySelector(".webmail-rel-results-dropdown");
        if (results) {
            clearDomNode(results);
        }
    }

    /**
     * Handles magnifying glass action button: sets focus and triggers search if text present.
     *
     * @param {Element} pickerBtn
     */
    function handlePickerClick(pickerBtn) {
        const group = pickerBtn.closest(".webmail-rel-group");
        if (!group) {
            return;
        }

        const input = group.querySelector(".webmail-rel-search-input");
        if (!input) {
            return;
        }

        input.focus();
        if (input.value.trim().length > 0 && globalThis.htmx && typeof globalThis.htmx.trigger === "function") {
            globalThis.htmx.trigger(input, "keyup");
        }
    }

    /**
     * Hides or clears all open candidate search result containers.
     */
    function closeAllResultsDropdowns() {
        const openContainers = document.querySelectorAll(".webmail-rel-results-dropdown");
        for (const container of openContainers) {
            clearDomNode(container);
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initWebmailRelations);
    } else {
        initWebmailRelations();
    }
})();
