/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/uitypes/tags-input.js
 * @description TomSelect controller for the user-extensible Tags UIType (6013).
 *              Supports inline tag creation, blocked-tag rejection, and badge rendering.
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    function notify(type, message) {
        if (typeof root.showToast === "function") {
            root.showToast(type, message);
        } else if (typeof root.AmmonlyToast?.show === "function") {
            root.AmmonlyToast.show(message, type);
        } else if (typeof root.showToastNotification === "function") {
            root.showToastNotification(type, message, __t("Tags"));
        }
    }

    function isElementInitialized(el) {
        return Boolean(
            !el ||
            el.tomselect ||
            el.classList?.contains("tomselected") ||
            el.classList?.contains("ts-wrapper") ||
            el.dataset?.tsInitialized === "1"
        );
    }

    function buildTagRenderers() {
        return {
            option: (data, escape) => {
                const label = escape(data.text || data.label || data.value || "");
                return `<div class="d-flex align-items-center gap-1.5 py-1 px-2">` +
                    `<i class="bi bi-tag-fill text-azure small" aria-hidden="true"></i>` +
                    `<span class="fw-medium">${label}</span></div>`;
            },
            item: (data, escape) => {
                const label = escape(data.text || data.label || data.value || "");
                return `<div class="d-inline-flex align-items-center gap-1">` +
                    `<i class="bi bi-tag-fill text-azure small" aria-hidden="true"></i>` +
                    `<span>${label}</span></div>`;
            },
            option_create: (data, escape) => {
                const input = escape(data.input || "");
                const addLabel = escape(__t("Add new tag"));
                return `<div class="create py-1.5 px-2 text-primary fw-medium">` +
                    `<i class="bi bi-plus-circle-fill me-1" aria-hidden="true"></i>` +
                    `${addLabel}: <strong>${input}</strong></div>`;
            },
        };
    }

    function createTagInlineHandler(moduleId, fieldKey) {
        return (input, callback) => {
            const cleaned = String(input || "").trim();
            if (!cleaned) {
                callback();
                return;
            }
            if (!moduleId || Number.isNaN(moduleId) || moduleId <= 0) {
                callback({ value: cleaned, text: cleaned });
                return;
            }

            globalThis.AmmonlyApiClient.raw(`/api/v1/engine/tags/module/${moduleId}/inline`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                credentials: "same-origin",
                body: JSON.stringify({
                    label: cleaned,
                    field_key: fieldKey || "tags",
                }),
            })
                .then(async (resp) => {
                    const json = await resp.json();
                    if (!resp.ok || json.success === false) {
                        const msg = globalThis.AmmonlyApiClient.extractError(
                            json,
                            __t("Tag has been blocked by the administrator.")
                        );
                        notify("danger", msg);
                        callback();
                        return;
                    }
                    const tagData = json.data || {};
                    const resolvedLabel = tagData.label || cleaned;
                    callback({
                        value: resolvedLabel,
                        text: resolvedLabel,
                        code: tagData.value || cleaned,
                    });
                })
                .catch((err) => {
                    console.warn("[TagsInput] Inline tag registration failed:", err);
                    notify("danger", __t("Failed to register tag."));
                    callback();
                });
        };
    }

    /**
     * Initializes TomSelect on all `.engine-tags-tomselect` elements within scope.
     *
     * @param {ParentNode} [scope] Optional root DOM container.
     */
    function initTagsTomSelects(scope = document) {
        if (typeof root.TomSelect === "undefined") {
            return;
        }
        const rootEl = scope && typeof scope.querySelectorAll === "function" ? scope : document;
        const selects = rootEl.querySelectorAll(
            'select.engine-tags-tomselect:not([data-ts-initialized]), ' +
            'select[data-uitype="tags"]:not([data-ts-initialized])'
        );

        selects.forEach((el) => {
            if (isElementInitialized(el)) {
                return;
            }
            el.dataset.tsInitialized = "1";
            try {
                const isDisabled = el.disabled || el.hasAttribute("disabled");
                const isRequired = el.required || el.hasAttribute("required") || el.dataset.required === "1";
                const moduleId = Number.parseInt(el.dataset.moduleId || "0", 10);
                const fieldKey = el.dataset.fieldKey || "tags";

                el._ammonlyTomSelect = new root.TomSelect(el, {
                    plugins: isDisabled ? [] : ["remove_button"],
                    persist: true,
                    createOnBlur: true,
                    maxItems: null,
                    allowEmptyOption: !isRequired,
                    placeholder: el.dataset.placeholder || __t("Select or type a new tag..."),
                    createFilter: (input) => {
                        const trimmed = String(input || "").trim();
                        return trimmed.length > 0 && trimmed.length <= 128;
                    },
                    create: isDisabled ? false : createTagInlineHandler(moduleId, fieldKey),
                    render: buildTagRenderers(),
                });
                el._ammonlyTomSelect.control_input?.addEventListener?.("keydown", (ev) => {
                    if (ev.key === "Enter") { ev.preventDefault(); }
                }, true);
            } catch (err) {
                console.warn("[TagsInput] Error initializing tags TomSelect:", err);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => initTagsTomSelects(document));
    } else {
        initTagsTomSelects(document);
    }

    document.addEventListener("htmx:afterSwap", (e) => {
        initTagsTomSelects(e.target || document);
    });
    document.addEventListener("shown.bs.modal", (e) => {
        initTagsTomSelects(e.target || document);
    });

    function renderTagsDetailBadges(tagsBox, rawValue) {
        if (!tagsBox) {
            return;
        }
        let tagItems = [];
        if (Array.isArray(rawValue)) {
            tagItems = rawValue;
        } else if (typeof rawValue === "string" && rawValue.trim() !== "") {
            const trimmed = rawValue.trim();
            if (trimmed.startsWith("[")) {
                try {
                    tagItems = JSON.parse(trimmed);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                    tagItems = [];
                }
            } else {
                tagItems = trimmed.split(",");
            }
        }
        const cleanTags = tagItems.map((t) => String(t || "").trim()).filter(Boolean);
        clearDomNode(tagsBox);
        if (cleanTags.length === 0) {
            const emptySpan = document.createElement("span");
            emptySpan.className = "text-secondary engine-field-value-text";
            emptySpan.textContent = "-";
            tagsBox.appendChild(emptySpan);
            return;
        }
        cleanTags.forEach((tag) => {
            const badge = document.createElement("span");
            badge.className = "badge bg-azure-lt text-azure border d-inline-flex align-items-center gap-1";
            const icon = document.createElement("i");
            icon.className = "bi bi-tag-fill small";
            icon.setAttribute("aria-hidden", "true");
            const txt = document.createElement("span");
            txt.textContent = tag;
            badge.appendChild(icon);
            badge.appendChild(txt);
            tagsBox.appendChild(badge);
        });
    }

    function renderTagsGridCell(rawValue) {
        const wrapper = document.createElement("div");
        wrapper.className = "d-inline-flex flex-wrap gap-1 align-items-center";
        renderTagsDetailBadges(wrapper, rawValue);
        return wrapper;
    }

    if (root.AmmonlyGridCellRenderers?.UiTypeeCellRenderers) {
        const renderers = root.AmmonlyGridCellRenderers.UiTypeeCellRenderers;
        renderers.tags = renderTagsGridCell;
        const tagsId = root.AmmonlyUiTypes?.ID?.TAGS;
        if (tagsId) renderers[String(tagsId)] = renderTagsGridCell;
    }

    root.AmmonlyTagsInput = Object.freeze({
        initTagsTomSelects,
        renderTagsDetailBadges,
        renderTagsGridCell,
    });
})(globalThis);
