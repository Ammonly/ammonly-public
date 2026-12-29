/**
 * Ammonly Map Widget Engine.
 *
 * Client-side Leaflet GIS engine for Gridstack interactive map tiles and preview modal.
 * Supports clustering, responsive resizing via ResizeObserver, theme awareness, and record routing.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const DEFAULT_CENTER = [52.0693, 19.4803];
    const DEFAULT_TILE_URL = "";

    const mapInstances = new WeakMap();
    let previewMapInstance = null;

    /**
     * Determines whether the document is currently in dark mode.
     * @returns {boolean} True if dark theme is active.
     */
    function isDarkMode() {
        const theme = document.documentElement.dataset.bsTheme
            || globalThis.localStorage.getItem("ammonly-theme");
        return theme === "dark";
    }

    /**
     * Plots markers and cluster points on map instance.
     *
     * @param {object} map Leaflet map instance.
     * @param {object} markersLayer Leaflet layer group.
     * @param {Array<object>} points Array of coordinate points.
     */
    function plotPoints(map, markersLayer, points) {
        if (globalThis.AmmonlyMapPins) {
            globalThis.AmmonlyMapPins.plotPoints(map, markersLayer, points);
        }
    }
    function parseContainerMapData(containerEl, initialMapData) {
        if (initialMapData || !containerEl.dataset.mapData) {
            return initialMapData;
        }
        try {
            return JSON.parse(containerEl.dataset.mapData);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return null;
        }
    }

    function resolveMapTileUrl(el, dark) {
        const configuredLight = el.dataset.tileUrl
            || globalThis.ammonlyMapConfig?.tileUrl
            || DEFAULT_TILE_URL;
        const configuredDark = el.dataset.tileDarkUrl
            || globalThis.ammonlyMapConfig?.tileDarkUrl
            || configuredLight;
        return (dark ? configuredDark : configuredLight).trim();
    }

    function fitMapToPointsBounds(map, points) {
        if (points.length <= 1) {
            return;
        }
        const validBounds = points
            .map((p) => [p.latitude, p.longitude])
            .filter(([lt, lg]) => lt !== 0 && lg !== 0);
        if (validBounds.length > 0) {
            map.fitBounds(validBounds, { padding: [25, 25], maxZoom: 14 });
        }
    }

    /**
     * Initializes a single map widget inside a GridStack tile container.
     *
     * @param {HTMLElement} containerEl Tile element containing the map.
     * @param {object|null} initialMapData Optional map data payload.
     * @returns {object|null} Initialized Leaflet map instance.
     */
    function initMap(containerEl, initialMapData = null) {
        if (!containerEl || !globalThis.L) {
            return null;
        }

        if (mapInstances.has(containerEl)) {
            return mapInstances.get(containerEl);
        }

        const mapData = parseContainerMapData(containerEl, initialMapData);
        const centerLat = mapData?.center?.latitude || DEFAULT_CENTER[0];
        const centerLng = mapData?.center?.longitude || DEFAULT_CENTER[1];
        const initialZoom = mapData?.zoom || 6;
        const dark = isDarkMode();
        const tileUrl = resolveMapTileUrl(containerEl, dark);

        if (!tileUrl) {
            const dom = globalThis.AmmonlyDom;
            containerEl.classList.add("map-widget-unconfigured-mockup");
            dom.setChildren(containerEl, [
                dom.el("div", "card shadow-sm border-secondary-subtle p-3 mw-sm", [
                    dom.el("div", "mb-2", [
                        dom.el("span", "avatar avatar-md rounded-circle bg-warning-lt text-warning", [
                            dom.icon("bi bi-map fs-3"),
                        ]),
                    ]),
                    dom.el("div", "fw-semibold text-body small mb-1", [__t("Map is not configured")]),
                    dom.el("div", "text-secondary small", [
                        __t("Configure a map tile server or provider API key in system settings."),
                    ]),
                ]),
            ]);
            return null;
        }

        if (dark) {
            containerEl.classList.add("ammonly-map-canvas--dark");
        }

        const map = globalThis.L.map(containerEl, {
            center: [centerLat, centerLng],
            zoom: initialZoom,
            minZoom: 3,
            maxZoom: 18,
            zoomControl: true,
            attributionControl: false,
        });

        globalThis.L.tileLayer(tileUrl, {
            maxZoom: 18,
            minZoom: 2,
            subdomains: ["a", "b", "c"],
        }).addTo(map);

        const markersLayer = globalThis.L.layerGroup().addTo(map);
        let currentPoints = mapData?.points || [];

        plotPoints(map, markersLayer, currentPoints);
        map.on("zoomend", () => plotPoints(map, markersLayer, currentPoints));
        fitMapToPointsBounds(map, currentPoints);

        const resizeObserver = globalThis.ResizeObserver
            ? new ResizeObserver(() => map.invalidateSize())
            : null;
        resizeObserver?.observe(containerEl);

        mapInstances.set(containerEl, {
            map,
            markersLayer,
            observer: resizeObserver,
            updatePoints: (newPoints) => {
                currentPoints = Array.isArray(newPoints) ? newPoints : [];
                plotPoints(map, markersLayer, currentPoints);
            },
        });

        setTimeout(() => map.invalidateSize(), 150);
        return map;
    }

    /**
     * Initializes all map widgets found within the given parent element.
     *
     * @param {HTMLElement|Document} rootElement Search container root.
     */
    function initAllMaps(rootElement = document) {
        if (!globalThis.L) {
            return;
        }

        const containers = rootElement.querySelectorAll(".map-widget-container");
        containers.forEach((container) => {
            initMap(container);
        });

        initRefreshButtons(rootElement);
    }

    /**
     * Attaches click handlers to widget refresh buttons.
     *
     * @param {HTMLElement|Document} rootElement Container root.
     */
    function initRefreshButtons(rootElement) {
        rootElement.querySelectorAll(".btn-refresh-map-widget:not([data-bound='1'])").forEach((btn) => {
            btn.dataset.bound = "1";
            btn.addEventListener("click", async () => {
                const relationId = btn.dataset.relationId;
                if (!relationId) {
                    return;
                }

                const icon = btn.querySelector("i");
                icon?.classList.add("spin");

                try {
                    const rawUrl = `/api/v1/engine/widgets/${encodeURIComponent(relationId)}/data`;
                    const url = globalThis.AmmonlyUtils.prefixPath(rawUrl);
                    const resp = await globalThis.AmmonlyApiClient.raw(url, {
                        headers: { Accept: "application/json" },
                    });
                    if (!resp.ok) {
                        return;
                    }

                    const json = await resp.json();
                    if (!json.status || !json.data?.map_data) {
                        return;
                    }

                    const mapData = json.data.map_data;
                    const container = document.getElementById(`map-container-${relationId}`);
                    if (container && mapInstances.has(container)) {
                        const entry = mapInstances.get(container);
                        entry.updatePoints(mapData.points || []);
                    }

                    const badge = document.getElementById(`widget-map-count-${relationId}`);
                    if (badge) {
                        badge.textContent = String(mapData.total_count ?? (mapData.points?.length || 0));
                    }
                } catch (err) {
                    console.error("[MapWidgetEngine] Failed to refresh widget data:", err);
                } finally {
                    icon?.classList.remove("spin");
                }
            });
        });
    }

    /**
     * Forces map layout recalculation for a container after resize.
     *
     * @param {HTMLElement} containerEl Container element.
     */
    function resizeMap(containerEl) {
        if (mapInstances.has(containerEl)) {
            const entry = mapInstances.get(containerEl);
            entry.map.invalidateSize();
        }
    }

    /**
     * Renders or updates live map preview in the widget wizard modal.
     *
     * @param {HTMLElement} canvasEl Canvas container element.
     * @param {object} mapData Mapped data object.
     */
    function renderPreviewMap(canvasEl, mapData) {
        if (!canvasEl || !globalThis.L) {
            return;
        }

        if (previewMapInstance) {
            previewMapInstance.remove();
            previewMapInstance = null;
        }

        clearDomNode(canvasEl);
        canvasEl.classList.add("modal-widget-map-preview");

        const centerLat = mapData?.center?.latitude || DEFAULT_CENTER[0];
        const centerLng = mapData?.center?.longitude || DEFAULT_CENTER[1];
        const initialZoom = mapData?.zoom || 6;
        const dark = isDarkMode();

        previewMapInstance = globalThis.L.map(canvasEl, {
            center: [centerLat, centerLng],
            zoom: initialZoom,
            minZoom: 3,
            maxZoom: 18,
            zoomControl: true,
            attributionControl: false,
        });

        const configuredLight = canvasEl.dataset.tileUrl
            || globalThis.ammonlyMapConfig?.tileUrl
            || DEFAULT_TILE_URL;
        const configuredDark = canvasEl.dataset.tileDarkUrl
            || globalThis.ammonlyMapConfig?.tileDarkUrl
            || configuredLight;
        const tileUrl = dark ? configuredDark : configuredLight;
        if (tileUrl) {
            globalThis.L.tileLayer(tileUrl, {
                maxZoom: 18,
                minZoom: 2,
                subdomains: ["a", "b", "c"],
            }).addTo(previewMapInstance);
        }

        const markersLayer = globalThis.L.layerGroup().addTo(previewMapInstance);
        const points = mapData?.points || [];

        plotPoints(previewMapInstance, markersLayer, points);

        if (points.length > 1) {
            const validBounds = points
                .map((p) => [p.latitude, p.longitude])
                .filter(([lt, lg]) => lt !== 0 && lg !== 0);
            if (validBounds.length > 0) {
                previewMapInstance.fitBounds(validBounds, { padding: [25, 25], maxZoom: 14 });
            }
        }

        setTimeout(() => {
            previewMapInstance?.invalidateSize();
        }, 120);
    }

    function cleanupMapSubtree(target) {
        if (!target) return;
        const containers = [
            ...(target.classList?.contains("map-widget-container") ? [target] : []),
            ...(typeof target.querySelectorAll === "function"
                ? target.querySelectorAll(".map-widget-container")
                : []),
        ];
        for (const el of containers) {
            const entry = mapInstances.get(el);
            if (!entry) continue;
            entry.observer?.disconnect();
            entry.map?.remove?.();
            mapInstances.delete(el);
        }
    }

    if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
        document.addEventListener("htmx:beforeCleanupElement", (event) => {
            cleanupMapSubtree(event?.detail?.elt || event?.target);
        });
    }

    root.AmmonlyMapWidgetEngine = {
        initMap,
        initAllMaps,
        resizeMap,
        renderPreviewMap,
        cleanupMapSubtree,
    };
})(globalThis);
