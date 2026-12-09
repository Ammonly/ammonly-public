/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-renderers.js
 * @description Map of standard DOM cell renderers per UiType name for DataGrid presentation.
 * @module EngineGrid/CellRenderers
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils?.escapeHtml?.(s) ?? String(s ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;").replaceAll('"', "&quot;");
    function formatValue(val) {
        if (val === null || val === undefined) return "";
        if (typeof val === "string") return val;
        if (typeof val === "number" || typeof val === "boolean" || typeof val === "bigint") {
            return val.toString();
        }
        if (typeof val === "object") {
            try { return JSON.stringify(val); } catch { return ""; }
        }
        return "";
    }
    function renderSetupStatusBadge(str) {
        const isConfigured = str === "configured" || str === "Configured";
        const span = document.createElement("span");
        span.className = isConfigured
            ? "badge bg-success-subtle text-success border border-success-subtle"
            : "badge bg-warning-subtle text-warning border border-warning-subtle";
        const iconCls = isConfigured ? "bi-check2-circle" : "bi-wrench-adjustable";
        const label = isConfigured ? "Configured" : __t("Requires configuration");
        span.innerHTML = `<i class="bi ${iconCls} me-1"></i>${escapeHtml(label)}`;
        return span;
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
            span.innerHTML = `<i class="bi ${escapeHtml(conf.icon)} me-1"></i>${escapeHtml(__t(conf.label))}`;
            return span;
        }
        const formattedLabel = str.charAt(0).toUpperCase() + str.slice(1).replaceAll("_", " ");
        span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
        span.innerHTML = `<i class="bi bi-tag me-1"></i>${escapeHtml(formattedLabel)}`;
        return span;
    }
    function renderLastTestStatusBadge(str, record) {
        const span = document.createElement("span");
        if (str === "success" || (str === "No errors" || str === __t("No errors")) || str === "Success") {
            span.className = "badge bg-success-subtle text-success border border-success-subtle";
            span.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>' + __t("No errors");
        } else if (str === "failure" || (str === "Errors occurred" || str ===
            __t("Errors occurred")) || (str === "Connection error" || str === __t("Connection error"))) {
            span.className = "badge bg-danger-subtle text-danger border border-danger-subtle";
            span.innerHTML = '<i class="bi bi-x-circle-fill me-1"></i>' + __t("Errors occurred");
            if (record?.last_test_response) {
                span.title = String(record.last_test_response);
            }
        } else {
            span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
            span.innerHTML = '<i class="bi bi-clock me-1"></i>' + __t("Pending test");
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
    const UiTypeeCellRenderers = {
        string_input: (val) => document.createTextNode(formatValue(val)),
        ip_address: function (val) {
            const str = formatValue(val);
            if (str === "") return document.createTextNode("");
            const code = document.createElement("code");
            code.className = "text-secondary font-monospace";
            code.textContent = str;
            return code;
        },
        integer_number: function (val, key, record, relationModule, moduleName, canViewRel) {
            if (key === "special_access" || key === "record_status") {
                return UiTypeeCellRenderers["special_access"](val);
            }
            if (record?.[key + "_label"]) {
                const fn = UiTypeeCellRenderers["entity_reference"];
                return fn(val, key, record, relationModule, moduleName, canViewRel);
            }
            const span = document.createElement("span");
            span.className = "font-monospace";
            span.textContent = formatValue(val);
            return span;
        },
        decimal_number: function (val) {
            const span = document.createElement("span");
            span.className = "font-monospace";
            span.textContent = formatValue(val);
            return span;
        },
        bigint_number: function (val, key, record, relationModule, moduleName, canViewRel) {
            if (record?.[key + "_label"]) {
                const fn = UiTypeeCellRenderers["entity_reference"];
                return fn(val, key, record, relationModule, moduleName, canViewRel);
            }
            const code = document.createElement("code");
            code.className = "text-secondary font-monospace";
            code.textContent = formatValue(val);
            return code;
        },
        currency_amount: function (val) {
            const str = formatValue(val);
            const span = document.createElement("span");
            span.className = "font-monospace fw-semibold";
            span.textContent = str !== "" ? str : "-";
            return span;
        },
        date: (val) => UiTypeeCellRenderers["date_picker"](val),
        date_picker: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("-");
            let cleanDate = str;
            if (str.includes("T")) {
                cleanDate = str.split("T")[0];
            } else if (str.includes(" ")) {
                cleanDate = str.split(" ")[0];
            }
            if (/^\d{2}\.\d{2}\.\d{4}$/.test(cleanDate)) {
                const parts = cleanDate.split(".");
                cleanDate = `${parts[2]}-${parts[1]}-${parts[0]}`;
            }
            const span = document.createElement("span");
            span.className = "text-nowrap d-inline-flex align-items-center gap-1 font-monospace fs-7";
            span.innerHTML = `<i class="bi bi-calendar3 text-secondary small"></i> ${escapeHtml(cleanDate)}`;
            return span;
        },

        boolean_toggle: function (val, key) {
            if (globalThis.AmmonlyValuePresenter?.renderToggleDom) {
                return globalThis.AmmonlyValuePresenter.renderToggleDom(val, key);
            }
            const isTrue = val === 1 || val === "1" || val === true ||
                val === "Active" || val === "Yes" || val === "On" || (val === "Yes" || val === __t("Yes"));
            const span = document.createElement("span");
            if (key === "is_default") {
                span.className = isTrue
                    ? "badge bg-warning-subtle text-warning border border-warning-subtle"
                    : "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
                const starIcon = isTrue ? "bi-star-fill" : "bi-star";
                const starLabel = isTrue ? __t("Default") : __t("Optional");
                span.innerHTML = `<i class="bi ${starIcon} me-1"></i> ${escapeHtml(starLabel)}`;
                return span;
            }
            span.className = isTrue
                ? "badge bg-success-subtle text-success border border-success-subtle"
                : "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
            let onLabel = "on";
            let offLabel = "off";
            if (key === "is_active" || key === "status") {
                onLabel = __t("Active");
                offLabel = __t("Inactive");
            }
            span.innerHTML = isTrue
                ? `<i class="bi bi-check2 me-1"></i> ${escapeHtml(onLabel)}`
                : `<i class="bi bi-x me-1"></i> ${escapeHtml(offLabel)}`;
            return span;
        },

        superuser_toggle: (val, key) => UiTypeeCellRenderers["boolean_toggle"](val, key || "is_superuser"),
        boolean: (val, key) => UiTypeeCellRenderers["boolean_toggle"](val, key),
        toggle: (val, key) => UiTypeeCellRenderers["boolean_toggle"](val, key),

        special_access: function (val) {
            if (globalThis.AmmonlyValuePresenter?.renderSpecialAccessDom) {
                return globalThis.AmmonlyValuePresenter.renderSpecialAccessDom(val);
            }
            const sa = Number.parseInt(val, 10);
            const span = document.createElement("span");
            if (sa === 1 || (val === "Visible" || val === __t("Visible")) || val === "visible") {
                span.className = "badge bg-success-subtle text-success border border-success-subtle";
                span.innerHTML = '<i class="bi bi-eye me-1"></i>' + __t("Visible");
            } else if (sa === 2 || (val === "Archived" || val === __t("Archived"))) {
                span.className = "badge bg-warning-subtle text-warning border border-warning-subtle";
                span.innerHTML = '<i class="bi bi-archive me-1"></i>' + __t("Archived");
            } else if (sa === 3 || (val === "Deleted" || val === __t("Deleted"))) {
                span.className = "badge bg-danger-subtle text-danger border border-danger-subtle";
                span.innerHTML = '<i class="bi bi-trash me-1"></i>' + __t("Deleted");
            } else {
                span.className = "badge bg-secondary-subtle text-secondary border border-secondary-subtle";
                span.innerHTML = '<i class="bi bi-eye-slash me-1"></i>' + __t("Hidden");
            }
            return span;
        },

        single_select: function (val, key, record) {
            if (key === "special_access" || key === "record_status") {
                return UiTypeeCellRenderers["special_access"](val);
            }
            if (record?.[key + "_badge"] && globalThis.AmmonlyValuePresenter?.renderPicklistBadgeDom) {
                const badgeEl = globalThis.AmmonlyValuePresenter.renderPicklistBadgeDom(val, record[key + "_badge"]);
                badgeEl?.setAttribute?.("data-field-key", String(key || ""));
                return badgeEl;
            }
            if (["setup_status", "status", "last_test_status"].includes(key)) {
                return renderPicklistStatusBadge(val, key, record);
            }
            if (key === "structure_type") {
                const labelKey = STRUCTURE_TYPE_MAP[String(val || "").toLowerCase()];
                return document.createTextNode(labelKey ? __t(labelKey) : formatValue(val));
            }
            const conf = key === "event_type" ? EVENT_TYPE_MAP[String(val || "").toLowerCase().trim()] : null;
            if (!conf) {
                return document.createTextNode(__t(formatValue(val)));
            }
            const span = document.createElement("span");
            span.className = `badge ${conf.cls} border`;
            span.innerHTML = `<i class="bi ${escapeHtml(conf.icon)} me-1"></i>${escapeHtml(__t(conf.label))}`;
            return span;
        },

        entity_reference: function (val, key, record, relationModule, moduleName, canViewRel) {
            const labelKey = key + "_label";
            const isUnlinked = Boolean(record?.[key + "_unlinked"]);
            const hasLabel = record[labelKey] !== undefined && record[labelKey] !== null && record[labelKey] !== "";
            if (isUnlinked && !hasLabel) {
                return document.createTextNode("-");
            }
            const displayVal = hasLabel ? record[labelKey] : val;
            const text = formatValue(displayVal).trim();
            if (text === "" || text === "-") {
                return document.createTextNode("-");
            }

            if (canViewRel === false || canViewRel === 0 || isUnlinked) {
                return document.createTextNode(text);
            }

            const targetModule = record[key + "_module"] || relationModule || "";
            const targetId = record[key + "_id"] || (typeof val === "number" || /^\d+$/.test(String(val)) ? val : null);

            if (!targetModule || !targetId) {
                return document.createTextNode(text);
            }

            const rawHref = `/${targetModule}/${targetId}`;
            const prefixFn = globalThis.AmmonlyUtils?.prefixPath;
            const href = prefixFn ? prefixFn(rawHref) : rawHref;
            const a = document.createElement("a");
            a.href = href;
            a.className = "engine-relation-link text-decoration-none fw-medium " +
                "text-primary text-truncate d-inline-block";
            a.style.maxWidth = "260px";
            a.style.verticalAlign = "middle";
            a.title = text;
            a.textContent = text;
            return a;
        },

        autocomplete: function (val, key, record, relationModule, moduleName, canViewRel) {
            return UiTypeeCellRenderers["entity_reference"](val, key, record, relationModule, moduleName, canViewRel);
        },

        relation_1m: function (val, key, record, relationModule, moduleName, canViewRel) {
            return UiTypeeCellRenderers["entity_reference"](val, key, record, relationModule, moduleName, canViewRel);
        },

        module_reference: function (val, key, record) {
            const labelKey = key + "_label";
            const label = record[labelKey] !== undefined && record[labelKey] !== null ? record[labelKey] : val;
            const str = formatValue(label);
            if (str === "") {
                return document.createTextNode("-");
            }
            const span = document.createElement("span");
            span.className = "badge bg-blue-lt d-inline-flex align-items-center gap-1";
            span.innerHTML = `<i class="bi bi-box"></i> ${escapeHtml(str)}`;
            return span;
        },

        user_reference: function (val, key, record) {
            const labelKey = key + "_label";
            const label = record[labelKey] !== undefined && record[labelKey] !== null ? record[labelKey] : val;
            const str = formatValue(label);
            if (str === "") {
                return document.createTextNode("-");
            }
            const span = document.createElement("span");
            span.className = "d-inline-flex align-items-center text-nowrap";
            span.textContent = str;
            return span;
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
                span.innerHTML = `<i class="bi bi-exclamation-circle-fill me-1"></i>${escapeHtml(displayStr)}`;
            } else {
                span.textContent = displayStr;
            }
            return span;
        },

        default: (val) => document.createTextNode(formatValue(val)),
    };

    UiTypeeCellRenderers["6010"] = UiTypeeCellRenderers["special_access"];
    UiTypeeCellRenderers["record_status"] = UiTypeeCellRenderers["special_access"];
    UiTypeeCellRenderers["5001"] = UiTypeeCellRenderers["boolean_toggle"];
    UiTypeeCellRenderers["5004"] = UiTypeeCellRenderers["superuser_toggle"];
    UiTypeeCellRenderers["6001"] = UiTypeeCellRenderers["single_select"];
    UiTypeeCellRenderers["7001"] = UiTypeeCellRenderers["entity_reference"];
    UiTypeeCellRenderers["7002"] = UiTypeeCellRenderers["autocomplete"];
    UiTypeeCellRenderers["7003"] = UiTypeeCellRenderers["module_reference"];
    UiTypeeCellRenderers["7004"] = UiTypeeCellRenderers["user_reference"];
    UiTypeeCellRenderers["7007"] = UiTypeeCellRenderers["relation_1m"];
    UiTypeeCellRenderers["8001"] = UiTypeeCellRenderers["badge_status"];
    UiTypeeCellRenderers["password_input"] = () => {
        const span = document.createElement("span");
        span.className = "text-secondary font-monospace";
        span.textContent = "••••••••••";
        return span;
    };
    UiTypeeCellRenderers["1008"] = UiTypeeCellRenderers["password_input"];
    UiTypeeCellRenderers["encrypted_string"] = () => {
        const span = document.createElement("span");
        span.className = "text-secondary font-monospace d-inline-flex align-items-center gap-1";
        span.innerHTML = '<i class="bi bi-shield-lock opacity-75 small"></i>••••••••';
        return span;
    };
    UiTypeeCellRenderers["1030"] = UiTypeeCellRenderers["encrypted_string"];
    UiTypeeCellRenderers["encrypted"] = UiTypeeCellRenderers["encrypted_string"];

    // Merge specialized renderers (email, datetime, phone, url, ratings, stars, etc.)
    if (globalThis.AmmonlyGridSpecializedRenderers?.renderers) {
        Object.assign(UiTypeeCellRenderers, globalThis.AmmonlyGridSpecializedRenderers.renderers);
    }

    globalThis.AmmonlyGridCellRenderers = {
        UiTypeeCellRenderers,
        UiTypeCellRenderers: UiTypeeCellRenderers,
        escapeHtml,
        formatValue,
    };
})();
