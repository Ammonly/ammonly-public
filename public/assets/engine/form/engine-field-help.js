/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-field-help.js
 * @description Dynamic Bootstrap Tooltip initializer for field HTML descriptions and help guidance.
 * @module Engine/Form/FieldHelp
 */

(function () {
    /**
     * Initializes Bootstrap tooltips on all field help icons.
     *
     * @param {ParentNode} [root=document] Root container to search within.
     */
    function initFieldHelpTooltips(root) {
        if (typeof globalThis.bootstrap === "undefined" || !globalThis.bootstrap.Tooltip) {
            return;
        }

        const scope = root && typeof root.querySelectorAll === "function" ? root : document;
        const selector = ".engine-field-help-icon, [data-bs-custom-class=\"engine-field-tooltip\"]";
        const helpIcons = scope.querySelectorAll(selector);

        helpIcons.forEach(function (iconEl) {
            if (iconEl._fieldHelpInit) {
                return;
            }
            iconEl._fieldHelpInit = true;

            const customClass = iconEl.getAttribute("data-bs-custom-class") || "engine-field-tooltip";
            const tip = globalThis.bootstrap.Tooltip.getOrCreateInstance(iconEl, {
                html: true,
                sanitize: true,
                customClass: customClass,
                boundary: "clippingParents",
                container: "body"
            });

            iconEl.addEventListener("show.bs.tooltip", function () {
                const tipEl = typeof tip.getTipElement === "function" ? tip.getTipElement() : null;
                if (tipEl) {
                    tipEl.classList.add("engine-field-tooltip");
                    const inner = tipEl.querySelector(".tooltip-inner");
                    if (inner) {
                        inner.style.textAlign = "left";
                    }
                }
            });

            // Prevent header sorting or label toggling when clicking the help icon
            iconEl.addEventListener("click", function (evt) {
                evt.stopPropagation();
                if (evt.target && evt.target.tagName !== "A") {
                    evt.preventDefault();
                }
            });

            // Keyboard accessibility: toggle on Enter or Space
            iconEl.addEventListener("keydown", function (evt) {
                if (evt.key === "Enter" || evt.key === " ") {
                    evt.preventDefault();
                    evt.stopPropagation();
                    if (tip) {
                        tip.toggle();
                    }
                }
            });
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", function () {
            initFieldHelpTooltips(document);
        });
    } else {
        initFieldHelpTooltips(document);
    }

    // Dynamic HTMX swap & partial rendering re-initialization
    if (document.body) {
        document.body.addEventListener("htmx:afterSwap", function (evt) {
            const target = evt.detail && evt.detail.target ? evt.detail.target : document;
            initFieldHelpTooltips(target);
        });

        document.body.addEventListener("htmx:afterOnLoad", function (evt) {
            const elt = evt.detail && evt.detail.elt ? evt.detail.elt : document;
            initFieldHelpTooltips(elt);
        });
    }

    // Modal & offcanvas opening re-initialization
    document.addEventListener("shown.bs.modal", function (evt) {
        initFieldHelpTooltips(evt.target);
    });

    document.addEventListener("shown.bs.offcanvas", function (evt) {
        initFieldHelpTooltips(evt.target);
    });

    globalThis.initFieldHelpTooltips = initFieldHelpTooltips;
})();
