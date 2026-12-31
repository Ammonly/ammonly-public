/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Ammonly Maps Engine - GPS Pin Picker Interactive Modal
 *
 * Allows users to visually locate or fine-tune latitude and longitude
 * coordinates on an interactive Leaflet map with a draggable pin.
 *
 * @package App\Modules\Map
 */

(function () {
    const DEFAULT_LAT = 52.0693, DEFAULT_LON = 19.4803;
    const DEFAULT_ZOOM = 6, LOCATED_ZOOM = 16;

    let pickerModal = null, bsModalInstance = null, leafletMap = null;
    let activeMarker = null, currentLat = DEFAULT_LAT, currentLon = DEFAULT_LON;
    let targetLatInput = null, targetLonInput = null;

    const tr = (key) => (globalThis.AmmonlyUtils?.t || globalThis.__t || ((k) => k))(key);
    const esc = (val) => String(val ?? "").replace(/[&<>"']/g, (ch) => (
        { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch]
    ));

    function init() {
        document.addEventListener("click", handleOpenPickerClick);
    }

    async function handleOpenPickerClick(event) {
        const trigger = event.target.closest(".js-open-gps-picker");
        if (!trigger) {
            return;
        }

        event.preventDefault();
        const form = trigger.closest("form") || document;
        targetLatInput = form.querySelector('input[name="address_latitude"]');
        targetLonInput = form.querySelector('input[name="address_longitude"]');

        if (!targetLatInput || !targetLonInput) {
            return;
        }

        await ensureLeafletLoaded();
        createModalIfMissing();

        // Determine initial coordinates
        const initCoords = await resolveInitialCoordinates(form);
        currentLat = initCoords.lat;
        currentLon = initCoords.lon;
        const initialZoom = initCoords.hasPin ? LOCATED_ZOOM : DEFAULT_ZOOM;

        openModal(initialZoom);
    }

    /**
     * Ensures Leaflet JS and CSS are loaded on the page.
     *
     * @returns {Promise<void>}
     */
    function ensureLeafletLoaded() {
        if (globalThis.L) {
            return Promise.resolve();
        }

        return new Promise((resolve, reject) => {
            // Check CSS
            if (!document.querySelector('link[href*="leaflet.css"]')) {
                const link = document.createElement("link");
                link.rel = "stylesheet";
                link.href = "/assets/vendor/leaflet/leaflet.css";
                document.head.appendChild(link);
            }

            // Check JS
            let script = document.querySelector('script[src*="leaflet.js"]');
            if (!script) {
                script = document.createElement("script");
                script.src = "/assets/vendor/leaflet/leaflet.js";
                script.onload = () => resolve();
                script.onerror = () => reject(new Error("Failed to load Leaflet script."));
                document.head.appendChild(script);
            } else {
                script.addEventListener("load", () => resolve());
            }
        });
    }

    function buildFormGeocodeUrl(form) {
        const readVal = (sel) => form.querySelector(sel)?.value.trim() || "";
        const query = [
            readVal('input[name="address_street"]'),
            readVal('input[name="address_building_number"]'),
            readVal('input[name="address_postal_code"]'),
            readVal('input[name="address_city"]'),
        ].filter(Boolean).join(" ").trim();
        if (query.length < 3) {
            return "";
        }
        const rawCountry = readVal('select[name="address_country"], input[name="address_country"]');
        const country = globalThis.AmmonlyCountryCatalog?.normalizeCode?.(rawCountry) || rawCountry;
        const countryParam = country !== "" ? `&country=${encodeURIComponent(country)}` : "";
        return `/api/v1/maps/geocode?q=${encodeURIComponent(query)}&limit=1${countryParam}`;
    }

    /**
     * Resolves initial coordinates from inputs or geocoding address.
     *
     * @param {ParentNode} form
     * @returns {Promise<{lat: number, lon: number, hasPin: boolean}>}
     */
    async function resolveInitialCoordinates(form) {
        const rawLat = Number.parseFloat(targetLatInput.value.trim());
        const rawLon = Number.parseFloat(targetLonInput.value.trim());

        if (!Number.isNaN(rawLat) && !Number.isNaN(rawLon) && rawLat !== 0 && rawLon !== 0) {
            return { lat: rawLat, lon: rawLon, hasPin: true };
        }

        const geocodeUrl = buildFormGeocodeUrl(form);
        if (geocodeUrl !== "") {
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(geocodeUrl);
                const data = resp.ok ? await resp.json() : null;
                const hit = data?.results?.[0];
                if (hit) {
                    return { lat: hit.latitude, lon: hit.longitude, hasPin: true };
                }
            } catch (err) {
                console.warn("GPS initial geocode fallback:", err);
            }
        }

        return { lat: DEFAULT_LAT, lon: DEFAULT_LON, hasPin: false };
    }

    function createModalIfMissing() {
        if (pickerModal) {
            return;
        }

        const modalDiv = document.createElement("div");
        modalDiv.className = "modal fade";
        modalDiv.id = "ammonly-gps-picker-modal";
        modalDiv.tabIndex = -1;
        modalDiv.setAttribute("aria-hidden", "true");

        globalThis.AmmonlyDom.setSanitizedHtml(modalDiv, `
            <div class="modal-dialog modal-dialog-centered ammonly-gps-picker-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title d-flex align-items-center gap-2">
                            <i class="bi bi-geo-alt-fill text-primary" aria-hidden="true"></i>
                            <span>${esc(tr("Select coordinates on map"))}</span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"
                                title="${esc(tr("Close"))}" aria-label="${esc(tr("Close"))}"></button>
                    </div>
                    <div class="modal-body ammonly-gps-picker__body">
                        <div class="ammonly-gps-picker__search input-group input-group-sm">
                            <input type="text" class="form-control" id="ammonly-gps-search-input"
                                   placeholder="${esc(tr("Enter address or city to locate..."))}">
                            <button type="button" class="btn btn-outline-primary" id="ammonly-gps-search-btn">
                                <i class="bi bi-search me-1" aria-hidden="true"></i> ${esc(tr("Search"))}
                            </button>
                        </div>
                        <div class="ammonly-gps-picker__map-container">
                            <div id="ammonly-gps-picker-map" class="ammonly-gps-picker__map"></div>
                            <div class="ammonly-gps-picker__overlay-info">
                                ${esc(tr("Drag pin or click on the map to select location"))}
                            </div>
                        </div>
                        <div class="ammonly-gps-picker__coords-bar">
                            <div class="d-flex align-items-center gap-2">
                                <span class="text-secondary small">${esc(tr("Coordinates:"))}</span>
                                <span class="ammonly-gps-picker__coords-values"
                                      id="ammonly-gps-coords-display">-- , --</span>
                            </div>
                            <p class="ammonly-gps-picker__hint">${esc(tr("Standard WGS-84 (GPS)"))}</p>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary"
                                data-bs-dismiss="modal">${esc(tr("Cancel"))}</button>
                        <button type="button" class="btn btn-primary" id="ammonly-gps-apply-btn">
                            <i class="bi bi-check2 me-1" aria-hidden="true"></i> ${esc(tr("Apply coordinates"))}
                        </button>
                    </div>
                </div>
            </div>
        `);

        document.body.appendChild(modalDiv);
        pickerModal = modalDiv;

        // Search events
        const searchInput = modalDiv.querySelector("#ammonly-gps-search-input");
        const searchBtn = modalDiv.querySelector("#ammonly-gps-search-btn");
        const applyBtn = modalDiv.querySelector("#ammonly-gps-apply-btn");

        searchBtn?.addEventListener("click", () => performModalSearch(searchInput.value));
        searchInput?.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                performModalSearch(searchInput.value);
            }
        });

        applyBtn?.addEventListener("click", applySelectedCoordinates);

        // Modal resize handler for Leaflet tiles
        modalDiv.addEventListener("shown.bs.modal", () => {
            if (leafletMap) {
                leafletMap.invalidateSize();
                leafletMap.setView([currentLat, currentLon]);
            }
        });
    }

    /**
     * Performs address geocoding search inside modal.
     *
     * @param {string} query
     */
    async function performModalSearch(query) {
        const trimmed = query.trim();
        if (trimmed.length < 3) {
            return;
        }

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/maps/geocode?q=${encodeURIComponent(trimmed)}&limit=1`);
            if (!resp.ok) {
                return;
            }
            const data = await resp.json();
            if (data.results && data.results.length > 0) {
                const res = data.results[0];
                updatePinPosition(res.latitude, res.longitude, LOCATED_ZOOM);
            }
        } catch (err) {
            console.warn("GPS modal geocode search failed:", err);
        }
    }

    /**
     * Opens modal dialog and synchronizes Leaflet map instance.
     *
     * @param {number} zoom
     */
    function openModal(zoom) {
        if (!bsModalInstance && globalThis.bootstrap?.Modal) {
            bsModalInstance = new globalThis.bootstrap.Modal(pickerModal);
        }

        initLeafletMap(zoom);
        updateCoordsDisplay();

        if (bsModalInstance) {
            bsModalInstance.show();
        } else {
            pickerModal.classList.add("show");
            pickerModal.style.display = "block";
        }
    }

    /**
     * Initializes Leaflet map instance inside modal.
     *
     * @param {number} zoom
     */
    function initLeafletMap(zoom) {
        const container = document.getElementById("ammonly-gps-picker-map");
        if (!container || !globalThis.L) {
            return;
        }

        if (!leafletMap) {
            leafletMap = globalThis.L.map(container, {
                center: [currentLat, currentLon],
                zoom: zoom,
                zoomControl: true,
            });

            // Support local/offline tiles via container data attributes or global config
            const tileTemplate = container.getAttribute("data-tile-url")
                || globalThis.ammonlyMapConfig?.tileUrl
                || "";
            if (tileTemplate) {
                globalThis.L.tileLayer(tileTemplate, {
                    maxZoom: 19,
                    subdomains: ["a", "b", "c"],
                    attribution: "&copy; Ammonly Map Engine",
                }).addTo(leafletMap);
            }

            // Click to reposition pin
            leafletMap.on("click", (e) => {
                updatePinPosition(e.latlng.lat, e.latlng.lng);
            });
        }

        // Marker setup
        if (!activeMarker) {
            activeMarker = globalThis.L.marker([currentLat, currentLon], {
                draggable: true,
            }).addTo(leafletMap);

            activeMarker.on("drag", (e) => {
                const pos = e.target.getLatLng();
                currentLat = pos.lat;
                currentLon = pos.lng;
                updateCoordsDisplay();
            });
        } else {
            activeMarker.setLatLng([currentLat, currentLon]);
            leafletMap.setView([currentLat, currentLon], zoom);
        }
    }

    /**
     * Updates pin position and pans map.
     *
     * @param {number} lat
     * @param {number} lon
     * @param {number|null} zoom
     */
    function updatePinPosition(lat, lon, zoom = null) {
        currentLat = lat;
        currentLon = lon;

        if (activeMarker) {
            activeMarker.setLatLng([lat, lon]);
        }
        if (leafletMap) {
            if (zoom !== null) {
                leafletMap.setView([lat, lon], zoom);
            } else {
                leafletMap.panTo([lat, lon]);
            }
        }
        updateCoordsDisplay();
    }

    /**
     * Formats and displays coordinates in UI.
     */
    function updateCoordsDisplay() {
        const display = document.getElementById("ammonly-gps-coords-display");
        if (display) {
            display.textContent = `${currentLat.toFixed(7)}, ${currentLon.toFixed(7)}`;
        }
    }

    /**
     * Applies coordinates back to target form fields and closes modal.
     */
    function applySelectedCoordinates() {
        if (targetLatInput) {
            targetLatInput.value = currentLat.toFixed(7);
            targetLatInput.dispatchEvent(new Event("change", { bubbles: true }));
        }
        if (targetLonInput) {
            targetLonInput.value = currentLon.toFixed(7);
            targetLonInput.dispatchEvent(new Event("change", { bubbles: true }));
        }

        if (bsModalInstance) {
            bsModalInstance.hide();
        } else if (pickerModal) {
            pickerModal.classList.remove("show");
            pickerModal.style.display = "none";
        }

        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(tr("Record GPS coordinates updated."), "success");
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
