/**
 * For full copyright and license information, please see the LICENSE.md file.
 *
 * @file public/assets/modules/structure/structure-map.js
 * @description Leaflet interactive map rendering for Organizational Structure nodes.
 */

(function () {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let mapInstance = null;
    let markersGroup = null;
    let currentRecordMarker = null;
    let cachedPoints = [];

    const STRUCTURE_TYPE_LABELS = {
        headquarters: __t("Headquarters"),
        branch: __t("Branch"),
        affiliate: __t("Affiliate"),
        department: __t("Department"),
        division: __t("Division / Section"),
        director: __t("Executive Board"),
        manager: __t("Management"),
        team: __t("Team"),
        employee: __t("Position"),
    };

    /**
     * Escapes HTML entities to prevent XSS.
     *
     * @param {string} str
     * @returns {string}
     */
    function escapeHtml(str) {
        if (!str) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function ensureStructureMapInstance(canvas, tileUrl, showUnconfiguredMockup) {
        if (mapInstance) {
            return;
        }
        mapInstance = globalThis.L.map(canvas, {
            center: [52.2297, 21.0122],
            zoom: 6,
            zoomControl: true,
        });
        const tileLayer = globalThis.L.tileLayer(tileUrl, {
            maxZoom: 19,
            attribution: "&copy; Ammonly Map Engine",
        });
        tileLayer.on("tileerror", showUnconfiguredMockup);
        tileLayer.addTo(mapInstance);
        markersGroup = globalThis.L.featureGroup().addTo(mapInstance);
        addLegendControl();
    }

    function bindStructureMapTabActivation() {
        const tabTrigger = document.querySelector(
            '[data-bs-target="#tab-content-structure_map"], #tab-btn-structure_map'
        );
        if (!tabTrigger) {
            return;
        }
        tabTrigger.addEventListener("shown.bs.tab", function () {
            if (!mapInstance) {
                return;
            }
            mapInstance.invalidateSize();
            if (markersGroup && markersGroup.getLayers().length > 1) {
                mapInstance.fitBounds(markersGroup.getBounds(), { padding: [50, 50], maxZoom: 15 });
            } else if (currentRecordMarker) {
                mapInstance.setView(currentRecordMarker.getLatLng(), 13);
            }
            currentRecordMarker?.openPopup();
        });
    }

    function fetchAndRenderStructurePoints(recordId, loadingEl, emptyEl, counterBadge) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const activeTier = urlParams.get("tier") || urlParams.get("level") || "";
        const tierQuery = activeTier ? "?tier=" + encodeURIComponent(activeTier) : "";
        const fetchUrl = "/api/v1/structure/map-points" + (recordId > 0 ? "/" + recordId : "") + tierQuery;

        fetch(fetchUrl, {
            headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" },
        })
            .then(function (res) {
                if (!res.ok) throw new Error("Network response was not ok");
                return res.json();
            })
            .then(function (payload) {
                if (loadingEl) loadingEl.style.display = "none";
                const points = payload?.data || [];
                cachedPoints = points;
                if (counterBadge) counterBadge.textContent = String(points.length);
                if (points.length === 0) {
                    emptyEl?.classList.remove("d-none");
                    return;
                }
                emptyEl?.classList.add("d-none");
                renderMarkers(points, recordId);
            })
            .catch(function () {
                if (loadingEl) loadingEl.style.display = "none";
                emptyEl?.classList.remove("d-none");
            });
    }

    function bindStructureMapToolbarButtons(btnCenterCurrent, btnFitAll) {
        btnCenterCurrent?.addEventListener("click", function () {
            if (currentRecordMarker && mapInstance) {
                mapInstance.setView(currentRecordMarker.getLatLng(), 14, { animate: true });
                currentRecordMarker.openPopup();
            }
        });
        btnFitAll?.addEventListener("click", function () {
            if (markersGroup && markersGroup.getLayers().length > 0 && mapInstance) {
                mapInstance.fitBounds(markersGroup.getBounds(), { padding: [40, 40], animate: true });
            }
        });
    }

    /**
     * Initializes the Leaflet map and event listeners.
     */
    function initStructureMap() {
        const panel = document.getElementById("structure-map-panel");
        const canvas = document.getElementById("structure-map-canvas");
        if (!panel || !canvas) {
            return;
        }

        const recordId = Number.parseInt(panel.getAttribute("data-record-id") || "0", 10);
        const loadingEl = document.getElementById("structure-map-loading");
        const emptyEl = document.getElementById("structure-map-empty");
        const unconfiguredEl = document.getElementById("structure-map-unconfigured");
        const counterBadge = document.getElementById("structure-map-counter-badge");
        const tileUrl = (canvas.getAttribute("data-tile-url") || globalThis.ammonlyMapConfig?.tileUrl || "").trim();

        const showUnconfiguredMockup = function () {
            if (loadingEl) loadingEl.style.display = "none";
            emptyEl?.classList.add("d-none");
            unconfiguredEl?.classList.remove("d-none");
            canvas.classList.add("d-none");
        };

        if (!tileUrl) {
            showUnconfiguredMockup();
            return;
        }
        if (typeof globalThis.L === "undefined") {
            return;
        }

        ensureStructureMapInstance(canvas, tileUrl, showUnconfiguredMockup);
        bindStructureMapTabActivation();
        fetchAndRenderStructurePoints(recordId, loadingEl, emptyEl, counterBadge);
        bindStructureMapToolbarButtons(
            document.getElementById("btn-structure-map-center-current"),
            document.getElementById("btn-structure-map-fit-all")
        );
    }

    /**
     * Creates and adds Leaflet legend control overlay to the map instance.
     */
    function addLegendControl() {
        if (!mapInstance || !globalThis.L?.control) {
            return;
        }

        const legend = globalThis.L.control({ position: "bottomleft" });
        legend.onAdd = function () {
            const div = globalThis.L.DomUtil.create("div", "structure-map-legend");
            div.innerHTML =
                '<div class="structure-legend-title">' + __t("Legend") + '</div>' +
                '<div class="structure-legend-item">' +
                '  <span class="structure-legend-dot structure-legend-dot--current"></span>' +
                '  <span>' + __t("Current unit") + '</span>' +
                '</div>' +
                '<div class="structure-legend-item">' +
                '  <span class="structure-legend-dot structure-legend-dot--related"></span>' +
                '  <span>' + __t("Related units") + '</span>' +
                '</div>' +
                '<div class="structure-legend-item">' +
                '  <span class="structure-legend-dot structure-legend-dot--standard"></span>' +
                '  <span>' + __t("Other units") + '</span>' +
                '</div>';
            return div;
        };
        legend.addTo(mapInstance);
    }

    /**
     * Renders markers on the Leaflet map.
     *
     * @param {Array<Object>} points
     * @param {number} currentRecordId
     */
    function renderMarkers(points, currentRecordId) {
        if (!markersGroup || !mapInstance) return;

        markersGroup.clearLayers();
        currentRecordMarker = null;

        points.forEach(function (pt) {
            const lat = Number.parseFloat(pt.address_latitude);
            const lng = Number.parseFloat(pt.address_longitude);
            if (Number.isNaN(lat) || Number.isNaN(lng)) return;

            const isCurrent = (pt.id === currentRecordId || pt.is_current === true);
            const isRelated = (pt.is_related === true);

            let markerPinClass = "structure-marker-pin--standard";
            let markerIconClass = "bi bi-building";
            let zOffset = 100;

            if (isCurrent) {
                markerPinClass = "structure-marker-pin--current";
                markerIconClass = "bi bi-geo-alt-fill";
                zOffset = 1000;
            } else if (isRelated) {
                markerPinClass = "structure-marker-pin--related";
                markerIconClass = "bi bi-diagram-3-fill";
                zOffset = 500;
            }

            const iconHtml = isCurrent
                ? '<div class="structure-marker-pulse"></div>' +
                  `<div class="structure-marker-pin ${markerPinClass}"><i class="${markerIconClass}"></i></div>`
                : `<div class="structure-marker-pin ${markerPinClass}"><i class="${markerIconClass}"></i></div>`;

            const customIcon = globalThis.L.divIcon({
                className: "structure-map-custom-marker",
                html: iconHtml,
                iconSize: [36, 36],
                iconAnchor: [18, 36],
                popupAnchor: [0, -32],
            });

            const marker = globalThis.L.marker([lat, lng], {
                icon: customIcon,
                zIndexOffset: zOffset,
            });

            const popupContent = buildPopupContent(pt, isCurrent, isRelated);
            marker.bindPopup(popupContent, {
                className: "structure-map-popup",
                closeButton: true,
            });

            markersGroup.addLayer(marker);

            if (isCurrent) {
                currentRecordMarker = marker;
            }
        });

        // Fit bounds to include ALL entities on the map view
        if (markersGroup.getLayers().length > 1) {
            mapInstance.fitBounds(markersGroup.getBounds(), { padding: [50, 50], maxZoom: 15 });
        } else if (currentRecordMarker) {
            mapInstance.setView(currentRecordMarker.getLatLng(), 13);
        }

        // Open popup on current record marker to identify active unit immediately
        if (currentRecordMarker) {
            setTimeout(function () {
                if (currentRecordMarker) {
                    currentRecordMarker.openPopup();
                }
            }, 300);
        }
    }

    /**
     * Builds safe popup DOM element for a structure point.
     *
     * @param {Object} pt
     * @param {boolean} isCurrent
     * @param {boolean} isRelated
     * @returns {HTMLElement}
     */
    function buildPopupContent(pt, isCurrent, isRelated) {
        const card = document.createElement("div");
        card.className = "structure-popup-card";

        const header = document.createElement("div");
        header.className = "structure-popup-card__header d-flex align-items-center justify-content-between gap-1";

        const title = document.createElement("h4");
        title.className = "structure-popup-card__title text-truncate";
        title.textContent = pt.name || "Unit #" + pt.id;
        header.appendChild(title);

        const typeBadge = document.createElement("span");
        if (isCurrent) {
            typeBadge.className = "badge bg-danger-subtle text-danger border";
        } else if (isRelated) {
            typeBadge.className = "badge bg-warning-subtle text-warning-emphasis border";
        } else {
            typeBadge.className = "badge bg-primary-subtle text-primary border";
        }
        const typeKey = (pt.structure_type || "").toLowerCase();
        typeBadge.textContent = STRUCTURE_TYPE_LABELS[typeKey]
            || pt.structure_type_label
            || pt.structure_type
            || __t("Unit");
        header.appendChild(typeBadge);
        card.appendChild(header);

        const addressEl = document.createElement("div");
        addressEl.className = "structure-popup-card__address";
        const street = [pt.address_street, pt.address_building_number].filter(Boolean).join(" ");
        const city = [pt.address_postal_code, pt.address_city].filter(Boolean).join(" ");
        const fullAddr = [street, city, pt.address_country].filter(Boolean).join(", ");
        addressEl.textContent = fullAddr || __t("No address details");
        card.appendChild(addressEl);

        const footer = document.createElement("div");
        footer.className = "structure-popup-card__footer";

        const usersCountEl = document.createElement("span");
        usersCountEl.className = "text-secondary";
        const count = pt.assigned_users_count || 0;
        usersCountEl.textContent = count + " " + (count === 1 ? __t("employee") : __t("employees"));
        footer.appendChild(usersCountEl);

        if (isCurrent) {
            const currentBadge = document.createElement("span");
            currentBadge.className = "badge bg-danger text-white";
            currentBadge.textContent = __t("Current unit");
            footer.appendChild(currentBadge);
        } else if (isRelated) {
            const relatedBadge = document.createElement("span");
            relatedBadge.className = "badge bg-warning-subtle text-warning-emphasis border";
            relatedBadge.textContent = pt.relation_label || __t("Related unit");
            footer.appendChild(relatedBadge);

            const link = document.createElement("a");
            link.href = "/system/structure/" + pt.id;
            link.className = "btn btn-sm btn-outline-primary py-0 px-2";
            link.textContent = __t("Open");
            footer.appendChild(link);
        } else {
            const link = document.createElement("a");
            link.href = "/system/structure/" + pt.id;
            link.className = "btn btn-sm btn-outline-primary py-0 px-2";
            link.textContent = __t("Open");
            footer.appendChild(link);
        }

        card.appendChild(footer);
        return card;
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initStructureMap);
    } else {
        initStructureMap();
    }
})();
