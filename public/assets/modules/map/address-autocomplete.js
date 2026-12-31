/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Maps Engine - Worldwide Address & City Autocomplete Component
 *
 * Attaches debounced address and city lookup to `address_street` and `address_city` inputs,
 * extracting structured international metadata (`addressdetails`) and coordinates.
 * Automatically suspends network requests when the geocoding integration is disabled.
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
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));
    const DEBOUNCE_MS = 300;
    const TARGET_SELECTOR =
        'input[name="address_street"]:not([data-autocomplete-bound="1"]), ' +
        'input[name="address_city"]:not([data-autocomplete-bound="1"])';

    let isIntegrationDisabled = false;

    /**
     * Initializes address and city autocompletion on any visible form inputs.
     *
     * @param {ParentNode} [root] Root node to search within.
     */
    function initAddressAutocomplete(root) {
        if (isIntegrationDisabled) {
            return;
        }
        const scope = root || document;
        const inputs = scope.querySelectorAll(TARGET_SELECTOR);

        inputs.forEach((input) => {
            attachAutocompleteToInput(input);
        });
    }

    /**
     * Attaches dropdown and event listeners to a specific street or city input.
     *
     * @param {HTMLInputElement} input Target input element.
     */
    function attachAutocompleteToInput(input) {
        input.dataset.autocompleteBound = "1";

        const form = input.closest("form");
        const parentGroup = input.closest(".engine-form-field-group") || input.parentElement;
        if (!form || !parentGroup) {
            return;
        }

        parentGroup.classList.add("ammonly-autocomplete-wrapper");

        const dropdown = document.createElement("ul");
        dropdown.className = "ammonly-autocomplete-dropdown d-none";
        dropdown.setAttribute("role", "listbox");
        dropdown.setAttribute(
            "aria-label",
            input.dataset.autocompleteAriaLabel || "Address and city suggestions"
        );
        parentGroup.appendChild(dropdown);

        let debounceTimer = null;
        let activeIndex = -1;

        input.addEventListener("input", () => {
            clearTimeout(debounceTimer);
            if (isIntegrationDisabled) {
                hideDropdown(dropdown);
                return;
            }
            const query = input.value.trim();
            if (query.length < 3) {
                hideDropdown(dropdown);
                return;
            }

            debounceTimer = setTimeout(async () => {
                const results = await fetchAddressSuggestions(query, form, input.name);
                activeIndex = -1;
                renderSuggestions(results, dropdown, form, input);
            }, DEBOUNCE_MS);
        });

        input.addEventListener("keydown", (e) => {
            const items = dropdown.querySelectorAll(".ammonly-autocomplete-item");
            if (items.length === 0 || dropdown.classList.contains("d-none")) {
                return;
            }

            if (e.key === "ArrowDown") {
                e.preventDefault();
                activeIndex = (activeIndex + 1) % items.length;
                updateActiveItem(items, activeIndex);
            } else if (e.key === "ArrowUp") {
                e.preventDefault();
                activeIndex = (activeIndex - 1 + items.length) % items.length;
                updateActiveItem(items, activeIndex);
            } else if (e.key === "Enter" && activeIndex >= 0) {
                e.preventDefault();
                items[activeIndex].click();
            } else if (e.key === "Escape") {
                hideDropdown(dropdown);
            }
        });

        document.addEventListener("click", (e) => {
            if (!parentGroup.contains(e.target)) {
                hideDropdown(dropdown);
            }
        });
    }

    /**
     * Fetches geocoded address or city suggestions from the backend API.
     *
     * @param {string}          query     Search query string.
     * @param {HTMLFormElement} form      Enclosing form element.
     * @param {string}          fieldName Triggering field name (`address_street` or `address_city`).
     * @returns {Promise<Array>} List of geocoded result items.
     */
    async function fetchAddressSuggestions(query, form, fieldName) {
        if (isIntegrationDisabled) {
            return [];
        }

        try {
            let effectiveQuery = query;
            if (fieldName === "address_street") {
                const cityEl = form.querySelector('input[name="address_city"]');
                const cityVal = cityEl ? cityEl.value.trim() : "";
                if (cityVal !== "" && !query.toLowerCase().includes(cityVal.toLowerCase())) {
                    effectiveQuery = `${query}, ${cityVal}`;
                }
            }

            const countryEl = form.querySelector(
                'input[name="address_country"], select[name="address_country"]'
            );
            const countryVal = countryEl ? countryEl.value.trim() : "";
            const lang = (document.documentElement.lang || "pl").slice(0, 2).toLowerCase();

            const params = new URLSearchParams({
                q: effectiveQuery,
                limit: "5",
                lang: lang,
            });
            if (countryVal !== "") {
                params.set("country", countryVal);
            }

            const resp = await globalThis.AmmonlyApiClient.raw(`/api/v1/maps/geocode?${params.toString()}`);
            if (!resp.ok) {
                return [];
            }
            const data = await resp.json();
            if (data?.enabled === false) {
                isIntegrationDisabled = true;
                return [];
            }

            return Array.isArray(data.results) ? data.results : [];
        } catch (err) {
            console.error("Address autocomplete fetch error:", err);
            return [];
        }
    }

    /**
     * Renders address suggestion items in the dropdown.
     */
    function renderSuggestions(results, dropdown, form, input) {
        clearDomNode(dropdown);
        if (results.length === 0) {
            hideDropdown(dropdown);
            return;
        }

        results.forEach((item, idx) => {
            const li = globalThis.AmmonlyDom.el("li", {
                className: "ammonly-autocomplete-item",
                role: "option",
                tabindex: "-1",
                dataset: { index: String(idx) },
            }, [
                globalThis.AmmonlyDom.el("div", "ammonly-autocomplete-item__title", [
                    item.label || item.address || "",
                ]),
                globalThis.AmmonlyDom.el("div", "ammonly-autocomplete-item__desc", [item.address || ""]),
            ]);

            li.addEventListener("click", () => {
                applyAddressToForm(item, form, input);
                hideDropdown(dropdown);
            });

            dropdown.appendChild(li);
        });

        dropdown.classList.remove("d-none");
    }

    function updateActiveItem(items, activeIndex) {
        items.forEach((it, i) => {
            if (i === activeIndex) {
                it.classList.add("ammonly-autocomplete-item--active");
                it.scrollIntoView({ block: "nearest" });
            } else {
                it.classList.remove("ammonly-autocomplete-item--active");
            }
        });
    }

    function hideDropdown(dropdown) {
        dropdown.classList.add("d-none");
        clearDomNode(dropdown);
    }

    function readMetaAddressFields(meta) {
        const street = String(
            meta.road || meta.pedestrian || meta.street || meta.residential
            || meta.footway || meta.square || meta.place || ""
        ).trim();
        const buildingNumber = String(meta.house_number || meta.street_number || "").trim();
        const postalCode = String(meta.postcode || meta.postal_code || "").trim();
        const city = String(
            meta.city || meta.town || meta.village || meta.municipality
            || meta.hamlet || meta.suburb || meta.city_district || ""
        ).trim();
        const rawCountry = String(meta.country_code || meta.country || "").trim();
        const normCountry = globalThis.AmmonlyCountryCatalog?.normalizeCode?.(rawCountry) || "";
        return {
            street,
            buildingNumber,
            postalCode,
            city,
            country: normCountry || (/^[A-Za-z]{2}$/.test(rawCountry) ? rawCountry.toUpperCase() : rawCountry),
        };
    }

    function fillFallbackStreetAndPostal(res, rawAddress, parts) {
        if (res.street === "" && parts.length > 0) {
            const bldMatch = parts[0].match(/\s(\d+[a-zA-Z]?([/-]\d+[a-zA-Z]?)?)$/);
            res.buildingNumber = res.buildingNumber || (bldMatch ? bldMatch[1] : "");
            res.street = bldMatch ? parts[0].replace(bldMatch[0], "").trim() : parts[0];
        }
        if (res.postalCode === "") {
            const intl = rawAddress.match(/\b([A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}|\d{2,5}[-\s]\d{2,4}|\d{4,6})\b/i);
            if (intl) {
                res.postalCode = intl[1].trim();
            }
        }
    }

    function fillFallbackCityAndCountry(res, parts) {
        if (res.city === "" && parts.length > 1) {
            const candidate = parts.find(
                (p, i) => i > 0 && i < parts.length - 1 && p !== res.postalCode && !/^\d+$/.test(p)
            );
            res.city = (candidate || parts[1]).replace(res.postalCode, "").trim();
        }
        const lastPart = parts.at(-1);
        const isCountryPart = parts.length > 1 && lastPart !== res.city
            && lastPart !== res.postalCode && !/\d/.test(lastPart);
        if (res.country === "" && isCountryPart) {
            res.country = globalThis.AmmonlyCountryCatalog?.normalizeCode?.(lastPart) || lastPart;
        }
    }

    /**
     * Extracts structured international address components from `item.metadata` with fallback.
     *
     * @param {Object} item Geocoding API candidate item.
     * @returns {{street: string, buildingNumber: string, postalCode: string, city: string, country: string}}
     */
    function extractStructuredAddress(item) {
        const meta = item && typeof item.metadata === "object" && item.metadata !== null ? item.metadata : {};
        const res = readMetaAddressFields(meta);
        const rawAddress = String(item.address || item.label || "");
        const parts = rawAddress.split(",").map((p) => p.trim()).filter(Boolean);
        fillFallbackStreetAndPostal(res, rawAddress, parts);
        fillFallbackCityAndCountry(res, parts);
        return res;
    }

    function setFormFieldIfNonEmpty(form, fieldName, value) {
        const el = form.querySelector(`input[name="${fieldName}"], select[name="${fieldName}"]`);
        if (!el || value === "") {
            return;
        }
        const nextVal = el.tagName === "SELECT"
            ? (globalThis.AmmonlyCountryCatalog?.normalizeCode?.(value) || value.toUpperCase())
            : value;
        if (el.tomselect && typeof el.tomselect.setValue === "function") {
            el.tomselect.setValue(nextVal, true);
        } else {
            el.value = nextVal;
        }
        triggerEvent(el, "change");
    }

    /**
     * Applies selected address or city candidate to corresponding form fields.
     */
    function applyAddressToForm(item, form, triggerInput) {
        const parsed = extractStructuredAddress(item);
        const isCityMode = triggerInput.name === "address_city";
        if (!isCityMode) {
            setFormFieldIfNonEmpty(form, "address_street", parsed.street);
            setFormFieldIfNonEmpty(form, "address_building_number", parsed.buildingNumber);
        }
        const fallbackCity = isCityMode ? (item.label || parsed.street) : "";
        setFormFieldIfNonEmpty(form, "address_city", parsed.city || fallbackCity);
        const postalInput = form.querySelector('input[name="address_postal_code"]');
        if (!isCityMode || !postalInput || postalInput.value.trim() === "") {
            setFormFieldIfNonEmpty(form, "address_postal_code", parsed.postalCode);
        }
        setFormFieldIfNonEmpty(form, "address_country", parsed.country);
        applyCoordinates(form, item);
        showGeocodedIndicator(triggerInput);
    }

    function applyCoordinates(form, item) {
        const latInput = form.querySelector('input[name="address_latitude"]');
        const lonInput = form.querySelector('input[name="address_longitude"]');
        if (latInput && item.latitude !== undefined && item.latitude !== null) {
            latInput.value = String(item.latitude);
            triggerEvent(latInput, "change");
        }
        if (lonInput && item.longitude !== undefined && item.longitude !== null) {
            lonInput.value = String(item.longitude);
            triggerEvent(lonInput, "change");
        }
    }

    function showGeocodedIndicator(input) {
        let badge = input.parentElement.querySelector(".ammonly-geocode-badge");
        if (!badge) {
            badge = document.createElement("span");
            badge.className = "ammonly-geocode-badge text-success small ms-2";
            input.parentElement.appendChild(badge);
        }
        const label = input.dataset.gpsResolvedLabel || "GPS coordinates resolved";
        globalThis.AmmonlyDom.setChildren(badge, [
            globalThis.AmmonlyDom.icon("bi bi-geo-alt-fill"),
            " " + label,
        ]);
        setTimeout(() => {
            if (badge?.parentNode) {
                badge.remove();
            }
        }, 3500);
    }

    function triggerEvent(el, type) {
        const evt = new Event(type, { bubbles: true });
        el.dispatchEvent(evt);
    }


    document.addEventListener("DOMContentLoaded", () => {
        initAddressAutocomplete(document);
    });

    document.addEventListener("htmx:afterSwap", (e) => {
        if (e.detail && e.detail.target) {
            initAddressAutocomplete(e.detail.target);
        }
    });

    globalThis.AmmonlyAddressAutocomplete = {
        init: initAddressAutocomplete,
        extractStructuredAddress: extractStructuredAddress,
    };
})();
