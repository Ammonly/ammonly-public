/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - TomSelect Inputs Manager.
 *
 * Configures TomSelect controls for record forms: generic picklists,
 * asynchronous user autocomplete with avatars, icon selector, and email domain tags.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Checks whether an element is already initialized or wrapped by TomSelect.
     *
     * @param {Element|null} el Target DOM element.
     * @returns {boolean} True if element already has TomSelect instance or wrapper.
     */
    function isElementInitialized(el) {
        return Boolean(
            !el ||
            el.tomselect ||
            el.classList?.contains("tomselected") ||
            el.classList?.contains("ts-wrapper") ||
            el.dataset?.tsInitialized === "1"
        );
    }

    /**
     * Initializes generic multi-select TomSelect picklists.
     */
    function initTomSelects() {
        if (typeof root.TomSelect === "undefined") {
            return;
        }

        const selects = document.querySelectorAll(
            'select.form-select[multiple]:not([data-ts-initialized]):not([id*="owner_id"])' +
            ':not(.engine-tags-tomselect):not([data-uitype="tags"])'
        );
        selects.forEach((el) => {
            if (isElementInitialized(el)) {
                return;
            }
            el.dataset.tsInitialized = "1";
            try {
                const isRequired = el.required || el.hasAttribute("required") || el.dataset.required === "1";
                const isDisabled = el.disabled || el.hasAttribute("disabled");
                el._ammonlyTomSelect = new root.TomSelect(el, {
                    plugins: isDisabled ? [] : ["remove_button"],
                    persist: false,
                    create: false,
                    maxItems: null,
                    allowEmptyOption: !isRequired,
                });
            } catch (err) {
                console.warn("[TomSelect] Error initializing multi-select:", err);
            }
        });
    }

    /**
     * Initializes user autocomplete TomSelect with remote search and avatar previews.
     */
    function initUserTomSelects() {
        if (typeof root.TomSelect === "undefined") {
            return;
        }

        const userSelects = document.querySelectorAll(
            'select[name="owner_id"]:not([data-ts-initialized]), ' +
            'select[name="assigned_user_id"]:not([data-ts-initialized]), ' +
            'select[data-autocomplete-type="user"]:not([data-ts-initialized])'
        );

        userSelects.forEach((el) => {
            if (isElementInitialized(el)) {
                return;
            }
            el.dataset.tsInitialized = "1";
            try {
                const autocompleteUrl = el.dataset.autocompleteUrl || "/api/v1/users/autocomplete";
                const isRequired = el.required || el.hasAttribute("required") || el.dataset.required === "1";

            const ts = new root.TomSelect(el, {
                valueField: "id",
                labelField: "username",
                searchField: ["username", "email", "label"],
                create: false,
                maxItems: 1,
                allowEmptyOption: !isRequired,
                load: async (query, callback) => {
                    try {
                        const url = `${autocompleteUrl}?q=${encodeURIComponent(query || "")}&limit=50`;
                        const response = await globalThis.AmmonlyApiClient.raw(url, {
                            headers: { Accept: "application/json" },
                        });
                        if (!response.ok) {
                            callback();
                            return;
                        }
                        const json = await response.json();
                        callback(json.data || json);
                    } catch {
                        callback();
                    }
                },
                render: buildUserTomSelectRenderers(),
            });

            ts.on("change", (value) => handleUserTomSelectChange(ts, value));
            } catch (err) {
                console.warn("[TomSelect] Error initializing user select:", err);
            }
        });
    }

    function buildUserTomSelectRenderers() {
        return {
            option: (data, escape) => {
                const isGroup = data.is_group_header || data.is_header;
                if (isGroup) {
                    const label = escape(data.label || data.value || "");
                    return `<div class="px-2 py-1 text-uppercase text-secondary fw-bold small">${label}</div>`;
                }
                const name = escape(data.username || data.label || data.text || "");
                const isStruct = String(data.owner_type || "") === "structure"
                    || String(data.type || "") === "structure";
                const iconClass = isStruct ? "bi bi-diagram-3-fill text-azure" : "bi bi-person-fill text-primary";
                const preview = escape(data.users_preview || "");
                const subtext = preview
                    ? `<div class="text-secondary small text-truncate">`
                        + `<i class="bi bi-people me-1"></i>${preview}</div>`
                    : "";
                const disabledAttr = data.disabled ? ' style="opacity: 0.55; cursor: not-allowed;"' : "";
                const cls = `px-2 py-1.5${data.disabled ? " disabled" : ""}`;
                return `<div class="${cls}"${disabledAttr}>` +
                    `<div class="d-flex align-items-center gap-1.5"><i class="${iconClass}"></i>` +
                    `<span class="fw-semibold text-truncate">${name}</span></div>${subtext}</div>`;
            },
            item: (data, escape) => {
                const label = escape(data.username || data.label || data.text || data.id || "");
                const isStruct = String(data.owner_type || "") === "structure"
                    || String(data.type || "") === "structure";
                const iconClass = isStruct ? "bi bi-diagram-3-fill text-azure" : "bi bi-person-fill text-primary";
                return `<div class="d-flex align-items-center gap-1.5"><i class="${iconClass}"></i>` +
                    `<span>${label}</span></div>`;
            },
        };
    }

    function handleUserTomSelectChange(ts, value) {
        const selectedData = ts.options[value];
        const ownerTypeInput = document.getElementById("field-owner-type")
            || document.querySelector('input[name="owner_type"]');
        if (ownerTypeInput && selectedData) {
            const isStruct = selectedData.type === "structure";
            ownerTypeInput.value = selectedData.owner_type || (isStruct ? "structure" : "user");
        }
    }

    /**
     * Initializes Bootstrap icon selector with live preview rendering.
     */
    function initIconTomSelects() {
        if (typeof root.TomSelect === "undefined") {
            return;
        }

        const iconList = root.AMMONLY_BOOTSTRAP_ICONS || [];
        const selects = document.querySelectorAll(
            'select[data-uitype="icon"]:not([data-ts-initialized]), ' +
            'select.engine-icon-select:not([data-ts-initialized])'
        );

        selects.forEach((el) => {
            if (isElementInitialized(el)) {
                return;
            }
            el.dataset.tsInitialized = "1";
            try {
                const isRequired = el.required || el.hasAttribute("required") || el.dataset.required === "1";
                const currentVal = String(el.value || "").trim();
                const seedIcons = iconList.slice(0, 60);
                if (currentVal && !seedIcons.some((item) => item.value === currentVal)) {
                    const matched = iconList.find((item) => item.value === currentVal);
                    seedIcons.unshift(matched || { value: currentVal, label: currentVal });
                }
                el._ammonlyTomSelect = new root.TomSelect(el, {
                    options: seedIcons,
                    maxOptions: 60,
                    valueField: "value",
                    labelField: "label",
                    searchField: ["value", "label"],
                    shouldLoad: (query) => query.length >= 1,
                    load: (query, callback) => {
                        const q = String(query || "").trim().toLowerCase();
                        if (!q) {
                            callback(iconList.slice(0, 60));
                            return;
                        }
                        const hits = [];
                        for (let i = 0; i < iconList.length && hits.length < 60; i++) {
                            const item = iconList[i];
                            if (
                                String(item.value || "").toLowerCase().includes(q)
                                || String(item.label || "").toLowerCase().includes(q)
                            ) {
                                hits.push(item);
                            }
                        }
                        callback(hits);
                    },
                    create: (input) => {
                        const val = input.startsWith("bi ") ? input : (`bi bi-${input.replace(/^bi-/, "")}`);
                        return { value: val, label: val };
                    },
                    maxItems: 1,
                    allowEmptyOption: !isRequired,
                    render: {
                        option: (data, escape) => {
                            const iconClass = escape(data.value);
                            const label = escape(data.label || data.value);
                            return `<div class="d-flex align-items-center gap-2 py-1 px-2">` +
                                `<i class="${iconClass} fs-3 text-secondary"></i><span>${label}</span></div>`;
                        },
                        item: (data, escape) => {
                            const iconClass = escape(data.value);
                            const label = escape(data.label || data.value);
                            return `<div class="d-flex align-items-center gap-2">` +
                                `<i class="${iconClass} text-primary"></i><span>${label}</span></div>`;
                        },
                    },
                });
            } catch (err) {
                console.warn("[TomSelect] Error initializing icon select:", err);
            }
        });
    }

    /**
     * Initializes domain tags TomSelect with strict domain regex validation.
     */
    function initDomainTomSelects() {
        if (typeof root.TomSelect === "undefined") {
            return;
        }

        const domainRegex = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i;
        const cleanDomainInput = (raw) => {
            if (!raw) {
                return "";
            }
            let cleaned = String(raw).trim().toLowerCase();
            cleaned = cleaned.replace(/^[a-z]+:\/\//i, "");
            const cutIdx = cleaned.search(/[/:?#]/);
            if (cutIdx !== -1) {
                cleaned = cleaned.slice(0, cutIdx);
            }
            const atIdx = cleaned.lastIndexOf("@");
            if (atIdx !== -1) {
                cleaned = cleaned.slice(atIdx + 1);
            }
            while (cleaned.startsWith(".")) cleaned = cleaned.slice(1);
            while (cleaned.endsWith(".")) cleaned = cleaned.slice(0, -1);
            return cleaned;
        };

        const selects = document.querySelectorAll(
            'select[data-uitype="domain_list"]:not([data-ts-initialized]), ' +
            'select[name="allowed_domains[]"]:not([data-ts-initialized])'
        );

        selects.forEach((el) => {
            if (isElementInitialized(el)) {
                return;
            }
            el.dataset.tsInitialized = "1";
            try {
                el._ammonlyTomSelect = new root.TomSelect(el, {
                    plugins: ["remove_button"],
                    persist: true,
                    maxItems: null,
                    placeholder: el.dataset.placeholder || __t("Enter domain and press Enter"),
                    createOnBlur: true,
                    createFilter: (input) => {
                        const cleaned = cleanDomainInput(input);
                        return Boolean(cleaned && cleaned.length <= 253 && domainRegex.test(cleaned));
                    },
                    create: (input) => {
                        const cleaned = cleanDomainInput(input);
                        return { value: cleaned, text: cleaned };
                    },
                });
            } catch (err) {
                console.warn("[TomSelect] Error initializing domain select:", err);
            }
        });
    }

    /**
     * Disposes all active TomSelect instances within a container before HTMX DOM removal.
     *
     * @param {Element|Document|null} container Root container being cleaned up.
     */
    function cleanupTomSelects(container) {
        if (!container || typeof container.querySelectorAll !== "function") {
            return;
        }
        const nodes = container.querySelectorAll("select.tomselected, input.tomselected, [data-ts-initialized]");
        nodes.forEach((node) => {
            try {
                if (node.tomselect && typeof node.tomselect.destroy === "function") {
                    node.tomselect.destroy();
                }
            } catch (err) {
                console.warn("[TomSelect] Error destroying instance during cleanup:", err);
            }
        });
    }

    if (typeof document !== "undefined") {
        document.addEventListener("htmx:beforeCleanupElement", (event) => {
            const target = event.detail?.elt || event.target;
            if (target) {
                cleanupTomSelects(target);
            }
        });
    }

    function initCountryTomSelects(scope) {
        root.AmmonlyCountryCatalog?.initCountryTomSelects?.(scope || document);
    }

    root.AmmonlyRecordFormTomSelect = Object.freeze({
        initTomSelects,
        initUserTomSelects,
        initIconTomSelects,
        initDomainTomSelects,
        initCountryTomSelects,
        cleanupTomSelects,
        initAll: () => {
            try { initCountryTomSelects(); } catch (e) { console.warn(e); }
            try { initTomSelects(); } catch (e) { console.warn(e); }
            try { initUserTomSelects(); } catch (e) { console.warn(e); }
            try { initIconTomSelects(); } catch (e) { console.warn(e); }
            try { initDomainTomSelects(); } catch (e) { console.warn(e); }
            try { root.AmmonlyTagsInput?.initTagsTomSelects?.(); } catch (e) { console.warn(e); }
        },
    });
})(globalThis);
