/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file widget-entrance-effects.js
 * @description Manages individual, per-widget entrance animations for Dashboard and Single Record views.
 * @module Engine/WidgetEntranceEffects
 */
(() => {
    const STORAGE_PREFIX = "ammonly_widget_effect_";
    const DEFAULT_EFFECT = "fade-in";

    const EFFECTS_DICTIONARY = [
        { id: "fade-in", label: "Clean Fade-In", icon: "bi-circle-half" },
        { id: "scale-up", label: "Scale-Up (Zoom)", icon: "bi-arrows-angle-expand" },
        { id: "slide-down", label: "Slide-Down", icon: "bi-arrow-down-short" },
        { id: "slide-up", label: "Slide-Up", icon: "bi-arrow-up-short" },
        { id: "blur-in", label: "Blur-In", icon: "bi-eye" },
        { id: "none", label: "No Animation", icon: "bi-slash-circle" },
    ];

    /**
     * Finds the DOM element corresponding to a widget identifier.
     */
    function findWidgetElement(widgetId) {
        if (!widgetId) {
            return null;
        }
        return document.getElementById("item-" + widgetId)
            || document.querySelector(`[gs-id="${widgetId}"]`)
            || document.getElementById("col-widget-" + widgetId)
            || document.getElementById("widget-tile-" + widgetId)
            || document.querySelector(`[data-widget-key="${widgetId}"]`)
            || document.getElementById(widgetId);
    }

    /**
     * Resolves active entrance effect strictly for a given widget ID.
     */
    function resolveWidgetEffect(widgetId) {
        try {
            if (widgetId) {
                const specific = localStorage.getItem(STORAGE_PREFIX + widgetId);
                if (specific) {
                    return specific;
                }
            }
            return DEFAULT_EFFECT;
        } catch {
            return DEFAULT_EFFECT;
        }
    }

    /**
     * Applies entrance effect to a specific widget element with optional reflow preview.
     */
    function applyWidgetEffect(el, effectName, triggerPreview = false) {
        if (!el) {
            return;
        }

        if (triggerPreview) {
            delete el.dataset.entranceEffect;
            // Force browser layout reflow to restart CSS animation
            el.getBoundingClientRect?.();
        }

        el.dataset.entranceEffect = effectName;
    }

    /**
     * Updates active state indicators and checkmark icon in that widget's 3-dots dropdown.
     */
    function syncDropdownActiveState(widgetId, activeEffect) {
        if (!widgetId) {
            return;
        }
        const selector = `.js-set-widget-effect[data-widget-id="${widgetId}"]`;
        document.querySelectorAll(selector).forEach((btn) => {
            const effect = btn.dataset.effect;
            const isActive = effect === activeEffect;
            btn.classList.toggle("is-active", isActive);
            btn.classList.toggle("active", isActive);

            let checkIcon = btn.querySelector(".widget-effect-check");
            if (isActive) {
                if (!checkIcon) {
                    checkIcon = document.createElement("i");
                    checkIcon.className = "bi bi-check2 text-primary ms-auto widget-effect-check";
                    checkIcon.setAttribute("aria-hidden", "true");
                    btn.appendChild(checkIcon);
                }
            } else if (checkIcon) {
                checkIcon.remove();
            }
        });
    }

    /**
     * Handles user selection of an entrance effect strictly for the target widget.
     */
    function setWidgetEffect(widgetId, effectName) {
        if (!widgetId) {
            return;
        }

        try {
            localStorage.setItem(STORAGE_PREFIX + widgetId, effectName);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const el = findWidgetElement(widgetId);
        applyWidgetEffect(el, effectName, true);
        syncDropdownActiveState(widgetId, effectName);
    }

    /**
     * Initializes all widgets on current page by applying their configured individual entrance effects.
     */
    function initWidgetsEffects() {
        const widgets = document.querySelectorAll(
            ".grid-stack-item, .dashboard-widget, .dashboard-widget-col, .engine-record-widget-item"
        );

        widgets.forEach((el) => {
            const widgetId = el.getAttribute("gs-id")
                || el.dataset.widgetKey
                || el.id?.replace(/^item-|^col-widget-|^widget-tile-/, "")
                || "";

            if (!widgetId) {
                return;
            }

            const effect = resolveWidgetEffect(widgetId);
            applyWidgetEffect(el, effect, false);
            syncDropdownActiveState(widgetId, effect);
        });
    }

    /**
     * Synchronizes dropdown active checkmarks when opening any 3-dots widget menu.
     */
    function setupDropdownSyncOnOpen() {
        document.addEventListener("show.bs.dropdown", (e) => {
            const dropdown = e.target.closest(".dropdown");
            if (!dropdown) {
                return;
            }
            const firstBtn = dropdown.querySelector(".js-set-widget-effect");
            if (firstBtn?.dataset.widgetId) {
                const widgetId = firstBtn.dataset.widgetId;
                const activeEffect = resolveWidgetEffect(widgetId);
                syncDropdownActiveState(widgetId, activeEffect);
            }
        });
    }

    /**
     * Global click delegation for effect selector items on widgets.
     */
    function setupDelegatedListeners() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(".js-set-widget-effect");
            if (!btn) {
                return;
            }

            e.preventDefault();
            const widgetId = btn.dataset.widgetId;
            const effect = btn.dataset.effect || DEFAULT_EFFECT;
            if (widgetId) {
                setWidgetEffect(widgetId, effect);
            }
        });
    }

    // Expose public API
    globalThis.AmmonlyWidgetEntranceEffects = {
        EFFECTS: EFFECTS_DICTIONARY,
        resolveWidgetEffect,
        setWidgetEffect,
        initWidgetsEffects,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            initWidgetsEffects();
            setupDropdownSyncOnOpen();
            setupDelegatedListeners();
        });
    } else {
        initWidgetsEffects();
        setupDropdownSyncOnOpen();
        setupDelegatedListeners();
    }

    document.addEventListener("htmx:afterSwap", () => {
        initWidgetsEffects();
    });
    document.addEventListener("htmx:afterSettle", () => {
        initWidgetsEffects();
    });
})();
