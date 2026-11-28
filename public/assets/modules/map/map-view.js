/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Maps Engine - Front-end Map Coordinator
 *
 * Integrates Leaflet map canvas, controls, routing, trip optimization,
 * spatial clustering, and HTMX modal map listeners.
 *
 * @package App\Modules\Map
 */

(function () {
    const STATE = {
        map: null,
        tileLayer: null,
        tileLightUrl: "",
        tileDarkUrl: "",
        tileMaptilerLightUrl: "",
        tileMaptilerDarkUrl: "",
        tileMaptilerLayer: null,
        isDark: false,
        markersLayer: null,
        routeLayer: null,
        tripLayer: null,
        hierarchyLayer: null,
        plottedRecords: [],
        highlightId: 0,
        clusterHandlerBound: false,
    };

    /**
     * Initializes contextual data passed via URL query params or data attributes.
     *
     * @param {HTMLElement} mapEl Canvas container element.
     */
    async function initContextData(mapEl) {
        const module = mapEl.dataset.targetModule || "";
        const recordId = Number.parseInt(mapEl.dataset.targetId || "0", 10);
        const batchIdsStr = mapEl.dataset.batchIds || "";

        const urlParams = new URLSearchParams(globalThis.location.search);
        const isTripMode = urlParams.get("mode") === "trip";
        const clusters = globalThis.AmmonlyMapClusters;

        if (module && recordId > 0 && clusters) {
            await clusters.loadHierarchy(STATE, module, recordId);
        } else if (module && batchIdsStr && clusters) {
            await clusters.loadBatchPoints(STATE, module, batchIdsStr, isTripMode);
        }
    }

    /**
     * Configures initial map tile layer and dark styling.
     *
     * @param {HTMLElement} mapEl Canvas element.
     */
    function setupMapCanvasTheme(mapEl) {
        STATE.tileLightUrl = mapEl.dataset.tileUrl || "";
        STATE.tileDarkUrl = mapEl.dataset.tileDarkUrl || STATE.tileLightUrl;
        STATE.tileMaptilerLightUrl = mapEl.dataset.tileMaptilerUrl || "";
        STATE.tileMaptilerDarkUrl = mapEl.dataset.tileDarkMaptilerUrl || STATE.tileMaptilerLightUrl;
        STATE.isDark = globalThis.AmmonlyMapIcons?.isCurrentThemeDark() ?? false;

        if (STATE.isDark && mapEl) {
            mapEl.classList.add("ammonly-map-canvas--dark", "ammonly-map--dark");
            const parent = mapEl.closest(".ammonly-map-container");
            if (parent) {
                parent.classList.add("ammonly-map-container--dark", "ammonly-map-theme--dark");
            }
        }
    }

    /**
     * Instantiates Leaflet map and layer groups.
     *
     * @param {HTMLElement} mapEl Canvas element.
     */
    function createMapInstance(mapEl) {
        const defaultLat = Number.parseFloat(mapEl.dataset.defaultLat || "52.0693");
        const defaultLng = Number.parseFloat(mapEl.dataset.defaultLng || "19.4803");
        const defaultZoom = Number.parseInt(mapEl.dataset.defaultZoom || "7", 10);

        STATE.map = globalThis.L.map(mapEl, {
            center: [defaultLat, defaultLng],
            zoom: Math.max(defaultZoom, 6),
            minZoom: 2,
            maxZoom: 18,
            zoomControl: false,
            attributionControl: false,
        });

        const activeTileUrl = STATE.isDark ? STATE.tileDarkUrl : STATE.tileLightUrl;
        if (activeTileUrl !== "") {
            STATE.tileLayer = globalThis.L.tileLayer(activeTileUrl, {
                maxZoom: 18,
                minZoom: 2,
                updateWhenIdle: true,
                updateWhenZooming: false,
                keepBuffer: 8,
                updateInterval: 100,
            }).addTo(STATE.map);
        }

        STATE.markersLayer = globalThis.L.layerGroup().addTo(STATE.map);
        STATE.routeLayer = globalThis.L.layerGroup().addTo(STATE.map);
        STATE.tripLayer = globalThis.L.layerGroup().addTo(STATE.map);
        STATE.hierarchyLayer = globalThis.L.layerGroup().addTo(STATE.map);
    }

    /**
     * Initializes the interactive map instance and attaches module handlers.
     */
    function initMap() {
        const mapEl = document.getElementById("ammonly-map-canvas");
        if (!mapEl || globalThis.L === undefined) {
            return;
        }

        setupMapCanvasTheme(mapEl);
        createMapInstance(mapEl);

        const controls = globalThis.AmmonlyMapControls;
        const routing = globalThis.AmmonlyMapRouting;
        const trip = globalThis.AmmonlyMapTrip;

        if (controls) {
            STATE.map.on("moveend", () => controls.updateHybridTileLayer(STATE));
            controls.updateHybridTileLayer(STATE);
            controls.initMapControls(STATE);
            controls.initThemeToggle(STATE);
            controls.initTabs();
        }

        if (routing) {
            routing.initSearch(STATE);
            routing.initRouting(STATE);
        }

        if (trip) {
            trip.initTrip(STATE);
        }

        initContextData(mapEl);
    }

    /**
     * Delegates HTMX modal map initialization to modals module.
     */
    function handleModalMaps() {
        globalThis.AmmonlyMapModals?.initModalMaps();
    }

    document.addEventListener("DOMContentLoaded", initMap);
    document.addEventListener("DOMContentLoaded", handleModalMaps);
    document.addEventListener("htmx:afterOnLoad", handleModalMaps);
    document.addEventListener("htmx:afterSwap", handleModalMaps);
})();
