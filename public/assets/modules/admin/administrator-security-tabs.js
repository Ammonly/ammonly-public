/**
 * For full copyright and license information, please see the LICENSE.md file.
 *
 * @file public/assets/modules/admin/administrator-security-tabs.js
 * @description Interactive Leaflet map controller and security tabs coordinator for administrator records.
 */

(function () {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const TILE_LIGHT_FALLBACK = globalThis.ammonlyMapConfig?.tileUrlLight
        || globalThis.ammonlyMapConfig?.tileUrl
        || "";
    const TILE_DARK_FALLBACK = globalThis.ammonlyMapConfig?.tileUrlDark
        || globalThis.ammonlyMapConfig?.tileUrl
        || "";

    let mapInstance = null;
    let tileLayerInstance = null;
    let markersGroup = null;
    const markersMap = new Map();
    let currentTileUrlLight = TILE_LIGHT_FALLBACK;
    let currentTileUrlDark = TILE_DARK_FALLBACK;

    /**
     * Determines whether the document is currently in dark mode.
     *
     * @returns {boolean} True if dark theme is active.
     */
    function isDarkMode() {
        const theme = document.documentElement.dataset.bsTheme
            || document.body.dataset.bsTheme
            || globalThis.localStorage?.getItem("ammonly-theme")
            || globalThis.localStorage?.getItem("tablerTheme");
        return theme === "dark";
    }

    /**
     * Escapes HTML entities to prevent XSS.
     *
     * @param {string} str Untrusted string.
     * @returns {string} Sanitized string.
     */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /**
     * Creates an HTML popup content string for a login location.
     *
     * @param {object} loc Location data object.
     * @returns {string} Safe HTML string.
     */
    function createPopupContent(loc) {
        const ip = escapeHtml(loc.ip_address || "—");
        const city = escapeHtml(loc.city_name || "Lokalny");
        const country = escapeHtml(loc.country_name || "Polska");
        const total = Number.parseInt(loc.total_logins || "0", 10);
        const success = Number.parseInt(loc.success_count || "0", 10);
        const failed = Number.parseInt(loc.failed_count || "0", 10);
        const lastLogin = escapeHtml(loc.last_login_at || "—");

        return (
            '<div class="admin-map-popup-body">' +
            '<div class="fw-bold text-body fs-6 mb-1">' + city + ", " + country + "</div>" +
            '<div class="text-secondary small font-monospace mb-2">' + ip + "</div>" +
            '<div class="d-flex align-items-center gap-2 mb-1">' +
            '<span class="badge bg-success-subtle text-success">' + __t("Success:") + ' ' + success + "</span>" +
            (failed > 0
                ? '<span class="badge bg-danger-subtle text-danger">' + __t("Errors:") + ' ' + failed + "</span>"
                : "") +
            '<span class="badge bg-secondary-subtle text-secondary">' + __t("Total:") + ' ' + total + "</span>" +
            "</div>" +
            '<div class="text-secondary small mt-1">' +
            __t("Last login:") + " <strong class=\"text-body\">" + lastLogin + "</strong>" +
            "</div>" +
            "</div>"
        );
    }

    /**
     * Initializes the Leaflet map on the canvas.
     */
    function initLoginMap() {
        const canvas = document.getElementById("admin-login-map-canvas");
        if (!canvas) {
            return;
        }

        if (typeof globalThis.L === "undefined") {
            setTimeout(initLoginMap, 150);
            return;
        }

        // Clean up previous instance if canvas reloaded via HTMX
        if (mapInstance) {
            mapInstance.remove();
            mapInstance = null;
            tileLayerInstance = null;
            markersGroup = null;
            markersMap.clear();
        }

        const rawPoints = canvas.getAttribute("data-points");
        let points = [];
        if (rawPoints) {
            try {
                points = JSON.parse(rawPoints);
            } catch {
                points = [];
            }
        }

        // Default center on Warsaw
        const defaultCenter = [52.2297, 21.0122];
        const defaultZoom = points.length > 0 ? 5 : 6;

        mapInstance = globalThis.L.map(canvas, {
            center: defaultCenter,
            zoom: defaultZoom,
            zoomControl: true,
        });

        const tileUrlLightAttr = canvas.getAttribute("data-tile-url");
        const tileUrlDarkAttr = canvas.getAttribute("data-tile-dark-url");
        if (tileUrlLightAttr) {
            currentTileUrlLight = tileUrlLightAttr;
        }
        if (tileUrlDarkAttr) {
            currentTileUrlDark = tileUrlDarkAttr;
        }

        const dark = isDarkMode();
        const tileUrl = dark ? currentTileUrlDark : currentTileUrlLight;
        if (tileUrl) {
            tileLayerInstance = globalThis.L.tileLayer(tileUrl, {
                maxZoom: 18,
                subdomains: ["a", "b", "c"],
                attribution: '&copy; Ammonly Map Engine',
            }).addTo(mapInstance);
        }

        markersGroup = globalThis.L.featureGroup().addTo(mapInstance);

        const COLOR_MAP = {
            success: "#2fb344",
            danger:  "#d63939",
            warning: "#f59f00",
        };

        points.forEach((loc) => {
            const lat = Number.parseFloat(loc.latitude);
            const lon = Number.parseFloat(loc.longitude);
            if (Number.isNaN(lat) || Number.isNaN(lon)) {
                return;
            }

            const status = loc.marker_status || "success";
            const color = COLOR_MAP[status] || "#206bc4";

            const marker = globalThis.L.circleMarker([lat, lon], {
                radius: 8,
                fillColor: color,
                color: "#ffffff",
                weight: 2,
                opacity: 1,
                fillOpacity: 0.85,
            });

            marker.bindPopup(createPopupContent(loc), {
                className: "admin-map-marker-popup",
            });

            markersGroup.addLayer(marker);
            if (loc.ip_address) {
                markersMap.set(String(loc.ip_address), marker);
            }
        });

        if (markersGroup.getLayers().length > 0) {
            mapInstance.fitBounds(markersGroup.getBounds(), {
                padding: [40, 40],
                maxZoom: 13,
            });
        }
    }

    /**
     * Binds focus and fit bounds events via event delegation.
     */
    function bindTableActions() {
        document.addEventListener("click", function (event) {
            const fitBtn = event.target.closest("#btn-admin-map-fit-bounds");
            if (fitBtn) {
                if (mapInstance && markersGroup && markersGroup.getLayers().length > 0) {
                    mapInstance.fitBounds(markersGroup.getBounds(), {
                        padding: [40, 40],
                        maxZoom: 13,
                    });
                }
                return;
            }

            const focusBtn = event.target.closest(".btn-focus-map-marker");
            if (!focusBtn) {
                return;
            }

            const ip = focusBtn.getAttribute("data-ip");
            const lat = Number.parseFloat(focusBtn.getAttribute("data-lat") || "");
            const lon = Number.parseFloat(focusBtn.getAttribute("data-lon") || "");

            if (mapInstance && !Number.isNaN(lat) && !Number.isNaN(lon)) {
                mapInstance.setView([lat, lon], 12);
                if (ip && markersMap.has(ip)) {
                    markersMap.get(ip).openPopup();
                }
            }
        });
    }

    /**
     * Refreshes login map layout and triggers HTMX stream load if needed.
     */
    function refreshLoginMapLayout() {
        const stream = document.querySelector('[id^="admin-login-map-stream-"]');
        if (stream && stream.querySelector(".spinner-border") && globalThis.htmx) {
            const getUrl = stream.getAttribute("hx-get");
            if (getUrl) {
                globalThis.htmx.ajax("GET", getUrl, { target: stream, swap: "innerHTML" });
            }
        }
        setTimeout(function () {
            if (!mapInstance) {
                initLoginMap();
            } else {
                mapInstance.invalidateSize();
                if (markersGroup && markersGroup.getLayers().length > 0) {
                    mapInstance.fitBounds(markersGroup.getBounds(), {
                        padding: [40, 40],
                        maxZoom: 13,
                    });
                }
            }
        }, 120);
    }

    /**
     * Handles tab show event to invalidate map size and reload if stuck.
     */
    document.addEventListener("shown.bs.tab", function (event) {
        const targetId = event.target ? event.target.id : "";
        if (targetId === "tab-btn-login_map") {
            refreshLoginMapLayout();
        }
    });

    document.addEventListener("extension-tab:shown", function (event) {
        if (event.detail && event.detail.targetId === "login_map") {
            refreshLoginMapLayout();
        }
    });

    /**
     * Re-initializes map after HTMX content swap.
     */
    function handleHtmxMapEvent(event) {
        const target = event.detail ? event.detail.target : null;
        if (target && target.querySelector("#admin-login-map-canvas")) {
            initLoginMap();
        }
    }

    document.addEventListener("htmx:afterOnLoad", handleHtmxMapEvent);
    document.addEventListener("htmx:afterSwap", handleHtmxMapEvent);
    document.addEventListener("htmx:afterSettle", handleHtmxMapEvent);

    let themeObserverObserved = false;
    const themeObserver = new MutationObserver(function () {
        if (!mapInstance || !tileLayerInstance) {
            return;
        }
        const dark = isDarkMode();
        const newUrl = dark ? currentTileUrlDark : currentTileUrlLight;
        tileLayerInstance.setUrl(newUrl);
    });
    function ensureThemeObserver() {
        if (!themeObserverObserved && document.documentElement) {
            themeObserver.observe(document.documentElement, {
                attributes: true,
                attributeFilter: ["data-bs-theme"],
            });
            themeObserverObserved = true;
        }
    }
    ensureThemeObserver();

    document.addEventListener?.("htmx:beforeCleanupElement", function (event) {
        const elt = event?.detail?.elt || event?.target;
        if (elt && (elt.id === "admin-login-map-canvas" || elt.querySelector?.("#admin-login-map-canvas"))) {
            themeObserver.disconnect();
            themeObserverObserved = false;
        }
    });

    document.addEventListener("DOMContentLoaded", function () {
        ensureThemeObserver();
        initLoginMap();
        bindTableActions();
    });
})();
