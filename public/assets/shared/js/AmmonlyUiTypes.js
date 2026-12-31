/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file AmmonlyUiTypes.js
 * @description Canonical frontend registry of all 55 system UITypes (`1001..9001`),
 * mirroring `App\Core\Engine\Domain\Model\UiTypeId` 1:1 with zero ghost UIType IDs.
 * @module Shared/AmmonlyUiTypes
 */

(function () {
    const ID = Object.freeze({
        STRING_INPUT: 1001,
        TEXT_AREA: 1002,
        EMAIL_INPUT: 1003,
        IP_ADDRESS: 1004,
        AUTONUMBER: 1005,
        PHONE_INPUT: 1006,
        URL_INPUT: 1007,
        PASSWORD_INPUT: 1008,
        VIRTUAL_COMPOSITE: 1010,
        EDITOR_FULLSCREEN: 1019,
        QRCODE: 1020,
        ENCRYPTED_STRING: 1030,
        INTEGER_NUMBER: 2001,
        DECIMAL_NUMBER: 2002,
        BIGINT_NUMBER: 2003,
        CURRENCY_AMOUNT: 3001,
        DATE_PICKER: 4001,
        DATETIME_PICKER: 4002,
        BOOLEAN_TOGGLE: 5001,
        FAVORITE: 5002,
        PIN: 5003,
        SUPERUSER_TOGGLE: 5004,
        SINGLE_SELECT: 6001,
        ICON_PICKER: 6002,
        FIELDS_SELECTOR: 6003,
        FIELD_SORT_SELECTOR: 6004,
        COLOR_PICKER: 6005,
        TIMEZONE: 6006,
        REMINDER_BUILDER: 6007,
        EVENT_RECURRENCE: 6008,
        TREE_SELECT: 6009,
        SPECIAL_ACCESS: 6010,
        MULTI_DOMAIN: 6011,
        AVATAR_PICKER: 6012,
        TAGS: 6013,
        BUSINESS_HOURS_SCHEDULE: 6014,
        MULTI_SELECT: 6015,
        COUNTRY_PICKER: 6016,
        ENTITY_REFERENCE: 7001,
        AUTOCOMPLETE: 7002,
        MODULE_REFERENCE: 7003,
        USER_REFERENCE: 7004,
        RELATION_1M_PICKLIST: 7005,
        EVENT_ATTENDEES: 7006,
        RELATION_1M: 7007,
        RELATION_POLYMORPHIC: 7008,
        SHARED_EMAILS: 7009,
        RELATION_MM_BADGES: 7010,
        VIRTUAL_RELATION_OMNIBOX: 7011,
        COUNTERPARTY_ROLES: 7012,
        BADGE_STATUS: 8001,
        JSON_DISPLAY: 8002,
        MULTI_IMAGE: 8003,
        SLA_COUNTDOWN_BADGE: 8004,
        STAR_RATING: 9001,
    });

    const slugByIdEntries = Object.entries(ID).map(([key, id]) => [id, key.toLowerCase()]);
    const SLUG_BY_ID = Object.freeze(Object.fromEntries(slugByIdEntries));
    const ID_BY_SLUG = Object.freeze(Object.fromEntries(slugByIdEntries.map(([id, slug]) => [slug, id])));

    const ALIAS_TO_ID = Object.freeze({
        string: ID.STRING_INPUT, text: ID.STRING_INPUT, string_text: ID.STRING_INPUT,
        textarea: ID.TEXT_AREA, textarea_editor: ID.TEXT_AREA,
        email: ID.EMAIL_INPUT,
        prefix_number: ID.AUTONUMBER,
        phone: ID.PHONE_INPUT, tel: ID.PHONE_INPUT,
        url: ID.URL_INPUT, website: ID.URL_INPUT,
        password: ID.PASSWORD_INPUT, secret_input: ID.PASSWORD_INPUT,
        composite_field: ID.VIRTUAL_COMPOSITE,
        zen_editor: ID.EDITOR_FULLSCREEN, wysiwyg: ID.EDITOR_FULLSCREEN,
        rich_editor: ID.EDITOR_FULLSCREEN, editor: ID.EDITOR_FULLSCREEN,
        qr_code: ID.QRCODE,
        encrypted: ID.ENCRYPTED_STRING, encrypted_text: ID.ENCRYPTED_STRING, encrypted_secret: ID.ENCRYPTED_STRING,
        int: ID.INTEGER_NUMBER, integer: ID.INTEGER_NUMBER, id: ID.INTEGER_NUMBER,
        decimal: ID.DECIMAL_NUMBER, percentage: ID.DECIMAL_NUMBER, percent: ID.DECIMAL_NUMBER,
        bigint: ID.BIGINT_NUMBER,
        currency: ID.CURRENCY_AMOUNT, currency_input: ID.CURRENCY_AMOUNT,
        date: ID.DATE_PICKER, datetime: ID.DATETIME_PICKER,
        boolean: ID.BOOLEAN_TOGGLE, toggle: ID.BOOLEAN_TOGGLE, checkbox: ID.BOOLEAN_TOGGLE,
        pinned: ID.PIN,
        picklist: ID.SINGLE_SELECT, select: ID.SINGLE_SELECT,
        multi_field_select: ID.FIELDS_SELECTOR, field_select: ID.FIELD_SORT_SELECTOR,
        color: ID.COLOR_PICKER,
        tree_categories: ID.TREE_SELECT, hierarchical_tree: ID.TREE_SELECT,
        record_status: ID.SPECIAL_ACCESS,
        domains_input: ID.MULTI_DOMAIN,
        avatar_photo_picker: ID.AVATAR_PICKER,
        country: ID.COUNTRY_PICKER, iso_country: ID.COUNTRY_PICKER,
        entity_relation: ID.ENTITY_REFERENCE, reference: ID.ENTITY_REFERENCE,
        relation: ID.ENTITY_REFERENCE, relation_select: ID.ENTITY_REFERENCE,
        lookup: ID.AUTOCOMPLETE, module_relation: ID.MODULE_REFERENCE,
        relation_user: ID.USER_REFERENCE, user: ID.USER_REFERENCE, owner: ID.USER_REFERENCE,
        json: ID.JSON_DISPLAY, json_editor: ID.JSON_DISPLAY, json_array: ID.JSON_DISPLAY,
        images_gallery: ID.MULTI_IMAGE,
        rating: ID.STAR_RATING,
    });

    const TEXTUAL_SET = new Set([
        ID.STRING_INPUT, ID.TEXT_AREA, ID.EMAIL_INPUT, ID.IP_ADDRESS, ID.AUTONUMBER,
        ID.PHONE_INPUT, ID.URL_INPUT, ID.PASSWORD_INPUT, ID.EDITOR_FULLSCREEN, ID.ENCRYPTED_STRING,
    ]);
    const NUMERIC_SET = new Set([
        ID.INTEGER_NUMBER, ID.DECIMAL_NUMBER, ID.BIGINT_NUMBER, ID.CURRENCY_AMOUNT, ID.STAR_RATING,
    ]);
    const TEMPORAL_SET = new Set([ID.DATE_PICKER, ID.DATETIME_PICKER, ID.SLA_COUNTDOWN_BADGE]);
    const BOOLEAN_SET = new Set([ID.BOOLEAN_TOGGLE, ID.FAVORITE, ID.PIN, ID.SUPERUSER_TOGGLE]);
    const PICKLIST_SET = new Set([
        ID.SINGLE_SELECT, ID.SPECIAL_ACCESS, ID.MULTI_SELECT, ID.RELATION_1M_PICKLIST, ID.BADGE_STATUS,
    ]);
    const PICKLIST_BOUND_SET = new Set([
        ID.SINGLE_SELECT, ID.MULTI_SELECT, ID.RELATION_1M_PICKLIST, ID.TREE_SELECT, ID.BADGE_STATUS,
    ]);
    const MULTI_SELECT_SET = new Set([
        ID.FIELDS_SELECTOR, ID.TREE_SELECT, ID.MULTI_DOMAIN, ID.TAGS, ID.MULTI_SELECT, ID.RELATION_MM_BADGES,
    ]);
    const FK_RELATION_SET = new Set([
        ID.ENTITY_REFERENCE, ID.AUTOCOMPLETE, ID.MODULE_REFERENCE, ID.USER_REFERENCE,
        ID.RELATION_1M_PICKLIST, ID.RELATION_1M, ID.COUNTERPARTY_ROLES,
    ]);
    const VIRTUAL_SET = new Set([ID.VIRTUAL_COMPOSITE, ID.RELATION_MM_BADGES, ID.VIRTUAL_RELATION_OMNIBOX]);

    function resolveId(raw, fallback = 0) {
        if (typeof raw === "number" && Number.isInteger(raw)) {
            return SLUG_BY_ID[raw] ? raw : fallback;
        }
        const clean = String(raw ?? "").trim().toLowerCase();
        if (clean === "") return fallback;
        if (/^\d+$/.test(clean)) {
            const num = Number.parseInt(clean, 10);
            return SLUG_BY_ID[num] ? num : fallback;
        }
        return ID_BY_SLUG[clean] || ALIAS_TO_ID[clean] || fallback;
    }

    function resolveSlug(raw, fallback = "") {
        const id = resolveId(raw, 0);
        return id > 0 ? (SLUG_BY_ID[id] || fallback) : fallback;
    }

    function is(raw, target) {
        const a = resolveId(raw, 0);
        const b = resolveId(target, -1);
        return a > 0 && a === b;
    }

    const AmmonlyUiTypes = Object.freeze({
        ID,
        SLUG_BY_ID,
        ID_BY_SLUG,
        resolveId,
        resolveSlug,
        is,
        isTextual: (raw) => TEXTUAL_SET.has(resolveId(raw, 0)),
        isNumeric: (raw) => NUMERIC_SET.has(resolveId(raw, 0)),
        isTemporal: (raw) => TEMPORAL_SET.has(resolveId(raw, 0)),
        isBoolean: (raw) => BOOLEAN_SET.has(resolveId(raw, 0)),
        isSecret: (raw) => {
            const id = resolveId(raw, 0);
            return id === ID.PASSWORD_INPUT || id === ID.ENCRYPTED_STRING;
        },
        isPicklist: (raw) => PICKLIST_SET.has(resolveId(raw, 0)),
        isPicklistBound: (raw) => PICKLIST_BOUND_SET.has(resolveId(raw, 0)),
        isMultiSelect: (raw) => MULTI_SELECT_SET.has(resolveId(raw, 0)),
        isRelational: (raw) => {
            const id = resolveId(raw, 0);
            return id >= ID.ENTITY_REFERENCE && id <= ID.COUNTERPARTY_ROLES;
        },
        isForeignKeyRelation: (raw) => FK_RELATION_SET.has(resolveId(raw, 0)),
        isComposite: (raw) => resolveId(raw, 0) === ID.VIRTUAL_COMPOSITE,
        isVirtual: (raw) => VIRTUAL_SET.has(resolveId(raw, 0)),
        isOmnibox: (raw) => resolveId(raw, 0) === ID.VIRTUAL_RELATION_OMNIBOX,
        isTags: (raw) => resolveId(raw, 0) === ID.TAGS,
        isCountryPicker: (raw) => resolveId(raw, 0) === ID.COUNTRY_PICKER,
    });

    globalThis.AmmonlyUiTypes = AmmonlyUiTypes;
})();
