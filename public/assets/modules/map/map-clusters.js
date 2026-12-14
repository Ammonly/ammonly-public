/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map Clusters & Entity Hierarchy
 *
 * Handles spatial clustering of records, company hierarchy visualization,
 * and batch record plotting on the main Leaflet map.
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

    /**
     * Builds popup HTML description for a single map record marker.
     *
     * @param {Object} rec Record descriptor.
     * @returns {string} Sanitized popup HTML.
     */
    function buildRecordPopupHtml(rec) {
        let popupHtml = `<strong>${escapeHtml(rec.name)}</strong>`;
        if (rec.marker_type === "auth_log") {
            const badgeCls = rec.is_success ? "bg-success-lt" : "bg-danger-lt";
            const badgeText = rec.is_success ? __t("Successful login") : __t("Authorization error");
            popupHtml += `<br><span class="badge ${badgeCls} mb-1">${escapeHtml(badgeText)}</span>`;
            popupHtml += `<br><small class="text-muted">${escapeHtml(rec.address_city || "")} ` +
                `${escapeHtml(rec.address_country || "")}</small>`;
            if (rec.created_at) {
                popupHtml += `<br><small class="text-secondary">${escapeHtml(rec.created_at)}</small>`;
            }
        } else {
            const addr = [rec.address_street, rec.address_building_number, rec.address_city]
                .filter(Boolean).join(" ");
            popupHtml += `<br><small>${escapeHtml(addr)}</small>`;
        }
        return popupHtml;
    }

    /**
     * Renders an individual cluster bubble or single point marker on the map.
     *
     * @param {Object} state Map state reference.
     * @param {Object} cluster Cluster data object with records, lats, lons.
     */
    function renderClusterItem(state, cluster) {
        const icons = globalThis.AmmonlyMapIcons;
        if (cluster.records.length === 1) {
            const rec = cluster.records[0];
            const lat = cluster.lats[0];
            const lon = cluster.lons[0];

            let iconTypee = "company";
            if (rec.marker_type === "auth_log") {
                iconTypee = rec.is_success ? "auth_success" : "auth_danger";
            }
            const icon = icons.createCustomIcon(iconTypee);
            const m = globalThis.L.marker([lat, lon], { icon }).addTo(state.markersLayer);
            m.bindPopup(buildRecordPopupHtml(rec));
            return;
        }

        const avgLat = cluster.lats.reduce((a, b) => a + b, 0) / cluster.lats.length;
        const avgLon = cluster.lons.reduce((a, b) => a + b, 0) / cluster.lons.length;
        const clusterIcon = icons.createClusterIcon(cluster.records.length);
        const clusterMarker = globalThis.L.marker([avgLat, avgLon], { icon: clusterIcon })
            .addTo(state.markersLayer);

        clusterMarker.on("click", () => {
            const minLat = Math.min(...cluster.lats);
            const maxLat = Math.max(...cluster.lats);
            const minLon = Math.min(...cluster.lons);
            const maxLon = Math.max(...cluster.lons);
            const b = globalThis.L.latLngBounds([[minLat, minLon], [maxLat, maxLon]]);
            state.map.fitBounds(b, { padding: [35, 35], maxZoom: 15 });
        });
    }

    /**
     * Groups spatially proximal coordinates and places clustered bubbles on map.
     *
     * @param {Object} state Map state reference.
     */
    function renderClusteredPoints(state) {
        if (!state.map || !state.plottedRecords) {
            return;
        }
        state.markersLayer.clearLayers();
        const clusters = [];
        const pixelThreshold = 40;

        state.plottedRecords.forEach((rec) => {
            const lat = Number.parseFloat(rec.address_latitude);
            const lon = Number.parseFloat(rec.address_longitude);
            if (Number.isNaN(lat) || Number.isNaN(lon)) {
                return;
            }

            const pt = state.map.latLngToLayerPoint([lat, lon]);
            let found = false;
            for (const cl of clusters) {
                const clPt = state.map.latLngToLayerPoint([cl.lats[0], cl.lons[0]]);
                const dist = Math.hypot(pt.x - clPt.x, pt.y - clPt.y);
                if (dist <= pixelThreshold) {
                    cl.records.push(rec);
                    cl.lats.push(lat);
                    cl.lons.push(lon);
                    found = true;
                    break;
                }
            }

            if (!found) {
                clusters.push({ records: [rec], lats: [lat], lons: [lon] });
            }
        });

        clusters.forEach((cl) => renderClusterItem(state, cl));
    }

    /**
     * Plots entity markers and fits map to show all.
     *
     * @param {Object} state Map state reference.
     * @param {Array} records Records array.
     * @param {number} highlightId Target record ID to highlight.
     */
    function plotEntityPoints(state, records, highlightId) {
        if (!state.map) {
            return;
        }
        state.plottedRecords = records;
        state.highlightId = highlightId;

        if (!state.clusterHandlerBound) {
            state.clusterHandlerBound = true;
            state.map.on("zoomend", () => renderClusteredPoints(state));
        }

        const bounds = [];
        let highlightMarker = null;

        records.forEach((rec) => {
            const lat = Number.parseFloat(rec.address_latitude);
            const lon = Number.parseFloat(rec.address_longitude);
            if (!Number.isNaN(lat) && !Number.isNaN(lon)) {
                bounds.push([lat, lon]);
                if (rec.id === highlightId) {
                    highlightMarker = [lat, lon];
                }
            }
        });

        if (highlightMarker) {
            state.map.setView(highlightMarker, 13);
        } else if (bounds.length > 0) {
            state.map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
        }

        renderClusteredPoints(state);
    }

    /**
     * Renders hierarchy list in sidebar tab.
     *
     * @param {Object} state Map state reference.
     * @param {Array} records Records array.
     * @param {number} currentId Current focused record ID.
     */
    function renderHierarchyList(state, records, currentId) {
        const container = document.getElementById("map-hierarchy-list");
        const tabBtn = document.getElementById("tab-btn-hierarchy");
        if (tabBtn) {
            tabBtn.classList.remove("d-none");
            tabBtn.click();
        }
        if (!container) {
            return;
        }

        clearDomNode(container);
        records.forEach((rec) => {
            const li = document.createElement("li");
            li.className = `ammonly-hierarchy-item ${rec.id === currentId ? "ammonly-hierarchy-item--active" : ""}`;
            const addr = [rec.address_city, rec.address_street].filter(Boolean).join(", ");
            li.innerHTML = `
                <div>
                    <div class="fw-bold fs-7">${escapeHtml(rec.name)}</div>
                    <div class="small text-muted">${escapeHtml(addr || __t("No address"))}</div>
                </div>
                <i class="bi bi-geo-alt text-primary"></i>
            `;
            li.addEventListener("click", () => {
                const lat = Number.parseFloat(rec.address_latitude);
                const lon = Number.parseFloat(rec.address_longitude);
                if (!Number.isNaN(lat) && !Number.isNaN(lon)) {
                    state.map?.flyTo([lat, lon], 14, { duration: 1.0 });
                }
            });
            container.appendChild(li);
        });
    }

    /**
     * Loads and displays company hierarchy on map.
     *
     * @param {Object} state Map state reference.
     * @param {string} module Target module name.
     * @param {number} id Record ID.
     */
    async function loadHierarchy(state, module, id) {
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/maps/hierarchy?module=${encodeURIComponent(module)}&id=${id}`);
            if (!resp.ok) {
                return;
            }
            const data = await resp.json();
            const hierarchy = data.hierarchy || [];
            if (hierarchy.length === 0) {
                return;
            }

            renderHierarchyList(state, hierarchy, id);
            plotEntityPoints(state, hierarchy, id);
        } catch (err) {
            console.error("Failed to load hierarchy:", err);
        }
    }

    /**
     * Loads multiple points for batch-selected records.
     *
     * @param {Object} state Map state reference.
     * @param {string} module Target module name.
     * @param {string} idsStr Comma-separated record IDs.
     * @param {boolean} autoTriggerTrip Whether to populate and auto-calc trip.
     */
    async function loadBatchPoints(state, module, idsStr, autoTriggerTrip) {
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/maps/points?module=${encodeURIComponent(module)}&ids=${idsStr}`);
            if (!resp.ok) {
                return;
            }
            const data = await resp.json();
            const records = data.records || [];
            if (records.length === 0) {
                return;
            }

            plotEntityPoints(state, records, 0);

            if (autoTriggerTrip) {
                const tabBtnTrip = document.getElementById("tab-btn-trip");
                if (tabBtnTrip) {
                    tabBtnTrip.click();
                }
                globalThis.AmmonlyMapTrip?.populateTripStopsFromRecords(records);
            }
        } catch (err) {
            console.error("Failed to load batch points:", err);
        }
    }

    globalThis.AmmonlyMapClusters = Object.freeze({
        buildRecordPopupHtml,
        renderClusteredPoints,
        plotEntityPoints,
        renderHierarchyList,
        loadHierarchy,
        loadBatchPoints,
    });
})();
