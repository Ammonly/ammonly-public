/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file settings-configuration-validator.js
 * @description Client-side domain validation mirror for the Settings Configuration view.
 * @module Modules/Settings/Validator
 */

(() => {
    const IBAN_RE = /^[A-Z]{2}[0-9A-Z]{13,32}$/;
    const FORMAT_ERROR_KEYS = { route: "val_route", log_path: "val_log_path" };

    function isValidEmailAddress(value) {
        if (!value || /\s/.test(value)) {
            return false;
        }
        const atIndex = value.indexOf("@");
        if (atIndex <= 0 || value.includes("@", atIndex + 1)) {
            return false;
        }
        const domain = value.slice(atIndex + 1);
        const dotIndex = domain.lastIndexOf(".");
        return dotIndex > 0 && domain.length - dotIndex - 1 >= 2;
    }

    /**
     * Validates and normalizes a candidate parameter value before sending PUT /api/v1/settings/{key}.
     *
     * @param {Object} item Catalog item metadata object.
     * @param {string} rawValue Candidate string value from UI control.
     * @param {Function} tr Translation lookup callback.
     * @returns {{ valid: boolean, normalized: string, message: string }}
     */
    function validateSettingValue(item, rawValue, tr) {
        if (!item || item.is_readonly || item.can_edit === false) {
            return { valid: false, normalized: "", message: tr("val_readonly") };
        }

        const rule = item.validation || { input_type: item.value_type || "string", required: true };
        const strVal = String(rawValue ?? "");

        switch (rule.input_type) {
            case "boolean":
                return validateBoolean(strVal, tr);
            case "integer":
                return validateInteger(strVal, rule, tr);
            case "decimal":
                return validateDecimal(strVal, rule, tr);
            case "select":
                return validateSelect(strVal, rule, tr);
            case "json":
                return validateJson(strVal, rule, tr);
            default:
                return validateString(strVal, rule, tr);
        }
    }

    function validateBoolean(strVal, tr) {
        const norm = strVal.trim().toLowerCase();
        if (norm === "1" || norm === "true") {
            return { valid: true, normalized: "1", message: "" };
        }
        if (norm === "0" || norm === "false") {
            return { valid: true, normalized: "0", message: "" };
        }
        return { valid: false, normalized: "", message: tr("val_boolean") };
    }

    function validateInteger(strVal, rule, tr) {
        const trimmed = strVal.trim();
        if (!/^-?\d+$/.test(trimmed)) {
            return { valid: false, normalized: "", message: tr("val_integer") };
        }
        const num = Number.parseInt(trimmed, 10);
        const min = typeof rule.min === "number" ? rule.min : null;
        const max = typeof rule.max === "number" ? rule.max : null;
        if ((min !== null && num < min) || (max !== null && num > max)) {
            const rangeInfo = min !== null && max !== null ? ` (${min} – ${max})` : "";
            return { valid: false, normalized: "", message: `${tr("val_out_of_range")}${rangeInfo}` };
        }
        return { valid: true, normalized: String(num), message: "" };
    }

    function validateDecimal(strVal, rule, tr) {
        const norm = strVal.trim().replace(",", ".");
        if (!/^\d+(?:\.\d{1,2})?$/.test(norm)) {
            return { valid: false, normalized: "", message: tr("val_decimal") };
        }
        const num = Number.parseFloat(norm);
        const min = typeof rule.min === "number" ? rule.min : 0;
        const max = typeof rule.max === "number" ? rule.max : 999999;
        if (num < min || num > max) {
            return { valid: false, normalized: "", message: `${tr("val_out_of_range")} (${min} – ${max})` };
        }
        return { valid: true, normalized: num.toFixed(2), message: "" };
    }

    function validateSelect(strVal, rule, tr) {
        const trimmed = strVal.trim();
        const opts = Array.isArray(rule.options) ? rule.options.map((o) => String(o.value)) : [];
        if (rule.format !== "timezone" && opts.length > 0 && !opts.includes(trimmed)) {
            return { valid: false, normalized: "", message: tr("val_option") };
        }
        if (trimmed === "") {
            return { valid: false, normalized: "", message: tr("val_required") };
        }
        return { valid: true, normalized: trimmed, message: "" };
    }

    function validateJson(strVal, rule, tr) {
        const trimmed = strVal.trim();
        const maxLen = typeof rule.max_length === "number" ? rule.max_length : 4096;
        if (trimmed === "" || trimmed.length > maxLen) {
            return { valid: false, normalized: "", message: tr("val_json") };
        }
        try {
            JSON.parse(trimmed);
            return { valid: true, normalized: trimmed, message: "" };
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return { valid: false, normalized: "", message: tr("val_json") };
        }
    }

    function validateString(strVal, rule, tr) {
        const trimmed = strVal.trim();
        if (trimmed === "") {
            return rule.required === false
                ? { valid: true, normalized: "", message: "" }
                : { valid: false, normalized: "", message: tr("val_required") };
        }
        const maxLen = typeof rule.max_length === "number" ? rule.max_length : 1024;
        if (trimmed.length > maxLen) {
            return { valid: false, normalized: "", message: `${tr("val_too_long")} (${maxLen})` };
        }
        return validateStringFormat(trimmed, rule, tr);
    }

    function validateStringFormat(trimmed, rule, tr) {
        if (rule.format === "email") {
            return isValidEmailAddress(trimmed)
                ? { valid: true, normalized: trimmed, message: "" }
                : { valid: false, normalized: "", message: tr("val_email") };
        }
        if (rule.format === "iban") {
            const compact = trimmed.replace(/\s+/g, "").toUpperCase();
            return IBAN_RE.test(compact)
                ? { valid: true, normalized: compact, message: "" }
                : { valid: false, normalized: "", message: tr("val_iban") };
        }
        return validateRegexFormat(trimmed, rule, tr);
    }

    function validateRegexFormat(trimmed, rule, tr) {
        if (typeof rule.pattern === "string" && rule.pattern !== "") {
            const re = new RegExp(rule.pattern);
            if (!re.test(trimmed)) {
                const msgKey = FORMAT_ERROR_KEYS[rule.format] || "val_slug";
                return { valid: false, normalized: "", message: tr(msgKey) };
            }
        }
        return { valid: true, normalized: trimmed, message: "" };
    }

    /**
     * Formats an optional allowed range hint for integer/decimal parameters.
     */
    function formatConstraintHint(rule, tr) {
        if (!rule) { return ""; }
        if (typeof rule.min === "number" && typeof rule.max === "number" && rule.input_type === "integer") {
            const unitSuffix = rule.unit ? ` ${rule.unit}` : "";
            return `${tr("range_hint_prefix")} ${rule.min} – ${rule.max}${unitSuffix}`;
        }
        if (rule.required === false) {
            return tr("optional_hint");
        }
        return "";
    }

    globalThis.AmmonlySettingsValidator = {
        validateSettingValue,
        formatConstraintHint,
    };
})();
