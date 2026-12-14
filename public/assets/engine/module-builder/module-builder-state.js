/**
 * Module Builder State and Shared Utilities
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const STATE = {
        mode: "new",
        wizardMode: "advanced",
        moduleId: null,
        currentStep: 1,
        totalSteps: 6,
        metadata: {
            uitypes: [],
            modules: [],
            profiles: [],
            icons: []
        },
        basic: {
            label: "",
            name: "",
            routeUrl: "",
            tableName: "",
            tablePrefix: "p_mod_",
            iconClass: "bi bi-box-seam",
            type: "crud",
            description: "",
            supportedViews: ["list", "grid"],
            defaultView: "list",
            defaultCreateMode: "standard",
            createPresentationMode: "drawer",
            specialAccess: 1
        },
        sections: [
            {
                id: null,
                name: "general_info",
                label: __t("Basic"),
                columnsCount: 2,
                sortOrder: 10,
                isCollapsible: false,
                isCollapsedDefault: false,
                isDefault: true
            }
        ],
        fields: [],
        filters: [],
        relations: []
    };

    const UITYPE_AUTO_MAP = [
        { regex: /email|e-mail|mail/i, uitype: "email_input" },
        { regex: /date|deadline|valid|birth|when|schedule/i, uitype: "date_picker" },
        { regex: /time|hour|datetime|start|end/i, uitype: "datetime_picker" },
        { regex: /price|amount|rate|value|gross|net|cost|salary/i, uitype: "currency_amount" },
        { regex: /quantity|count|age|year|month|days|items|percent|weight|capacity/i, uitype: "integer_number" },
        { regex: /active|enabled|status|is_|consent|paid|completed|visible/i, uitype: "boolean_toggle" },
        { regex: /phone|mobile|tel|fax/i, uitype: "phone_input" },
        { regex: /website|www|url|link|site/i, uitype: "url_input" },
        { regex: /description|notes|note|comment|content|details|summary/i, uitype: "text_area" },
    ];

    let selectedUiType = "string_input";
    let isNameManuallyEdited = false;
    let isLabelManuallyEdited = false;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    async function apiRequest(url, method = "GET", body = null) {
        const headers = {
            "Content-Type": "application/json",
            "X-CSRF-Token": getCsrfToken(),
            "X-Requested-With": "XMLHttpRequest"
        };
        const options = {
            method,
            headers,
            credentials: "same-origin"
        };
        if (body !== null) {
            options.body = JSON.stringify(body);
        }
        const response = await globalThis.AmmonlyApiClient.raw(url, options);
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const msg = data.message || data.error || `HTTP Error ${response.status}`;
            const err = new Error(msg);
            err.data = data;
            throw err;
        }
        return data;
    }

    function trimUnderscores(str) {
        let start = 0;
        let end = str.length;
        while (start < end && str.codePointAt(start) === 95) {
            start++;
        }
        while (end > start && str.codePointAt(end - 1) === 95) {
            end--;
        }
        return str.slice(start, end);
    }

    function slugify(text) {
        const normalized = text
            .toString()
            .toLowerCase()
            .trim()
            .normalize("NFD")
            .replace(/[\u0300-\u036f]/g, "")
            .replace(/[\u0142\u0141]/g, "l")
            .replace(/[^a-z0-9_]+/g, "_");
        return trimUnderscores(normalized);
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function seedDefaultFields() {
        STATE.fields = [
            {
                id: null,
                name: "name",
                label: __t("Name"),
                uitype: "string_input",
                columnName: "name",
                sectionName: "general_info",
                isMandatory: true,
                isUnique: false,
                isFilterable: true,
                isSortable: true,
                sortOrder: 10,
                isCoreField: true
            }
        ];
    }

    root.AmmonlyModuleBuilderState = {
        STATE,
        UITYPE_AUTO_MAP,
        getSelectedUiType: () => selectedUiType,
        setSelectedUiType: (val) => { selectedUiType = val; },
        isNameManuallyEdited: () => isNameManuallyEdited,
        setNameManuallyEdited: (val) => { isNameManuallyEdited = val; },
        isLabelManuallyEdited: () => isLabelManuallyEdited,
        setLabelManuallyEdited: (val) => { isLabelManuallyEdited = val; },
        getCsrfToken,
        apiRequest,
        slugify,
        escapeHtml,
        seedDefaultFields
    };
})(globalThis);
