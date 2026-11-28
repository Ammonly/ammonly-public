/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map Icons & Utilities
 *
 * Provides Leaflet custom pin icons, cluster bubbles, numbered trip pins, HTML escaping,
 * and dark theme detection for Ammonly Maps.
 *
 * @package App\Modules\Map
 */

(function () {
    /**
     * Safely escapes HTML special characters.
     *
     * @param {string} str Input string.
     * @returns {string} Escaped HTML string.
     */
    function escapeHtml(str) {
        if (typeof globalThis.AmmonlyUtils?.escapeHtml === "function") {
            return globalThis.AmmonlyUtils.escapeHtml(str);
        }
        return String(str ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    /**
     * Detects if the current application context prefers dark mode.
     *
     * @returns {boolean} True if dark mode is active.
     */
    function isCurrentThemeDark() {
        const stored = globalThis.localStorage.getItem("ammonly-map-theme");
        if (stored === "dark") {
            return true;
        }
        if (stored === "light") {
            return false;
        }
        return document.documentElement.dataset.bsTheme === "dark";
    }

    /**
     * Creates a custom Ammonly map marker DivIcon.
     *
     * @param {string} type Icon type descriptor ('company' | 'active' | 'auth_success' | 'auth_danger').
     * @returns {Object} Leaflet DivIcon instance.
     */
    function createCustomIcon(type) {
        let cls = "ammonly-map-pin--company";
        let iconCls = "bi-geo-alt-fill";

        if (type === "active") {
            cls = "ammonly-map-pin--active";
            iconCls = "bi-building-fill";
        } else if (type === "auth_success") {
            cls = "ammonly-map-pin--success";
            iconCls = "bi-shield-check";
        } else if (type === "auth_danger") {
            cls = "ammonly-map-pin--danger";
            iconCls = "bi-shield-x";
        }

        return globalThis.L.divIcon({
            className: "ammonly-custom-pin-wrapper",
            html: `<div class="ammonly-map-pin ${cls}"><i class="bi ${iconCls} ammonly-map-pin__icon"></i></div>`,
            iconSize: [32, 32],
            iconAnchor: [16, 32],
            popupAnchor: [0, -32],
        });
    }

    /**
     * Creates a cluster bubble DivIcon displaying point count.
     *
     * @param {number} count Number of clustered items.
     * @returns {Object} Leaflet DivIcon instance.
     */
    function createClusterIcon(count) {
        return globalThis.L.divIcon({
            className: "ammonly-custom-cluster-wrapper",
            html: `<div class="ammonly-map-cluster-pin"><span>${count}</span></div>`,
            iconSize: [38, 38],
            iconAnchor: [19, 19],
        });
    }

    /**
     * Creates a numbered trip stop marker DivIcon.
     *
     * @param {number} number Stop index number (1-based).
     * @returns {Object} Leaflet DivIcon instance.
     */
    function createNumberedTripIcon(number) {
        return globalThis.L.divIcon({
            className: "ammonly-custom-pin-wrapper",
            html: `
                <div class="ammonly-map-pin ammonly-map-pin--trip">
                    <span class="ammonly-map-pin__number">${number}</span>
                </div>
            `,
            iconSize: [32, 32],
            iconAnchor: [16, 32],
            popupAnchor: [0, -32],
        });
    }

    globalThis.AmmonlyMapIcons = Object.freeze({
        escapeHtml,
        isCurrentThemeDark,
        createCustomIcon,
        createClusterIcon,
        createNumberedTripIcon,
    });
})();
