/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cards-render.js
 * @description Safe DOM renderer for Business Cards (`cards` view) and Live Card Preview in the customizer modal.
 * @module EngineGrid/CardsRender
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SENTINEL_NONE = "none";
    const ATTR_ARIA_HIDDEN = "aria-hidden";
    const configByModule = new Map();
    const fieldsMetaByModule = new Map();

    function parseJsonSafe(raw, fallback) {
        if (!raw || typeof raw !== "string") return fallback;
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === "object" ? parsed : fallback;
        } catch {
            return fallback;
        }
    }

    function sanitizeAvatarUrl(url) {
        if (!url || typeof url !== "string") return "";
        const trimmed = url.trim();
        if (/^https?:\/\//i.test(trimmed) || /^\/(?!\/)/.test(trimmed)) return trimmed;
        return /^data:image\/(?:png|jpeg|jpg|gif|webp|svg\+xml);base64,[a-z0-9+/=]+$/i.test(trimmed) ? trimmed : "";
    }

    function getWorkspaceEl(moduleName) {
        return document.getElementById(`grid-cards-workspace-${moduleName}`);
    }

    function getCardConfig(moduleName) {
        if (configByModule.has(moduleName)) return configByModule.get(moduleName);
        const cfg = parseJsonSafe(getWorkspaceEl(moduleName)?.dataset.cardConfig, {
            avatar_field: null, title_fields: ["name"], subtitle_field: null, badge_field: null,
            body_fields: [], density: "standard", show_labels: false, hide_empty: true, show_quick_actions: true,
        });
        configByModule.set(moduleName, cfg);
        return cfg;
    }

    function setCardConfig(moduleName, newConfig) {
        if (!newConfig || typeof newConfig !== "object") return;
        configByModule.set(moduleName, newConfig);
        const gridEl = document.getElementById(`grid-cards-grid-${moduleName}`);
        if (gridEl && newConfig.density) gridEl.dataset.density = String(newConfig.density);
    }

    function getFieldsMetaMap(moduleName) {
        if (fieldsMetaByModule.has(moduleName)) return fieldsMetaByModule.get(moduleName);
        const list = parseJsonSafe(getWorkspaceEl(moduleName)?.dataset.fieldsMeta, []);
        const map = {};
        if (Array.isArray(list)) {
            for (const item of list) {
                if (item?.key) map[item.key] = item;
            }
        }
        fieldsMetaByModule.set(moduleName, map);
        return map;
    }

    function readDisplayString(record, key) {
        if (!record || !key || key === SENTINEL_NONE) return "";
        const raw = record[`${key}_display`] ?? record[`${key}_label`] ?? record[key];
        if (raw === null || raw === undefined) return "";
        if (typeof raw === "object") {
            return Array.isArray(raw) ? raw.map((x) => x?.name || x?.label || String(x)).join(", ") : "";
        }
        return String(raw).trim();
    }

    function computeInitials(record, titleText) {
        const explicit = readDisplayString(record, "initials");
        if (explicit !== "") return explicit.slice(0, 3).toUpperCase();
        const parts = String(titleText || "").trim().split(/\s+/).filter(Boolean);
        if (parts.length >= 2) return (parts[0].charAt(0) + parts.at(-1).charAt(0)).toUpperCase();
        return parts.length === 1 ? parts[0].slice(0, 2).toUpperCase() : "#";
    }

    function createAvatarElement(record, config, titleText) {
        const wrap = Object.assign(document.createElement("div"), { className: "ammonly-vcard__avatar" });
        const slot = config.avatar_field;
        const safeUrl = sanitizeAvatarUrl(String((slot && slot !== SENTINEL_NONE ? record?.[slot] : "") ?? ""));
        if (safeUrl) {
            wrap.appendChild(Object.assign(document.createElement("img"), {
                src: safeUrl, alt: "", width: 46, height: 46, loading: "lazy",
            }));
        } else {
            wrap.textContent = computeInitials(record, titleText);
        }
        return wrap;
    }

    function renderFormattedValueNode(record, key, meta, moduleName) {
        const renderers = globalThis.AmmonlyGridCellRenderers?.UiTypeCellRenderers || {};
        const uitype = meta?.uitype || "string_input";
        const fn = renderers[uitype]
            || ((uitype === "tags" || uitype === "6013") ? globalThis.AmmonlyTagsInput?.renderTagsGridCell : null);
        if (typeof fn === "function") {
            const node = fn(
                record?.[key], key, record, meta?.relationModule || "", moduleName, Boolean(meta?.canViewRelation)
            );
            if (node instanceof Node) return node;
        }
        const fallbackText = readDisplayString(record, key);
        return document.createTextNode(fallbackText !== "" ? fallbackText : "—");
    }

    function createCardControls(record, moduleName, state, titleText) {
        const controls = Object.assign(document.createElement("div"), { className: "ammonly-vcard__controls" });
        const recordId = String(record?.id ?? "").replaceAll(/\s+/g, "");
        if (!recordId || state?.isPreview) return controls;

        const cb = Object.assign(document.createElement("input"), {
            type: "checkbox",
            className: "form-check-input engine-select-row-checkbox m-0 me-1 cursor-pointer",
            disabled: Boolean(record.is_system || record.is_system_account),
        });
        cb.dataset.module = moduleName;
        cb.dataset.recordId = recordId;
        cb.setAttribute("aria-label", `${__t("Select")} ${titleText}`);
        controls.appendChild(cb);

        const formatter = globalThis.AmmonlyGridFormatter;
        const menuBuilder = globalThis.AmmonlyGridRowActionsMenu;
        if (menuBuilder?.buildActionsContainerHtml && formatter?.buildRecordUrl) {
            const safeTitle = formatter.escapeHtml ? formatter.escapeHtml(titleText) : titleText;
            const actionsHtml = menuBuilder.buildActionsContainerHtml({
                record, recordId, safeTitle, routeBase: state?.routeBase || `/${moduleName}`,
                isWritable: state?.isWritable !== false, moduleName, state, buildRecordUrl: formatter.buildRecordUrl,
            });
            const menuWrap = Object.assign(document.createElement("div"), {
                className: "engine-row-actions dropdown d-inline-flex align-items-center",
            });
            menuWrap.innerHTML = globalThis.trustedTypes?.defaultPolicy
                ? globalThis.trustedTypes.defaultPolicy.createHTML(actionsHtml)
                : actionsHtml;
            controls.appendChild(menuWrap);
        }
        return controls;
    }

    function buildTitleText(record, titleFields) {
        const keys = Array.isArray(titleFields) && titleFields.length > 0 ? titleFields : ["name"];
        const parts = keys.map((k) => readDisplayString(record, k)).filter(Boolean);
        return parts.length > 0 ? parts.join(" ") : `#${record?.id ?? "1"}`;
    }

    function createCardHeader(record, config, metaMap, moduleName, state) {
        const top = Object.assign(document.createElement("div"), { className: "ammonly-vcard__top" });
        const identity = Object.assign(document.createElement("div"), { className: "ammonly-vcard__identity" });
        const titleText = buildTitleText(record, config.title_fields);
        identity.appendChild(createAvatarElement(record, config, titleText));

        const headings = Object.assign(document.createElement("div"), { className: "ammonly-vcard__headings" });
        const h3 = Object.assign(document.createElement("h3"), { className: "ammonly-vcard__title" });
        const recordId = String(record?.id ?? "").replaceAll(/\s+/g, "");
        if (recordId && !state?.isPreview && globalThis.AmmonlyGridFormatter?.buildRecordUrl) {
            h3.appendChild(Object.assign(document.createElement("a"), {
                className: "ammonly-vcard__title-link",
                href: globalThis.AmmonlyGridFormatter.buildRecordUrl(
                    state?.routeBase || `/${moduleName}`, recordId, state
                ),
                textContent: titleText,
            }));
        } else {
            h3.textContent = titleText;
        }
        headings.appendChild(h3);

        const subStr = readDisplayString(record, config.subtitle_field);
        if (subStr !== "") {
            headings.appendChild(Object.assign(document.createElement("div"), {
                className: "ammonly-vcard__subtitle", textContent: subStr, title: subStr,
            }));
        }
        const badgeKey = config.badge_field;
        if (badgeKey && badgeKey !== SENTINEL_NONE && readDisplayString(record, badgeKey) !== "") {
            const badgeWrap = Object.assign(document.createElement("div"), { className: "ammonly-vcard__badge-wrap" });
            badgeWrap.appendChild(renderFormattedValueNode(record, badgeKey, metaMap[badgeKey], moduleName));
            headings.appendChild(badgeWrap);
        }

        identity.appendChild(headings);
        top.append(identity, createCardControls(record, moduleName, state, titleText));
        return top;
    }

    function createCardBody(record, config, metaMap, moduleName) {
        const body = Object.assign(document.createElement("div"), { className: "ammonly-vcard__body" });
        const keys = Array.isArray(config.body_fields) ? config.body_fields : [];
        let renderedCount = 0;
        for (const key of keys) {
            if (config.hide_empty && readDisplayString(record, key) === "") continue;
            const meta = metaMap[key] || { key, label: key, icon: "bi bi-dot", uitype: "string_input" };
            const row = Object.assign(document.createElement("div"), { className: "ammonly-vcard__field" });
            const icon = Object.assign(document.createElement("i"), {
                className: `${meta.icon || "bi bi-dot"} ammonly-vcard__field-icon`, title: meta.label || key,
            });
            icon.setAttribute(ATTR_ARIA_HIDDEN, "true");
            row.appendChild(icon);
            if (config.show_labels) {
                row.appendChild(Object.assign(document.createElement("span"), {
                    className: "ammonly-vcard__field-label", textContent: `${meta.label || key}:`,
                }));
            }
            const valWrap = Object.assign(document.createElement("div"), { className: "ammonly-vcard__field-val" });
            valWrap.appendChild(renderFormattedValueNode(record, key, meta, moduleName));
            row.appendChild(valWrap);
            body.appendChild(row);
            renderedCount++;
        }
        if (renderedCount === 0) body.classList.add("d-none");
        return body;
    }

    function createQuickActionLink(href, iconCls, labelText) {
        const a = Object.assign(document.createElement("a"), { className: "ammonly-vcard__quick-btn", href });
        const icon = Object.assign(document.createElement("i"), { className: iconCls });
        icon.setAttribute(ATTR_ARIA_HIDDEN, "true");
        a.append(icon, document.createTextNode(labelText));
        return a;
    }

    function createCardQuickActions(record, config, metaMap) {
        const footer = Object.assign(document.createElement("div"), { className: "ammonly-vcard__footer" });
        if (!config.show_quick_actions) {
            footer.classList.add("d-none");
            return footer;
        }
        let count = 0;
        const emailRaw = metaMap.email ? readDisplayString(record, "email") : "";
        if (/^[^\s@]+@(?:[^\s@.]+\.)+[^\s@.]+$/.test(emailRaw)) {
            footer.appendChild(createQuickActionLink(`mailto:${emailRaw}`, "bi bi-envelope", __t("Email")));
            count++;
        }
        const cleanTel = (metaMap.phone ? readDisplayString(record, "phone") : "").replaceAll(/[^\d+]/g, "");
        if (cleanTel.length >= 5) {
            footer.appendChild(createQuickActionLink(`tel:${cleanTel}`, "bi bi-telephone", __t("Call")));
            count++;
        }
        if (count === 0) footer.classList.add("d-none");
        return footer;
    }

    function createCardElement(record, config, metaMap, moduleName, state) {
        const card = Object.assign(document.createElement("article"), { className: "ammonly-vcard" });
        card.setAttribute("role", "listitem");
        if (record?.id !== undefined && record?.id !== null) card.dataset.recordId = String(record.id);
        card.append(
            createCardHeader(record, config, metaMap, moduleName, state),
            createCardBody(record, config, metaMap, moduleName),
            createCardQuickActions(record, config, metaMap)
        );
        return card;
    }

    function renderCards(moduleName, records, state) {
        const gridEl = document.getElementById(`grid-cards-grid-${moduleName}`);
        if (!gridEl) return;
        const config = getCardConfig(moduleName);
        gridEl.dataset.density = config.density || "standard";
        if (!Array.isArray(records) || records.length === 0) {
            const empty = Object.assign(document.createElement("div"), {
                className: "text-center py-5 text-secondary w-100",
            });
            empty.style.gridColumn = "1 / -1";
            const icon = Object.assign(document.createElement("i"), {
                className: "bi bi-person-vcard fs-2 d-block mb-2",
            });
            icon.setAttribute(ATTR_ARIA_HIDDEN, "true");
            empty.append(icon, document.createTextNode(__t("No records found.")));
            gridEl.replaceChildren(empty);
            return;
        }
        const metaMap = getFieldsMetaMap(moduleName);
        const frag = document.createDocumentFragment();
        for (const rec of records) {
            frag.appendChild(createCardElement(rec, config, metaMap, moduleName, state));
        }
        gridEl.replaceChildren(frag);
    }

    function buildSyntheticSampleRecord(metaMap) {
        const sample = {
            id: 1, first_name: "Jan", last_name: "Kowalski", job_title: "Senior Specialist",
            email: "jan.kowalski@example.org", phone: "+48 600 100 200", status: "active",
        };
        for (const [key, meta] of Object.entries(metaMap)) {
            if (!(key in sample) && meta.uitype !== "avatar_picker") sample[key] = meta.label || key;
        }
        return sample;
    }

    function renderPreviewCard(containerEl, draftConfig, moduleName, sampleRecord) {
        if (!containerEl) return;
        const metaMap = getFieldsMetaMap(moduleName);
        const rec = sampleRecord || buildSyntheticSampleRecord(metaMap);
        containerEl.replaceChildren(createCardElement(rec, draftConfig, metaMap, moduleName, { isPreview: true }));
    }

    function renderLoading(moduleName) {
        const gridEl = document.getElementById(`grid-cards-grid-${moduleName}`);
        if (!gridEl) return;
        const wrap = Object.assign(document.createElement("div"), {
            className: "text-center py-5 text-secondary w-100",
        });
        wrap.style.gridColumn = "1 / -1";
        const spinner = Object.assign(document.createElement("div"), {
            className: "spinner-border spinner-border-sm text-primary me-2",
        });
        spinner.setAttribute("role", "status");
        spinner.setAttribute(ATTR_ARIA_HIDDEN, "true");
        wrap.append(spinner, document.createTextNode(__t("Loading...")));
        gridEl.replaceChildren(wrap);
    }

    function renderError(moduleName, message) {
        const gridEl = document.getElementById(`grid-cards-grid-${moduleName}`);
        if (!gridEl) return;
        const alertEl = Object.assign(document.createElement("div"), {
            className: "alert alert-danger m-3",
        });
        alertEl.style.gridColumn = "1 / -1";
        alertEl.setAttribute("role", "alert");
        alertEl.textContent = String(message || __t("Network error"));
        gridEl.replaceChildren(alertEl);
    }

    globalThis.AmmonlyGridCardsRender = {
        getCardConfig, setCardConfig, getFieldsMetaMap, renderCards, renderPreviewCard,
        renderLoading, renderError, sanitizeAvatarUrl,
    };
})();
