/**
 * Ammonly Map Widget Pins and Clustering Helper.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function escapeHtml(str) {
        if (!str) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    /**
     * Creates a custom Pin icon for a single record marker.
     *
     * @returns {object} Leaflet DivIcon instance.
     */
    function createPinIcon() {
        return globalThis.L.divIcon({
            className: "ammonly-map-pin-wrapper",
            html: '<div class="ammonly-map-pin ammonly-map-pin--primary"><i class="bi bi-geo-alt-fill"></i></div>',
            iconSize: [32, 32],
            iconAnchor: [16, 32],
            popupAnchor: [0, -32],
        });
    }

    /**
     * Creates a cluster bubble icon displaying item count.
     *
     * @param {number} count Number of records in cluster.
     * @returns {object} Leaflet DivIcon instance.
     */
    function createClusterIcon(count) {
        return globalThis.L.divIcon({
            className: "ammonly-map-cluster-wrapper",
            html: `<div class="ammonly-map-cluster-bubble"><span>${count}</span></div>`,
            iconSize: [36, 36],
            iconAnchor: [18, 18],
        });
    }

    function sanitizePopupUrl(rawUrl) {
        if (typeof rawUrl !== "string" || /[\u0000-\u001F\u007F\\]/.test(rawUrl)) {
            return "#";
        }
        const u = rawUrl.trim();
        if (u.startsWith("/") && !u.startsWith("//") && !u.startsWith("/\\")) {
            return u;
        }
        if (/^https?:\/\/[^\s"'<>]+$/i.test(u)) {
            return u;
        }
        return "#";
    }

    /**
     * Builds HTML content for a record popup.
     *
     * @param {object} point Map point data object.
     * @returns {string} Sanitized popup HTML.
     */
    function buildPopupHtml(point) {
        const title = escapeHtml(point.title || `#${point.id}`);
        const subtitle = escapeHtml(point.subtitle || "");
        const address = escapeHtml(point.address || "");
        const safeHref = escapeHtml(sanitizePopupUrl(point.url || "#"));

        let html = `<a href="${safeHref}" class="ammonly-map-popup__title">${title}</a>`;
        if (subtitle && subtitle !== address) {
            html += `<div class="ammonly-map-popup__subtitle">${subtitle}</div>`;
        }
        if (address) {
            html += `<div class="ammonly-map-popup__address"><i class="bi bi-geo-alt me-1"></i>${address}</div>`;
        }
        if (safeHref !== "#") {
            html += `<a href="${safeHref}" class="btn btn-primary btn-sm ammonly-map-popup__btn text-white mt-1">`
                + '<i class="bi bi-box-arrow-up-right me-1"></i>' + escapeHtml(__t("Open record")) + "</a>";
        }

        return html;
    }

    function bindClusterZoom(clusterMarker, cl, map) {
        clusterMarker.on("click", () => {
            const coords = [];
            for (let idx = 0; idx < cl.lats.length; idx++) {
                coords.push([cl.lats[idx], cl.lngs[idx]]);
            }
            const b = globalThis.L.latLngBounds(coords);
            map.fitBounds(b, { padding: [30, 30], maxZoom: 15 });
        });
    }

    /**
     * Renders markers and spatial clusters on the map layer.
     *
     * @param {object} map Leaflet Map instance.
     * @param {object} markersLayer Leaflet LayerGroup.
     * @param {Array<object>} points List of coordinate points.
     */
    function plotPoints(map, markersLayer, points) {
        markersLayer.clearLayers();
        if (!Array.isArray(points) || points.length === 0) {
            return;
        }

        const clusters = [];
        const pixelThreshold = 35;

        points.forEach((pt) => {
            const lat = Number.parseFloat(pt.latitude);
            const lng = Number.parseFloat(pt.longitude);
            if (Number.isNaN(lat) || Number.isNaN(lng) || (lat === 0 && lng === 0)) {
                return;
            }

            const layerPoint = map.latLngToLayerPoint([lat, lng]);
            let merged = false;

            for (const cl of clusters) {
                const clPoint = map.latLngToLayerPoint([cl.lats[0], cl.lngs[0]]);
                if (Math.hypot(layerPoint.x - clPoint.x, layerPoint.y - clPoint.y) <= pixelThreshold) {
                    cl.points.push(pt);
                    cl.lats.push(lat);
                    cl.lngs.push(lng);
                    merged = true;
                    break;
                }
            }

            if (!merged) {
                clusters.push({
                    points: [pt],
                    lats: [lat],
                    lngs: [lng],
                });
            }
        });

        clusters.forEach((cl) => {
            if (cl.points.length === 1) {
                const singlePt = cl.points[0];
                const marker = globalThis.L.marker([cl.lats[0], cl.lngs[0]], { icon: createPinIcon() });
                marker.bindPopup(buildPopupHtml(singlePt));
                markersLayer.addLayer(marker);
            } else {
                const avgLat = cl.lats.reduce((a, b) => a + b, 0) / cl.lats.length;
                const avgLng = cl.lngs.reduce((a, b) => a + b, 0) / cl.lngs.length;
                const clusterMarker = globalThis.L.marker([avgLat, avgLng], {
                    icon: createClusterIcon(cl.points.length),
                });
                bindClusterZoom(clusterMarker, cl, map);
                markersLayer.addLayer(clusterMarker);
            }
        });
    }


    root.AmmonlyMapPins = {
        createPinIcon,
        createClusterIcon,
        sanitizePopupUrl,
        buildPopupHtml,
        plotPoints,
    };
})(globalThis);
