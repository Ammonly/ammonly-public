/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map Routing & Address Geocoding
 *
 * Handles address search, geocoding coordinates resolution, point focusing,
 * and two-point (A -> B) driving route calculation and polyline rendering.
 *
 * @package App\Modules\Map
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => (globalThis.AmmonlyMapIcons?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(s)
        ?? String(s ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;").replaceAll('"', "&quot;");
    const notify = (msg, type = "warning") => {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(msg, type);
        } else {
            console.warn(msg);
        }
    };
    /**
     * Resolves geocoded point for an address string or lat,lon pair.
     *
     * @param {string} query Address string or coordinates.
     * @returns {Promise<{latitude: number, longitude: number}|null>} Geocoded point.
     */
    async function resolveAddressCoordinates(query) {
        const parts = query.split(",");
        if (parts.length === 2) {
            const p0 = Number.parseFloat(parts[0]);
            const p1 = Number.parseFloat(parts[1]);
            if (!Number.isNaN(p0) && !Number.isNaN(p1) && p0 > 45 && p0 < 56 && p1 > 12 && p1 < 26) {
                return { latitude: p0, longitude: p1 };
            }
        }

        const resp = await globalThis.AmmonlyApiClient.raw(
            `/api/v1/maps/geocode?q=${encodeURIComponent(query)}&limit=1`);
        if (!resp.ok) {
            return null;
        }
        const data = await resp.json();
        return data.results && data.results.length > 0 ? data.results[0] : null;
    }

    /**
     * Focuses map on coordinates and places marker.
     *
     * @param {Object} state Map state reference.
     * @param {number} lat Latitude.
     * @param {number} lon Longitude.
     * @param {string} label Title label.
     * @param {string} address Address subtitle.
     */
    function focusPoint(state, lat, lon, label, address) {
        if (!state.map) {
            return;
        }
        state.map.setView([lat, lon], 14);
        state.markersLayer.clearLayers();

        const icons = globalThis.AmmonlyMapIcons;
        const icon = icons.createCustomIcon("company");
        const marker = globalThis.L.marker([lat, lon], { icon }).addTo(state.markersLayer);
        const safeTitle = escapeHtml(label);
        const safeAddr = escapeHtml(address);
        marker.bindPopup(`<strong>${safeTitle}</strong><br><small>${safeAddr}</small>`).openPopup();
    }

    /**
     * Renders search results items in the sidebar.
     *
     * @param {Object} state Map state reference.
     * @param {Array} results Search results array.
     * @param {HTMLElement} container Container element.
     */
    function renderSearchResults(state, results, container) {
        clearDomNode(container);
        if (results.length === 0) {
            container.innerHTML = '<li class="text-muted small p-2">' + __t("No results found.") + '</li>';
            return;
        }

        results.forEach((item) => {
            const li = document.createElement("li");
            li.className = "ammonly-search-result-item";
            li.innerHTML = `
                <div class="ammonly-search-result-item__title">${escapeHtml(item.label)}</div>
                <div class="ammonly-search-result-item__desc">${escapeHtml(item.address)}</div>
            `;
            li.addEventListener("click", () => {
                focusPoint(state, item.latitude, item.longitude, item.label, item.address);
            });
            container.appendChild(li);
        });
    }

    /**
     * Initializes geocoding address search.
     *
     * @param {Object} state Map state reference.
     */
    function initSearch(state) {
        const searchInput = document.getElementById("map-search-input");
        const resultsList = document.getElementById("map-search-results");
        if (!searchInput || !resultsList) {
            return;
        }

        let debounceTimer = null;
        searchInput.addEventListener("input", () => {
            clearTimeout(debounceTimer);
            const query = searchInput.value.trim();
            if (query.length < 3) {
                clearDomNode(resultsList);
                return;
            }

            debounceTimer = setTimeout(async () => {
                try {
                    const resp = await globalThis.AmmonlyApiClient.raw(
                        `/api/v1/maps/geocode?q=${encodeURIComponent(query)}`);
                    if (!resp.ok) {
                        return;
                    }
                    const data = await resp.json();
                    renderSearchResults(state, data.results || [], resultsList);
                } catch (err) {
                    console.error("Geocoding failed:", err);
                }
            }, 300);
        });
    }

    /**
     * Renders route polyline, markers, and maneuver steps.
     *
     * @param {Object} state Map state reference.
     * @param {Object} route Route data object.
     * @param {HTMLElement|null} summaryEl Summary panel element.
     * @param {HTMLElement|null} stepsEl Steps list element.
     * @param {Object} layer Target Leaflet layer group.
     * @param {string} strokeColor Polyline stroke color.
     */
    function renderRoute(state, route, summaryEl, stepsEl, layer, strokeColor) {
        if (!state.map || !route) {
            return;
        }
        layer.clearLayers();

        const routeGeometry = route.geometryGeoJson || route.geometry;
        if (routeGeometry) {
            const geoJsonLayer = globalThis.L.geoJSON(routeGeometry, {
                style: {
                    color: strokeColor || "#206bc4",
                    weight: 5,
                    opacity: 0.85,
                },
            }).addTo(layer);
            state.map.fitBounds(geoJsonLayer.getBounds(), { padding: [40, 40] });
        }

        if (summaryEl) {
            summaryEl.classList.remove("d-none");
            const distKm = (route.distanceMeters / 1000).toFixed(1);
            const durMin = Math.round(route.durationSeconds / 60);
            const distVal = summaryEl.querySelector(".ammonly-route-dist-val");
            const timeVal = summaryEl.querySelector(".ammonly-route-time-val");
            if (distVal) {
                distVal.textContent = `${distKm} km`;
            }
            if (timeVal) {
                timeVal.textContent = `${durMin} min`;
            }
        }

        if (stepsEl && Array.isArray(route.steps)) {
            clearDomNode(stepsEl);
            route.steps.forEach((step) => {
                const li = document.createElement("li");
                li.className = "ammonly-route-step";
                const distM = Math.round(step.distanceMeters);
                li.innerHTML = `
                    <i class="bi bi-arrow-up-circle-fill ammonly-route-step__icon"></i>
                    <div class="ammonly-route-step__info">
                        <div>${escapeHtml(step.instruction)}</div>
                        <div class="ammonly-route-step__meta">${Number(distM)} m</div>
                    </div>
                `;
                stepsEl.appendChild(li);
            });
        }
    }

    /**
     * Executes route calculation request between origin and destination.
     *
     * @param {Object} state Map state reference.
     * @param {string} originVal Origin input value.
     * @param {string} destVal Destination input value.
     * @param {HTMLElement} summaryEl Summary panel.
     * @param {HTMLElement} stepsEl Steps list.
     */
    async function calculateRoute(state, originVal, destVal, summaryEl, stepsEl) {
        const geoOrigin = await resolveAddressCoordinates(originVal);
        const geoDest = await resolveAddressCoordinates(destVal);

        if (!geoOrigin || !geoDest) {
            notify(__t("Failed to locate one of the addresses."), "warning");
            return;
        }

        const url = `/api/v1/maps/route?origin=${geoOrigin.latitude},${geoOrigin.longitude}` +
                    `&destination=${geoDest.latitude},${geoDest.longitude}`;
        const resp = await globalThis.AmmonlyApiClient.raw(url);
        if (!resp.ok) {
            notify(__t("No available route."), "warning");
            return;
        }

        const data = await resp.json();
        renderRoute(state, data.route, summaryEl, stepsEl, state.routeLayer, "#206bc4");
    }

    /**
     * Initializes route calculation between two points (A -> B).
     *
     * @param {Object} state Map state reference.
     */
    function initRouting(state) {
        const btnCalc = document.getElementById("btn-calc-route");
        const originInput = document.getElementById("route-origin-input");
        const destInput = document.getElementById("route-dest-input");
        const summaryEl = document.getElementById("route-summary-panel");
        const stepsEl = document.getElementById("route-steps-list");

        if (!btnCalc || !originInput || !destInput) {
            return;
        }

        btnCalc.addEventListener("click", async () => {
            const originVal = originInput.value.trim();
            const destVal = destInput.value.trim();
            if (!originVal || !destVal) {
                notify(__t("Enter start and destination addresses."), "warning");
                return;
            }

            try {
                btnCalc.disabled = true;
                btnCalc.textContent = __t("Calculating...");
                await calculateRoute(state, originVal, destVal, summaryEl, stepsEl);
            } catch (err) {
                console.error("Routing error:", err);
                notify(__t("An error occurred while calculating the route."), "danger");
            } finally {
                btnCalc.disabled = false;
                btnCalc.textContent = __t("Calculate route");
            }
        });
    }

    globalThis.AmmonlyMapRouting = Object.freeze({
        resolveAddressCoordinates,
        focusPoint,
        renderSearchResults,
        initSearch,
        renderRoute,
        initRouting,
    });
})();
