/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-resize-badge.js
 * @description Real-time interactive dimensions indicator badge for GridStack widgets resizing.
 * Displays live column × row grid dimensions (e.g. 4 × 4) and layout division hint during resize.
 * @module Engine/Grid
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Resolves human-friendly layout fraction hint for 12-column grid.
     *
     * @param {number} width Grid width in columns.
     * @returns {string} Layout hint label.
     */
    function getGridHint(width) {
        if (width === 4) {
            return __t("· 1/3 width");
        }
        if (width === 6) {
            return __t("· 1/2 width");
        }
        if (width === 8) {
            return __t("· 2/3 width");
        }
        if (width === 3) {
            return __t("· 1/4 width");
        }
        if (width === 12) {
            return __t("· full width");
        }
        return "";
    }

    /**
     * Resolves DOM element from element, event or gridstack node target.
     *
     * @param {HTMLElement|Event|object} target Event target or element.
     * @returns {HTMLElement|null} Resolved element.
     */
    function resolveElement(target) {
        if (!target) {
            return null;
        }
        if (target instanceof HTMLElement) {
            return target.closest(".grid-stack-item") || target;
        }
        if (target.el instanceof HTMLElement) {
            return target.el.closest(".grid-stack-item") || target.el;
        }
        if (target.target instanceof HTMLElement) {
            return target.target.closest(".grid-stack-item") || target.target;
        }
        return null;
    }

    /**
     * Extracts active width and height for a gridstack item or placeholder.
     *
     * @param {HTMLElement} el GridStack item element.
     * @returns {{w: number, h: number}} Active dimensions.
     */
    function getActiveDimensions(el) {
        if (!el) {
            return { w: 12, h: 6 };
        }

        const gridContainer = el.closest(".grid-stack");
        const placeholder = gridContainer ? gridContainer.querySelector(".grid-stack-placeholder") : null;

        const pw = placeholder
            ? (placeholder.gridstackNode?.w ?? Number.parseInt(placeholder.getAttribute("gs-w") || "0", 10))
            : 0;
        const ph = placeholder
            ? (placeholder.gridstackNode?.h ?? Number.parseInt(placeholder.getAttribute("gs-h") || "0", 10))
            : 0;

        if (pw > 0 && ph > 0) {
            return { w: pw, h: ph };
        }

        const node = el.gridstackNode;
        const w = node?.w ?? Number.parseInt(el.getAttribute("gs-w") || "12", 10);
        const h = node?.h ?? Number.parseInt(el.getAttribute("gs-h") || "6", 10);

        return { w, h };
    }

    /**
     * Displays or updates the floating dimensions badge on the resizing tile.
     *
     * @param {HTMLElement|Event|object} target Resizing GridStack item element or event.
     */
    function show(target) {
        const el = resolveElement(target);
        if (!el || typeof el.querySelector !== "function") {
            return;
        }

        const { w, h } = getActiveDimensions(el);
        const hint = getGridHint(w);

        let badge = el.querySelector(".gridstack-resize-badge");
        if (!badge) {
            badge = document.createElement("div");
            badge.className = "gridstack-resize-badge";
            badge.setAttribute("role", "status");
            badge.setAttribute("aria-live", "polite");
            el.appendChild(badge);
        }

        const safeHint = hint ? hint.replaceAll("<", "&lt;") : "";
        const hintHtml = safeHint ? `<span class="gridstack-resize-badge__hint">${safeHint}</span>` : "";
        badge.classList.remove("gridstack-resize-badge--fade");
        badge.innerHTML = `
            <i class="bi bi-aspect-ratio text-info" aria-hidden="true"></i>
            <span class="gridstack-resize-badge__dim">${Number(w)} × ${Number(h)}</span>
            ${hintHtml}
        `;
    }

    /**
     * Hides and removes the floating dimensions badge once resizing stops.
     *
     * @param {HTMLElement|Event|object} target Target GridStack item element or event.
     */
    function hide(target) {
        const el = resolveElement(target);
        if (!el || typeof el.querySelector !== "function") {
            hideAll();
            return;
        }

        const badge = el.querySelector(".gridstack-resize-badge");
        if (!badge) {
            return;
        }

        badge.classList.add("gridstack-resize-badge--fade");
        setTimeout(() => {
            if (badge.parentNode) {
                badge.remove();
            }
        }, 150);
    }

    /**
     * Removes any orphaned badges from the entire document.
     */
    function hideAll() {
        const badges = document.querySelectorAll(".gridstack-resize-badge");
        badges.forEach((b) => b.remove());
    }

    // Safety fallback: Clean up badges on pointer/mouse release anywhere in window
    globalThis.addEventListener("pointerup", hideAll, { passive: true });
    globalThis.addEventListener("mouseup", hideAll, { passive: true });

    globalThis.AmmonlyGridResizeBadge = {
        show,
        hide,
        hideAll
    };
})();
