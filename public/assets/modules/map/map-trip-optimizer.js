/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map Multi-Stop Trip (TSP) Optimizer
 *
 * Handles commercial sales trip optimization across multiple waypoint stops,
 * TSP route rendering, numbered stop pins, GPX download, and Google Maps export.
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
    const escapeHtml = (v) => (globalThis.AmmonlyMapIcons?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(v)
        ?? String(v ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#39;");
    const notify = (msg, type = "warning") => {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(msg, type);
        } else {
            console.warn(msg);
        }
    };
    /**
     * Renders ordered waypoints list and map markers for trip stops.
     *
     * @param {Object} state Map state reference.
     * @param {Array} waypoints List of waypoints.
     * @param {HTMLElement|null} headingEl Heading element.
     * @param {HTMLElement|null} orderedList List element.
     * @returns {Array<{lat: number, lon: number, name: string}>} Ordered points list.
     */
    function renderTripOrderedStops(state, waypoints, headingEl, orderedList) {
        const pointsList = [];
        if (!headingEl || !orderedList) {
            return pointsList;
        }

        headingEl.classList.remove("d-none");
        clearDomNode(orderedList);
        const sorted = [...waypoints].sort((a, b) => {
            const idxA = typeof a.waypoint_index === "number" ? a.waypoint_index : 0;
            const idxB = typeof b.waypoint_index === "number" ? b.waypoint_index : 0;
            return idxA - idxB;
        });

        const icons = globalThis.AmmonlyMapIcons;
        sorted.forEach((wp, idx) => {
            const li = document.createElement("li");
            li.className = "ammonly-trip-ordered-item mb-1";
            li.textContent = wp.name || `Point ${idx + 1}`;
            orderedList.appendChild(li);

            if (wp.location?.length === 2) {
                const lon = wp.location[0];
                const lat = wp.location[1];
                pointsList.push({ lat, lon, name: wp.name || `Point ${idx + 1}` });
                const icon = icons.createNumberedTripIcon(idx + 1);
                const marker = globalThis.L.marker([lat, lon], { icon }).addTo(state.tripLayer);
                const safeName = icons.escapeHtml(wp.name || "");
                marker.bindPopup(`<strong>Stop #${idx + 1}</strong><br>${safeName}`);
            }
        });

        return pointsList;
    }

    function configureGoogleMapsTripLink(btnGoogleMaps, pointsList, isRoundTrip) {
        if (!btnGoogleMaps) {
            return;
        }
        const navBaseUrl = String(
            btnGoogleMaps.dataset.navBaseUrl || globalThis.ammonlyMapConfig?.externalNavUrl || ""
        ).trim();
        if (!navBaseUrl || !/^https:\/\/[^\s"'<>\\]+$/i.test(navBaseUrl)) {
            btnGoogleMaps.classList.add("d-none");
            btnGoogleMaps.removeAttribute("href");
            btnGoogleMaps.setAttribute("aria-disabled", "true");
            return;
        }
        btnGoogleMaps.classList.remove("d-none");
        btnGoogleMaps.removeAttribute("aria-disabled");
        const origin = `${pointsList[0].lat},${pointsList[0].lon}`;
        const last = pointsList.at(-1);
        const destination = isRoundTrip ? origin : `${last.lat},${last.lon}`;
        const middle = isRoundTrip ? pointsList.slice(1) : pointsList.slice(1, -1);
        const waypointsParam = middle.map((p) => `${p.lat},${p.lon}`).join("|");
        const sep = navBaseUrl.includes("?") ? "&" : "?";
        let navUrl = `${navBaseUrl}${sep}origin=${encodeURIComponent(origin)}`
            + `&destination=${encodeURIComponent(destination)}`;
        if (waypointsParam) {
            navUrl += `&waypoints=${encodeURIComponent(waypointsParam)}`;
        }
        btnGoogleMaps.href = navUrl;
    }

    function bindGpxDownloadAction(btnDownloadGpx, pointsList, isRoundTrip) {
        if (!btnDownloadGpx) {
            return;
        }
        btnDownloadGpx.onclick = () => {
            const gpxPoints = pointsList.map((p) => `${p.lat},${p.lon}`);
            if (isRoundTrip && pointsList.length > 0) {
                gpxPoints.push(`${pointsList[0].lat},${pointsList[0].lon}`);
            }
            const q = encodeURIComponent(gpxPoints.join(";"));
            const safeName = encodeURIComponent(__t("Ammonly Sales Route"));
            const targetUrl = `/api/v1/maps/gpx?points=${q}&name=${safeName}`;
            globalThis.AmmonlySafeRedirector?.safeRedirect(targetUrl, "/maps");
        };
    }

    /**
     * Configures Google Maps link and GPX download button for calculated trip.
     *
     * @param {Array<{lat: number, lon: number, name: string}>} pointsList Calculated points.
     */
    function configureTripExportActions(pointsList) {
        const exportActions = document.getElementById("trip-export-actions");
        if (!exportActions || pointsList.length < 2) {
            return;
        }
        exportActions.classList.remove("d-none");
        const roundTripEl = document.getElementById("trip-roundtrip-check");
        const isRoundTrip = roundTripEl ? roundTripEl.checked : true;
        configureGoogleMapsTripLink(document.getElementById("btn-trip-google-maps"), pointsList, isRoundTrip);
        bindGpxDownloadAction(document.getElementById("btn-trip-download-gpx"), pointsList, isRoundTrip);
    }

    /**
     * Renders multi-stop TSP trip results on map and in UI.
     *
     * @param {Object} state Map state reference.
     * @param {Object} trip Trip response payload.
     * @param {HTMLElement|null} summaryPanel Summary panel.
     * @param {HTMLElement|null} headingEl Heading element.
     * @param {HTMLElement|null} orderedList Ordered stops list.
     * @param {HTMLElement|null} stepsList Steps list.
     */
    function renderTripResult(state, trip, summaryPanel, headingEl, orderedList, stepsList) {
        if (!state.map || !trip) {
            return;
        }

        state.tripLayer.clearLayers();
        state.routeLayer.clearLayers();

        const routeGeometry = trip.geometryGeoJson || trip.geometry;
        if (routeGeometry) {
            const geoJsonLayer = globalThis.L.geoJSON(routeGeometry, {
                style: {
                    color: "#10b981",
                    weight: 6,
                    opacity: 0.9,
                },
            }).addTo(state.tripLayer);
            state.map.fitBounds(geoJsonLayer.getBounds(), { padding: [40, 40] });
        }

        if (summaryPanel) {
            summaryPanel.classList.remove("d-none");
            const distKm = (trip.distanceMeters / 1000).toFixed(1);
            const durMin = Math.round(trip.durationSeconds / 60);
            const distVal = summaryPanel.querySelector(".ammonly-trip-dist-val");
            const timeVal = summaryPanel.querySelector(".ammonly-trip-time-val");
            if (distVal) {
                distVal.textContent = `${distKm} km`;
            }
            if (timeVal) {
                timeVal.textContent = `${durMin} min`;
            }
        }

        const rawWaypoints = trip.waypoints || [];
        const pointsList = renderTripOrderedStops(state, rawWaypoints, headingEl, orderedList);
        configureTripExportActions(pointsList);

        if (stepsList && Array.isArray(trip.steps)) {
            clearDomNode(stepsList);
            trip.steps.forEach((step) => {
                const li = document.createElement("li");
                li.className = "ammonly-route-step";
                const icon = document.createElement("i");
                icon.className = "bi bi-arrow-up-circle-fill text-success ammonly-route-step__icon";
                icon.setAttribute("aria-hidden", "true");
                const info = document.createElement("div");
                info.className = "ammonly-route-step__info";
                const instrEl = document.createElement("div");
                instrEl.textContent = String(step.instruction ?? "");
                const metaEl = document.createElement("div");
                metaEl.className = "ammonly-route-step__meta";
                metaEl.textContent = `${Math.round(Number(step.distanceMeters) || 0)} m`;
                info.appendChild(instrEl);
                info.appendChild(metaEl);
                li.appendChild(icon);
                li.appendChild(info);
                stepsList.appendChild(li);
            });
        }
    }

    function createTripStopRow(index, displayVal, isRemoveDisabled) {
        const row = document.createElement("div");
        row.className = "input-group input-group-sm trip-stop-row";
        row.dataset.stopIndex = String(index);

        const badge = document.createElement("span");
        badge.className = "input-group-text font-monospace fw-bold bg-primary-lt text-primary";
        badge.textContent = String(index + 1);

        const input = document.createElement("input");
        input.type = "text";
        input.className = "form-control form-control-sm trip-stop-input";
        input.value = String(displayVal ?? "");
        input.placeholder = __t("Enter stop address");

        const removeLabel = __t("Remove stop");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-icon btn-sm btn-ghost-danger btn-remove-trip-stop";
        btn.disabled = Boolean(isRemoveDisabled);
        btn.title = removeLabel;
        btn.setAttribute("aria-label", removeLabel);
        const icon = document.createElement("i");
        icon.className = "bi bi-x-lg";
        icon.setAttribute("aria-hidden", "true");
        btn.appendChild(icon);

        row.appendChild(badge);
        row.appendChild(input);
        row.appendChild(btn);
        return row;
    }

    /**
     * Populates trip stops container from record address coordinates.
     *
     * @param {Array} records Records array.
     */
    function populateTripStopsFromRecords(records) {
        const container = document.getElementById("trip-stops-container");
        if (!container) {
            return;
        }

        clearDomNode(container);
        records.forEach((rec, idx) => {
            const lat = Number.parseFloat(rec.address_latitude);
            const lon = Number.parseFloat(rec.address_longitude);
            const hasGps = !Number.isNaN(lat) && !Number.isNaN(lon);
            const addr = [rec.address_street, rec.address_building_number, rec.address_city]
                .filter(Boolean).join(" ");
            const displayVal = hasGps ? `${lat.toFixed(5)},${lon.toFixed(5)}` : addr;
            container.appendChild(createTripStopRow(idx, displayVal, records.length <= 2));
        });

        setTimeout(() => {
            document.getElementById("btn-calc-trip")?.click();
        }, 300);
    }

    function reindexStops(stopsContainer) {
        const rows = stopsContainer.querySelectorAll(".trip-stop-row");
        rows.forEach((row, idx) => {
            row.dataset.stopIndex = String(idx);
            const badge = row.querySelector(".input-group-text");
            if (badge) {
                badge.textContent = String(idx + 1);
            }
            const removeBtn = row.querySelector(".btn-remove-trip-stop");
            removeBtn?.classList.toggle("disabled", rows.length <= 2);
        });
    }

    async function executeTripOptimization(state, stopsContainer, uiPanels) {
        const inputs = stopsContainer.querySelectorAll(".trip-stop-input");
        const addresses = [];
        inputs.forEach((inp) => {
            const v = inp.value.trim();
            if (v) {
                addresses.push(v);
            }
        });

        if (addresses.length < 2) {
            notify(__t("Enter at least 2 stops to optimize the route."), "warning");
            return;
        }

        const routing = globalThis.AmmonlyMapRouting;
        const points = [];
        for (const addr of addresses) {
            const geo = await routing.resolveAddressCoordinates(addr);
            if (geo) {
                points.push(`${geo.latitude},${geo.longitude}`);
            }
        }

        if (points.length < 2) {
            notify(__t("Could not determine coordinates for a sufficient number of points."), "warning");
            return;
        }

        const roundTrip = document.getElementById("trip-roundtrip-check")?.checked ?? true;
        const pointsQuery = encodeURIComponent(points.join(";"));
        const url = `/api/v1/maps/trip?points=${pointsQuery}&roundtrip=${roundTrip ? 1 : 0}`;
        const resp = await globalThis.AmmonlyApiClient.raw(url);
        if (!resp.ok) {
            notify(__t("Failed to optimize sales route."), "warning");
            return;
        }

        const data = await resp.json();
        renderTripResult(
            state,
            data.trip,
            uiPanels.summaryPanel,
            uiPanels.headingEl,
            uiPanels.orderedList,
            uiPanels.stepsList
        );
    }

    function initTrip(state) {
        const btnAddStop = document.getElementById("btn-add-trip-stop");
        const stopsContainer = document.getElementById("trip-stops-container");
        const btnCalcTrip = document.getElementById("btn-calc-trip");
        const uiPanels = {
            summaryPanel: document.getElementById("trip-summary-panel"),
            headingEl: document.getElementById("trip-ordered-heading"),
            orderedList: document.getElementById("trip-ordered-list"),
            stepsList: document.getElementById("trip-steps-list"),
        };

        if (!stopsContainer || !btnCalcTrip) {
            return;
        }

        if (btnAddStop) {
            btnAddStop.addEventListener("click", () => {
                const count = stopsContainer.querySelectorAll(".trip-stop-row").length;
                if (count >= 12) {
                    notify(__t("Maximum number of points on a sales route is 12."), "warning");
                    return;
                }
                stopsContainer.appendChild(createTripStopRow(count, "", false));
                reindexStops(stopsContainer);
            });
        }

        stopsContainer.addEventListener("click", (e) => {
            const btnRemove = e.target.closest(".btn-remove-trip-stop");
            if (btnRemove && !btnRemove.classList.contains("disabled")) {
                btnRemove.closest(".trip-stop-row")?.remove();
                reindexStops(stopsContainer);
            }
        });

        btnCalcTrip.addEventListener("click", async () => {
            try {
                btnCalcTrip.disabled = true;
                btnCalcTrip.textContent = __t("Optimizing...");
                await executeTripOptimization(state, stopsContainer, uiPanels);
            } catch (err) {
                console.error("Trip calculation error:", err);
                notify(__t("An error occurred while optimizing the route."), "danger");
            } finally {
                btnCalcTrip.disabled = false;
                btnCalcTrip.textContent = __t("Optimize route");
            }
        });
    }

    globalThis.AmmonlyMapTrip = Object.freeze({
        renderTripOrderedStops,
        configureTripExportActions,
        renderTripResult,
        populateTripStopsFromRecords,
        initTrip,
    });
})();
