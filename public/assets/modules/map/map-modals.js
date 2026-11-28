/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map HTMX Modal Dialog Views
 *
 * Initializes and manages Leaflet preview maps rendered inside HTMX partial modals,
 * including single record hierarchy modals and multi-record batch view modals.
 *
 * @package App\Modules\Map
 */

(function () {
    const POLAND_CENTER = [52.0693, 19.4803];

    /**
     * Initializes individual record preview map instances inside modal dialogs.
     *
     * @param {boolean} isDark Dark mode flag.
     */
    function initRecordHierarchyModals(isDark) {
        const recordCanvases = document.querySelectorAll('[id^="modal-map-canvas-"]');
        recordCanvases.forEach((el) => {
            if (el.dataset.initialized === "1") {
                return;
            }
            el.dataset.initialized = "1";
            if (isDark) {
                el.classList.add("ammonly-map-canvas--dark", "ammonly-map--dark", "ammonly-map-theme--dark");
            }
            const tileLight = el.dataset.tileUrl || "";
            const tileDark = el.dataset.tileDarkUrl || tileLight;
            const tileUrl = isDark ? tileDark : tileLight;
            const lat = Number.parseFloat(el.dataset.lat || "52.0693");
            const lng = Number.parseFloat(el.dataset.lng || "19.4803");

            const modalMap = globalThis.L.map(el, {
                center: [lat, lng],
                zoom: 14,
                minZoom: 5,
                maxZoom: 18,
                zoomControl: true,
                attributionControl: false,
            });

            if (tileUrl !== "") {
                globalThis.L.tileLayer(tileUrl, { maxZoom: 18, minZoom: 5 }).addTo(modalMap);
            }

            const activeIcon = globalThis.AmmonlyMapIcons?.createCustomIcon("active");
            const marker = globalThis.L.marker([lat, lng], { icon: activeIcon }).addTo(modalMap);
            const recordName = el.dataset.name || "Location companies";
            const safeName = globalThis.AmmonlyMapIcons?.escapeHtml(recordName) || "";
            marker.bindPopup(`<strong>${safeName}</strong>`).openPopup();

            setTimeout(() => {
                modalMap.invalidateSize();
                modalMap.setView([lat, lng], 14);
            }, 250);
        });
    }

    /**
     * Renders single marker on batch selection map.
     *
     * @param {Object} batchMap Leaflet map instance.
     * @param {Object} r Record item.
     * @param {Array<[number, number]>} bounds Bounds accumulator.
     */
    function renderBatchRecordMarker(batchMap, r, bounds) {
        const rLat = Number.parseFloat(r.address_latitude);
        const rLng = Number.parseFloat(r.address_longitude);
        if (Number.isNaN(rLat) || Number.isNaN(rLng)) {
            return;
        }

        let iconTypee = "company";
        if (r.marker_type === "auth_log") {
            iconTypee = r.is_success ? "auth_success" : "auth_danger";
        }
        const icon = globalThis.AmmonlyMapIcons?.createCustomIcon(iconTypee);
        const m = globalThis.L.marker([rLat, rLng], { icon }).addTo(batchMap);
        const popupHtml = globalThis.AmmonlyMapClusters?.buildRecordPopupHtml(r) || "";
        m.bindPopup(popupHtml);
        bounds.push([rLat, rLng]);
    }

    /**
     * Initializes batch records selection map modal.
     *
     * @param {boolean} isDark Dark mode flag.
     */
    function initBatchSelectionModal(isDark) {
        const batchCanvas = document.getElementById("modal-map-batch-canvas");
        if (!batchCanvas || batchCanvas.dataset.initialized === "1") {
            return;
        }

        batchCanvas.dataset.initialized = "1";
        if (isDark) {
            batchCanvas.classList.add("ammonly-map-canvas--dark", "ammonly-map--dark", "ammonly-map-theme--dark");
        }
        const tileLight = batchCanvas.dataset.tileUrl || "";
        const tileDark = batchCanvas.dataset.tileDarkUrl || tileLight;
        const tileUrl = isDark ? tileDark : tileLight;

        const batchMap = globalThis.L.map(batchCanvas, {
            center: POLAND_CENTER,
            zoom: 7,
            minZoom: 5,
            maxZoom: 18,
            zoomControl: true,
            attributionControl: false,
        });

        const tileMaptilerUrl = isDark
            ? (batchCanvas.dataset.tileDarkMaptilerUrl || batchCanvas.dataset.tileMaptilerUrl || "")
            : (batchCanvas.dataset.tileMaptilerUrl || "");

        if (tileUrl !== "") {
            globalThis.L.tileLayer(tileUrl, { maxZoom: 18, minZoom: 2 }).addTo(batchMap);
        }
        if (tileMaptilerUrl !== "") {
            globalThis.L.tileLayer(tileMaptilerUrl, { maxZoom: 18, minZoom: 2 }).addTo(batchMap);
        }

        let records = [];
        try {
            records = batchCanvas.dataset.records ? JSON.parse(batchCanvas.dataset.records) : [];
        } catch {
            records = [];
        }

        const bounds = [];
        records.forEach((r) => renderBatchRecordMarker(batchMap, r, bounds));

        setTimeout(() => {
            batchMap.invalidateSize();
            if (bounds.length > 0) {
                batchMap.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
            }
        }, 250);
    }

    /**
     * Initializes interactive maps rendered inside HTMX partial modals.
     */
    function initModalMaps() {
        if (globalThis.L === undefined) {
            return;
        }

        const isDark = globalThis.AmmonlyMapIcons?.isCurrentThemeDark() ?? false;
        initRecordHierarchyModals(isDark);
        initBatchSelectionModal(isDark);
    }

    globalThis.AmmonlyMapModals = Object.freeze({
        initRecordHierarchyModals,
        initBatchSelectionModal,
        initModalMaps,
    });
})();
