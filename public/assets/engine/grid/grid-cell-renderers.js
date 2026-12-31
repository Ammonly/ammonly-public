/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-renderers.js
 * @description Map of standard DOM cell renderers per UiType name for DataGrid presentation.
 * @module EngineGrid/CellRenderers
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils.escapeHtml(s);
    function setIconText(targetEl, iconCls, labelText, sep = "") {
        const dom = globalThis.AmmonlyDom;
        dom.setChildren(targetEl, [dom.icon(iconCls), `${sep}${labelText}`]);
        return targetEl;
    }
    function formatValue(val) {
        if (val === null || val === undefined) return "";
        if (typeof val === "string") return val;
        if (typeof val === "number" || typeof val === "boolean" || typeof val === "bigint") return val.toString();
        if (typeof val === "object") { try { return JSON.stringify(val); } catch { return ""; } }
        return "";
    }
    function pickDisplay(val, key, record) {
        const d = record && key ? (record[`${key}_display`] ?? record[`${key}_label`]) : undefined;
        return d !== undefined && d !== null && d !== "" ? d : val;
    }
    function isTruthyToggle(val) {
        return val === 1 || val === "1" || val === true ||
            val === "Active" || val === "Yes" || val === "On" || val === __t("Yes");
    }
    function resolveToggleFallbackLabel(isTrue, key, record) {
        const disp = record?.[key + "_display"] ?? record?.[key + "_label"];
        if (disp !== undefined && disp !== null && disp !== "") return String(disp);
        if (key === "is_active" || key === "status") return __t(isTrue ? "Active" : "Inactive");
        return isTrue ? "on" : "off";
    }
    function renderSetupStatusBadge(str) {
        const isConfigured = str === "configured" || str === "Configured";
        const span = document.createElement("span");
        span.className = isConfigured
            ? "badge bg-success-subtle text-success border border-success-subtle"
            : "badge bg-warning-subtle text-warning border border-warning-subtle";
        const iconCls = isConfigured ? "bi-check2-circle" : "bi-wrench-adjustable";
        const label = isConfigured ? "Configured" : __t("Requires configuration");
        return setIconText(span, `bi ${iconCls} me-1`, label);
    }
    const DEFAULT_STATUS_MAP = {
        active: { label: "Active", cls: "bg-success-subtle text-success", icon: "bi-check-circle" },
        inactive: { label: "Inactive", cls: "bg-secondary-subtle text-secondary", icon: "bi-dash-circle" },
        virtual: { label: "Virtual", cls: "bg-info-subtle text-info", icon: "bi-person-lock" },
        planned: { label: "Planned", cls: "bg-info-subtle text-info", icon: "bi-calendar-event" },
        in_progress: { label: "In progress", cls: "bg-warning-subtle text-warning", icon: "bi-play-circle" },
        overdue: { label: "Overdue", cls: "bg-danger-subtle text-danger", icon: "bi-exclamation-triangle" },
        completed: { label: "Completed", cls: "bg-success-subtle text-success", icon: "bi-check2-circle" },
        cancelled: { label: "Cancelled", cls: "bg-secondary-subtle text-secondary", icon: "bi-x-circle" },
        postponed: { label: "Postponed", cls: "bg-dark-subtle text-dark", icon: "bi-arrow-repeat" },
        draft: { label: "Draft", cls: "bg-secondary-subtle text-secondary", icon: "bi-pencil" },
        open: { label: "Open", cls: "bg-primary-subtle text-primary", icon: "bi-folder2-open" },
        closed: { label: "Closed", cls: "bg-dark-subtle text-dark", icon: "bi-check-all" },
        accepted: { label: "Accepted", cls: "bg-success-subtle text-success", icon: "bi-check2-all" },
        rejected: { label: "Rejected", cls: "bg-danger-subtle text-danger", icon: "bi-x-octagon" }
    };
    const STRUCTURE_TYPE_MAP = {
        headquarters: "Headquarters", branch: "Branch", affiliate: "Affiliate", department: "Department",
        division: "Division / Section", director: "Executive Board", manager: "Management",
        team: "Team", employee: "Position"
    };
    const EVENT_TYPE_MAP = {
        meeting: { label: "Meeting", cls: "bg-primary-subtle text-primary", icon: "bi-people" },
        call: { label: "Phone call", cls: "bg-success-subtle text-success", icon: "bi-telephone" },
        task: { label: "Task", cls: "bg-warning-subtle text-warning", icon: "bi-check2-square" },
        presentation: { label: "Presentation", cls: "bg-info-subtle text-info", icon: "bi-easel" },
        review: { label: "Overview", cls: "bg-secondary-subtle text-secondary", icon: "bi-eye" }
    };
    function renderGeneralStatusBadge(str) {
        const key = str.toLowerCase().trim();
        const statusMap = globalThis.AmmonlyValuePresenter?.STATUS_MAP || DEFAULT_STATUS_MAP;
        const conf = statusMap[key];
        const span = document.createElement("span");
        if (conf) {
            span.className = `badge ${conf.cls} border`;
            return setIconText(span, `bi ${conf.icon} me-1`, __t(conf.label));
        }
        const formattedLabel = str.charAt(0).toUpperCase() + str.slice(1).replaceAll("_", " ");
        span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
        return setIconText(span, "bi bi-tag me-1", formattedLabel);
    }
    function renderLastTestStatusBadge(str, record) {
        const span = document.createElement("span");
        if (str === "success" || (str === "No errors" || str === __t("No errors")) || str === "Success") {
            span.className = "badge bg-success-subtle text-success border border-success-subtle";
            setIconText(span, "bi bi-check-circle-fill me-1", __t("No errors"));
        } else if (str === "failure" || (str === "Errors occurred" || str ===
            __t("Errors occurred")) || (str === "Connection error" || str === __t("Connection error"))) {
            span.className = "badge bg-danger-subtle text-danger border border-danger-subtle";
            setIconText(span, "bi bi-x-circle-fill me-1", __t("Errors occurred"));
            if (record?.last_test_response) {
                span.title = String(record.last_test_response);
            }
        } else {
            span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
            setIconText(span, "bi bi-clock me-1", __t("Pending test"));
        }
        return span;
    }
    function renderPicklistStatusBadge(val, key, record) {
        const str = formatValue(val).trim();
        if (str === "") return document.createTextNode("-");
        if (key === "setup_status") return renderSetupStatusBadge(str);
        if (key === "status") return renderGeneralStatusBadge(str);
        if (key === "last_test_status") return renderLastTestStatusBadge(str, record);
        return document.createTextNode(str);
    }
    function renderStockMinDiffCell(val, text, record) {
        const num = Number.parseFloat(String(val ?? ""));
        const minLvl = Number.parseFloat(String(record?.min_stock_level ?? "0"));
        if (!Number.isFinite(num) || (num >= 0 && minLvl <= 0)) {
            return Object.assign(document.createElement("span"), { className: "font-monospace", textContent: text });
        }
        let tone = "success";
        let icon = "bi-check2-circle";
        if (num < 0) {
            tone = "danger";
            icon = "bi-exclamation-triangle-fill";
        } else if (num <= minLvl) {
            tone = "warning";
            icon = "bi-exclamation-circle";
        }
        const badge = Object.assign(document.createElement("span"), {
            className: `badge bg-${tone}-subtle text-${tone}-emphasis border border-${tone}-subtle `
                + "font-monospace tabular-nums",
        });
        return setIconText(badge, `bi ${icon} me-1`, num > 0 ? `+${text}` : text);
    }
    const UiTypeeCellRenderers = {
        string_input: (val, key, record) => document.createTextNode(formatValue(pickDisplay(val, key, record))),
        ip_address: function (val) {
            const str = formatValue(val);
            if (str === "") return document.createTextNode("");
            return Object.assign(document.createElement("code"), {
                className: "text-secondary font-monospace", textContent: str,
            });
        },
        integer_number: function (val, key, record, relationModule, moduleName, canViewRel) {
            if (key === "special_access" || key === "record_status") {
                return UiTypeeCellRenderers["special_access"](val);
            }
            if (record?.[key + "_label"] || (record?.[key + "_display"] && record?.[key + "_module"])) {
                return UiTypeeCellRenderers["entity_reference"](
                    val, key, record, relationModule, moduleName, canViewRel
                );
            }
            return Object.assign(document.createElement("span"), {
                className: "font-monospace", textContent: formatValue(pickDisplay(val, key, record)),
            });
        },
        decimal_number: function (val, key, record) {
            const text = formatValue(pickDisplay(val, key, record));
            if (key === "stock_min_diff") {
                return renderStockMinDiffCell(val, text, record);
            }
            return Object.assign(document.createElement("span"), {
                className: "font-monospace", textContent: text,
            });
        },
        bigint_number: function (val, key, record, relationModule, moduleName, canViewRel) {
            if (record?.[key + "_label"] || (record?.[key + "_display"] && record?.[key + "_module"])) {
                return UiTypeeCellRenderers["entity_reference"](
                    val, key, record, relationModule, moduleName, canViewRel
                );
            }
            return Object.assign(document.createElement("code"), {
                className: "text-secondary font-monospace", textContent: formatValue(pickDisplay(val, key, record)),
            });
        },
        currency_amount: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record));
            return Object.assign(document.createElement("span"), {
                className: "font-monospace fw-semibold", textContent: str !== "" ? str : "-",
            });
        },
        date: (val, key, record) => UiTypeeCellRenderers["date_picker"](val, key, record),
        date_picker: function (val, key, record) {
            const explicitDisp = key && record ? record[`${key}_display`] : undefined;
            const str = formatValue(explicitDisp ?? val).trim();
            if (str === "") return document.createTextNode("-");
            let cleanDate = str;
            if (!explicitDisp) {
                if (str.includes("T")) cleanDate = str.split("T")[0];
                else if (str.includes(" ")) cleanDate = str.split(" ")[0];
                if (/^\d{2}\.\d{2}\.\d{4}$/.test(cleanDate)) {
                    const parts = cleanDate.split(".");
                    cleanDate = `${parts[2]}-${parts[1]}-${parts[0]}`;
                }
            }
            const span = document.createElement("span");
            span.className = "text-nowrap d-inline-flex align-items-center gap-1 font-monospace fs-7";
            return setIconText(span, "bi bi-calendar3 text-secondary small", cleanDate, " ");
        },

        boolean_toggle: function (val, key, record) {
            if (globalThis.AmmonlyValuePresenter?.renderToggleDom) {
                return globalThis.AmmonlyValuePresenter.renderToggleDom(val, key);
            }
            const isTrue = isTruthyToggle(val);
            const span = document.createElement("span");
            if (key === "is_default") {
                const tone = isTrue ? "warning" : "secondary";
                span.className = `badge bg-${tone}-subtle text-${tone} border border-${tone}-subtle`;
                const starIcon = isTrue ? "bi-star-fill" : "bi-star";
                return setIconText(span, `bi ${starIcon} me-1`, __t(isTrue ? "Default" : "Optional"), " ");
            }
            const tone = isTrue ? "success" : "secondary";
            span.className = `badge bg-${tone}-subtle text-${tone} border border-${tone}-subtle`;
            const label = resolveToggleFallbackLabel(isTrue, key, record);
            const icon = isTrue ? "bi-check2" : "bi-x";
            return setIconText(span, `bi ${icon} me-1`, label, " ");
        },
        superuser_toggle: (val, key, rec) => UiTypeeCellRenderers["boolean_toggle"](val, key || "is_superuser", rec),
        boolean: (val, key, rec) => UiTypeeCellRenderers["boolean_toggle"](val, key, rec),
        toggle: (val, key, rec) => UiTypeeCellRenderers["boolean_toggle"](val, key, rec),

        special_access: function (val) {
            if (globalThis.AmmonlyValuePresenter?.renderSpecialAccessDom) {
                return globalThis.AmmonlyValuePresenter.renderSpecialAccessDom(val);
            }
            const sa = Number.parseInt(val, 10);
            const span = document.createElement("span");
            if (sa === 1 || (val === "Visible" || val === __t("Visible")) || val === "visible") {
                span.className = "badge bg-success-subtle text-success border border-success-subtle";
                setIconText(span, "bi bi-eye me-1", __t("Visible"));
            } else if (sa === 2 || (val === "Archived" || val === __t("Archived"))) {
                span.className = "badge bg-warning-subtle text-warning border border-warning-subtle";
                setIconText(span, "bi bi-archive me-1", __t("Archived"));
            } else if (sa === 3 || (val === "Deleted" || val === __t("Deleted"))) {
                span.className = "badge bg-danger-subtle text-danger border border-danger-subtle";
                setIconText(span, "bi bi-trash me-1", __t("Deleted"));
            } else {
                span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
                setIconText(span, "bi bi-eye-slash me-1", __t("Hidden"));
            }
            return span;
        },

        single_select: function (val, key, record) {
            if (key === "special_access" || key === "record_status") {
                return UiTypeeCellRenderers["special_access"](val);
            }
            const dispVal = pickDisplay(val, key, record);
            if (record?.[key + "_badge"] && globalThis.AmmonlyValuePresenter?.renderPicklistBadgeDom) {
                const badgeEl = globalThis.AmmonlyValuePresenter.renderPicklistBadgeDom(
                    dispVal, record[key + "_badge"]
                );
                badgeEl?.setAttribute?.("data-field-key", String(key || ""));
                return badgeEl;
            }
            if (["setup_status", "status", "last_test_status"].includes(key)) {
                return renderPicklistStatusBadge(val, key, record);
            }
            if (key === "structure_type") {
                const labelKey = STRUCTURE_TYPE_MAP[String(val || "").toLowerCase()];
                return document.createTextNode(labelKey ? __t(labelKey) : formatValue(dispVal));
            }
            const conf = key === "event_type" ? EVENT_TYPE_MAP[String(val || "").toLowerCase().trim()] : null;
            if (!conf) {
                return document.createTextNode(__t(formatValue(dispVal)));
            }
            const evSpan = Object.assign(document.createElement("span"), {
                className: `badge ${conf.cls} border`,
            });
            return setIconText(evSpan, `bi ${conf.icon} me-1`, __t(conf.label));
        },
        entity_reference: function (val, key, record, relationModule, _moduleName, canViewRel) {
            const disp = record?.[key + "_display"] ?? record?.[key + "_label"];
            const isUnlinked = Boolean(record?.[key + "_unlinked"]);
            const hasLabel = disp !== undefined && disp !== null && disp !== "";
            if (isUnlinked && !hasLabel) return document.createTextNode("-");
            const text = formatValue(hasLabel ? disp : val).trim();
            if (text === "" || text === "-") return document.createTextNode("-");
            if (canViewRel === false || canViewRel === 0 || isUnlinked) return document.createTextNode(text);
            const targetModule = record?.[key + "_module"] || relationModule || "";
            const isIntVal = typeof val === "number" || /^\d+$/.test(String(val));
            const targetId = record?.[key + "_id"] || (isIntVal ? val : null);
            if (!targetModule || !targetId) return document.createTextNode(text);
            const rawHref = `/${targetModule}/${targetId}`;
            const href = globalThis.AmmonlyUtils.prefixPath(rawHref);
            const a = Object.assign(document.createElement("a"), {
                href, title: text, textContent: text,
                className: "engine-relation-link text-decoration-none fw-medium " +
                    "text-primary text-truncate d-inline-block",
            });
            Object.assign(a.style, { maxWidth: "260px", verticalAlign: "middle" });
            return a;
        },
        autocomplete: (val, key, rec, relMod, mod, canView) =>
            UiTypeeCellRenderers["entity_reference"](val, key, rec, relMod, mod, canView),
        relation_1m: (val, key, rec, relMod, mod, canView) =>
            UiTypeeCellRenderers["entity_reference"](val, key, rec, relMod, mod, canView),
        module_reference: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record));
            if (str === "") return document.createTextNode("-");
            const modSpan = Object.assign(document.createElement("span"), {
                className: "badge bg-blue-lt d-inline-flex align-items-center gap-1",
            });
            return setIconText(modSpan, "bi bi-box", str, " ");
        },
        user_reference: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record));
            if (str === "") return document.createTextNode("-");
            return Object.assign(document.createElement("span"), {
                className: "d-inline-flex align-items-center text-nowrap", textContent: str,
            });
        },

        badge_status: function (val, key, record) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            const lower = str.toLowerCase();
            const colorMap = {
                active: "bg-success-lt", success: "bg-success-lt", "1": "bg-success-lt",
                "completed successfully": "bg-success-lt", "logged in successfully": "bg-success-lt",
                "200 ok": "bg-success-lt", "201 created": "bg-success-lt",
                running: "bg-warning-lt", warning: "bg-warning-lt",
                "400 bad request": "bg-warning-lt", "401 unauthorized": "bg-warning-lt",
                "404 not found": "bg-warning-lt", "422 validation error": "bg-warning-lt",
                completed: "bg-primary-lt", info: "bg-primary-lt", "204 no content": "bg-primary-lt",
                "302 redirect": "bg-primary-lt", inactive: "bg-secondary-lt", disabled: "bg-secondary-lt",
                error: "bg-danger-lt", failed: "bg-danger-lt", failure: "bg-danger-lt", "0": "bg-danger-lt",
                "execution error": "bg-danger-lt", critical: "bg-danger-lt", "403 forbidden": "bg-danger-lt",
                "429 rate limited": "bg-danger-lt", "500 server error": "bg-danger-lt",
                "502 bad gateway": "bg-danger-lt", "503 unavailable": "bg-danger-lt",
            };
            const span = document.createElement("span");
            span.className = `badge ${colorMap[lower] || "bg-secondary-lt"}`;
            const displayStr = __t(str);
            if ((lower === "failed" || lower === "execution error") && record?.error_message) {
                span.title = String(record.error_message);
                setIconText(span, "bi bi-exclamation-circle-fill me-1", displayStr);
            } else {
                span.textContent = displayStr;
            }
            return span;
        },

        default: (val, key, record) => document.createTextNode(formatValue(pickDisplay(val, key, record))),
    };

    UiTypeeCellRenderers["password_input"] = () => Object.assign(document.createElement("span"), {
        className: "text-secondary font-monospace", textContent: "••••••••••",
    });
    UiTypeeCellRenderers["encrypted_string"] = () => {
        const encSpan = Object.assign(document.createElement("span"), {
            className: "text-secondary font-monospace d-inline-flex align-items-center gap-1",
        });
        return setIconText(encSpan, "bi bi-shield-lock opacity-75 small", "••••••••");
    };
    Object.assign(UiTypeeCellRenderers, {
        record_status: UiTypeeCellRenderers["special_access"],
        percentage: UiTypeeCellRenderers["decimal_number"],
        percent: UiTypeeCellRenderers["decimal_number"],
        relation_1m_picklist: UiTypeeCellRenderers["entity_reference"],
        encrypted: UiTypeeCellRenderers["encrypted_string"],
    });
    // Merge specialized renderers (email, datetime, phone, url, ratings, stars, etc.)
    if (globalThis.AmmonlyGridSpecializedRenderers?.renderers) {
        Object.assign(UiTypeeCellRenderers, globalThis.AmmonlyGridSpecializedRenderers.renderers);
    }
    const slugMap = globalThis.AmmonlyUiTypes?.SLUG_BY_ID;
    if (slugMap && typeof slugMap === "object") {
        for (const [idStr, slug] of Object.entries(slugMap)) {
            if (!UiTypeeCellRenderers[idStr] && UiTypeeCellRenderers[slug]) {
                UiTypeeCellRenderers[idStr] = UiTypeeCellRenderers[slug];
            }
        }
    }

    globalThis.AmmonlyGridCellRenderers = {
        UiTypeeCellRenderers,
        UiTypeCellRenderers: UiTypeeCellRenderers,
        escapeHtml,
        formatValue,
    };
})();
