/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Payload Extractor & Redirect Resolver.
 *
 * Extracts form data into structured JSON payloads, serializes multi-selects,
 * attaches profile permission matrix and inventory line items, parses server errors,
 * and resolves redirect destinations.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function appendFormFieldEntry(payload, key, value) {
        if (key.endsWith("[]")) {
            const cleanKey = key.slice(0, -2);
            if (!Array.isArray(payload[cleanKey])) {
                payload[cleanKey] = [];
            }
            payload[cleanKey].push(value);
        } else if (payload[key] !== undefined) {
            if (!Array.isArray(payload[key])) {
                payload[key] = [payload[key]];
            }
            payload[key].push(value);
        } else {
            payload[key] = value;
        }
    }

    function populateMissingMultiSelects(form, payload) {
        form.querySelectorAll("select[multiple]").forEach((select) => {
            if (select.name) {
                const cleanKey = select.name.replace(/\[\]$/, "");
                if (payload[cleanKey] === undefined) {
                    payload[cleanKey] = [];
                }
            }
        });
    }

    function populateMissingCheckboxes(form, payload) {
        form.querySelectorAll('input[type="checkbox"]').forEach((checkbox) => {
            const name = checkbox.name;
            if (name && !name.endsWith("[]") && payload[name] === undefined) {
                payload[name] = 0;
            }
        });
    }

    /**
     * Extracts form data into JSON payload.
     *
     * @param {HTMLFormElement} form Form element.
     * @returns {object} Serialized payload.
     */
    function extractFormData(form) {
        const formData = new FormData(form);
        const payload = {};

        formData.forEach((value, key) => {
            appendFormFieldEntry(payload, key, value);
        });

        populateMissingMultiSelects(form, payload);
        populateMissingCheckboxes(form, payload);
        attachProfileMatrixIfPresent(payload);
        attachInventoryItemsIfPresent(payload);

        return payload;
    }

    function attachProfileMatrixIfPresent(payload) {
        const panel = document.querySelector(".profiles-panel");
        if (panel?._profileMatrixManager) {
            const manager = panel._profileMatrixManager;
            if (typeof manager.collectMatrixState === "function") {
                payload.matrix = manager.collectMatrixState();
            }
        }
    }

    function attachInventoryItemsIfPresent(payload) {
        const invForm = document.querySelector('[id^="inventory-items-form-"]');
        if (!invForm) {
            return;
        }

        const invData = new FormData(invForm);
        const items = [];
        const itemRegex = /^items\[(\d+)\]\[(\w+)\]$/;

        invData.forEach((val, key) => {
            const match = key.match(itemRegex);
            if (match) {
                const idx = Number.parseInt(match[1], 10);
                const field = match[2];
                if (!items[idx]) {
                    items[idx] = {};
                }
                items[idx][field] = val;
            }
        });

        const compactItems = items.filter((it) => it && typeof it === "object" && Object.keys(it).length > 0);
        if (compactItems.length > 0) {
            payload.inventory_items = compactItems;
        }
    }

    /**
     * Resolves server response error map.
     *
     * @param {object} json Server JSON response.
     * @returns {object} Error dictionary.
     */
    function resolveServerErrors(json) {
        if (json.errors && typeof json.errors === "object") {
            return json.errors;
        }
        if (json.data?.errors && typeof json.data.errors === "object") {
            return json.data.errors;
        }
        const message = json.message || __t("An error occurred during form validation.");
        return { general: message };
    }

    function resolveSanitizedReturnUrl(returnUrlParam, safeRedirector) {
        if (!returnUrlParam) {
            return null;
        }
        if (typeof safeRedirector?.sanitizeUrl === "function") {
            const sanitized = safeRedirector.sanitizeUrl(returnUrlParam, "");
            return (sanitized && sanitized.startsWith("/") && !sanitized.startsWith("//")) ? sanitized : null;
        }
        try {
            const parsed = new URL(returnUrlParam, globalThis.location.origin);
            if (parsed.origin === globalThis.location.origin && !parsed.pathname.includes("\\")) {
                return parsed.pathname + parsed.search + parsed.hash;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return null;
    }

    /**
     * Computes destination URL after successful record save.
     *
     * @param {HTMLFormElement} form Form element.
     * @param {string} mode 'create' or 'edit'.
     * @param {string} redirectUrl Fallback redirect URL.
     * @param {object} json Server response payload.
     * @returns {string} Final redirect target.
     */
    function computeTargetRedirect(form, mode, redirectUrl, json) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const returnUrl = resolveSanitizedReturnUrl(urlParams.get("return_url"), root.AmmonlySafeRedirector);
        if (returnUrl) {
            return returnUrl;
        }

        const rawRoute = form.dataset.routeUrl || form.dataset.redirectUrl || "";
        const baseRoute = rawRoute.replace(/\/$/, "");
        const rawId = json?.data?.id || form.dataset.id;
        const targetRecordId = (rawId && /^[a-zA-Z0-9_-]+$/.test(String(rawId))) ? String(rawId) : "";

        if (mode === "create" && targetRecordId && form.dataset.module && baseRoute) {
            return `${baseRoute}/${targetRecordId}`;
        }

        return redirectUrl || "/";
    }

    root.AmmonlyRecordFormPayload = Object.freeze({
        extractFormData,
        resolveServerErrors,
        computeTargetRedirect,
    });
})(globalThis);
