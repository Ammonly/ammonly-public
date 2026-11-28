/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-avatar-renderers.js
 * @description Specialized DataGrid cell renderers for user avatars, owner and co-owners.
 * @module EngineGrid/AvatarRenderers
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function formatValue(val) {
        if (val === null || val === undefined) {
            return "";
        }
        if (typeof val === "string") {
            return val;
        }
        if (typeof val === "number" || typeof val === "boolean" || typeof val === "bigint") {
            return val.toString();
        }
        if (typeof val === "object") {
            try {
                return JSON.stringify(val);
            } catch {
                return "";
            }
        }
        return "";
    }

    function parseMultiUserItems(raw) {
        if (!raw || raw === "-" || raw === "[]") {
            return [];
        }
        if (Array.isArray(raw)) {
            return raw;
        }
        if (typeof raw === "string" && raw.startsWith("[")) {
            try {
                return JSON.parse(raw);
            } catch {
                return raw.split(",").map((s) => s.trim());
            }
        }
        return String(raw).split(",").map((s) => s.trim());
    }

    function sanitizeAvatarUrl(url) {
        if (!url || typeof url !== "string") {
            return "";
        }
        const trimmed = url.trim();
        if (/^https?:\/\//i.test(trimmed) || /^\/(?!\/)/.test(trimmed)) {
            return trimmed;
        }
        if (/^data:image\/(?:png|jpeg|jpg|gif|webp|svg\+xml);base64,[a-z0-9+/=]+$/i.test(trimmed)) {
            return trimmed;
        }
        return "";
    }

    function styleAvatarElement(el, isInitial = false) {
        el.style.width = "20px";
        el.style.height = "20px";
        el.style.minWidth = "20px";
        el.style.minHeight = "20px";
        el.style.maxWidth = "20px";
        el.style.maxHeight = "20px";
        if (isInitial) {
            el.style.lineHeight = "20px";
            el.style.fontSize = "10px";
        } else {
            el.style.objectFit = "cover";
        }
    }

    function renderUserAvatarChip(userItem) {
        const label = typeof userItem === "object" && userItem !== null
            ? (userItem.name || userItem.label || "")
            : String(userItem);
        const avatar = typeof userItem === "object" && userItem !== null
            ? (userItem.avatar || userItem.avatar_url || "")
            : "";

        const chip = document.createElement("span");
        chip.className = "avatar avatar-xs rounded-circle border";
        chip.title = label;
        styleAvatarElement(chip, true);

        const safeAvatar = sanitizeAvatarUrl(avatar);
        if (safeAvatar) {
            const img = document.createElement("img");
            img.src = safeAvatar;
            img.alt = "";
            img.className = "rounded-circle w-100 h-100 object-fit-cover";
            styleAvatarElement(img);
            chip.appendChild(img);
        } else {
            chip.className += " bg-secondary-subtle text-secondary";
            chip.textContent = label.charAt(0).toUpperCase() || "?";
        }
        return chip;
    }

    const avatarRenderers = {
        user_reference: function (val, key, record) {
            const labelKey = key + "_label";
            const label = record?.[labelKey] !== undefined && record[labelKey] !== null
                ? record[labelKey]
                : val;
            const str = formatValue(label);
            if (str === "") {
                return document.createTextNode("-");
            }
            const span = document.createElement("span");
            span.className = "d-inline-flex align-items-center text-nowrap gap-1";

            const avatarUrl = record?.[key + "_avatar"]
                || (key === "owner" ? record?.owner_avatar : null)
                || record?.avatar_url;
            const safeAvatar = sanitizeAvatarUrl(avatarUrl);

            if (safeAvatar) {
                const img = document.createElement("img");
                img.src = safeAvatar;
                img.alt = "";
                img.className = "avatar avatar-xs rounded-circle border flex-shrink-0";
                styleAvatarElement(img);
                span.appendChild(img);
            } else {
                const icon = document.createElement("span");
                icon.className = "avatar avatar-xs rounded-circle bg-primary-subtle text-primary border flex-shrink-0";
                styleAvatarElement(icon, true);
                icon.textContent = str.charAt(0).toUpperCase();
                span.appendChild(icon);
            }

            const textSpan = document.createElement("span");
            textSpan.textContent = str;
            span.appendChild(textSpan);
            return span;
        },

        multi_user_reference: function (val, key, record) {
            const labelKey = key + "_label";
            const raw = record?.[labelKey] !== undefined && record[labelKey] !== null
                ? record[labelKey]
                : val;
            const items = parseMultiUserItems(raw);
            if (items.length === 0) {
                return document.createTextNode("-");
            }

            const container = document.createElement("span");
            container.className = "d-inline-flex align-items-center text-nowrap gap-1 avatar-list avatar-list-stacked";

            const maxVisible = 3;
            const visible = items.slice(0, maxVisible);
            const remaining = items.length - maxVisible;

            visible.forEach((userItem) => {
                container.appendChild(renderUserAvatarChip(userItem));
            });

            if (remaining > 0) {
                const more = document.createElement("span");
                more.className = "avatar avatar-xs rounded-circle bg-secondary-subtle text-secondary border";
                styleAvatarElement(more, true);
                more.style.fontSize = "9px";
                more.textContent = "+" + remaining;
                more.title = "+" + remaining + (" " + __t("more"));
                container.appendChild(more);
            }

            return container;
        },

        avatar_picker: function (val) {
            const str = formatValue(val).trim();
            const safeUrl = sanitizeAvatarUrl(str);
            if (!safeUrl) {
                const emptySpan = document.createElement("span");
                emptySpan.className = "avatar avatar-xs rounded-circle bg-secondary-subtle text-secondary";
                styleAvatarElement(emptySpan, true);
                const icon = document.createElement("i");
                icon.className = "bi bi-person text-secondary";
                emptySpan.appendChild(icon);
                return emptySpan;
            }
            const img = document.createElement("img");
            img.src = safeUrl;
            img.alt = "";
            img.className = "avatar avatar-xs rounded-circle border shadow-sm";
            styleAvatarElement(img);
            return img;
        },

        logo_thumbnail: function (val) {
            const str = formatValue(val).trim();
            const safeUrl = sanitizeAvatarUrl(str);
            if (!safeUrl) {
                const emptySpan = document.createElement("span");
                emptySpan.className = "avatar avatar-xs rounded-circle bg-secondary-subtle text-secondary";
                styleAvatarElement(emptySpan, true);
                const icon = document.createElement("i");
                icon.className = "bi bi-image text-secondary";
                emptySpan.appendChild(icon);
                return emptySpan;
            }
            const img = document.createElement("img");
            img.src = safeUrl;
            img.alt = "Logo";
            img.className = "avatar avatar-xs rounded-circle border shadow-sm";
            styleAvatarElement(img);
            return img;
        },

        shared_emails: function (val) {
            const items = parseMultiUserItems(val).filter(
                (it) => it && ((typeof it === "object" && it.email) || typeof it === "string")
            );
            if (items.length === 0) {
                return document.createTextNode("-");
            }
            const container = document.createElement("span");
            container.className = "d-inline-flex align-items-center text-nowrap gap-1";
            const maxVisible = 2;
            items.slice(0, maxVisible).forEach((entry) => {
                const email = typeof entry === "object" ? String(entry.email || "") : String(entry);
                const fullName = typeof entry === "object"
                    ? `${entry.first_name || ""} ${entry.last_name || ""}`.trim()
                    : "";
                const chip = document.createElement("span");
                chip.className = "badge bg-info-subtle text-info border border-info-subtle text-truncate";
                chip.style.maxWidth = "150px";
                chip.title = fullName ? `${fullName} <${email}>` : email;
                chip.textContent = fullName || email;
                container.appendChild(chip);
            });
            if (items.length > maxVisible) {
                const more = document.createElement("span");
                more.className = "badge bg-secondary-subtle text-secondary border";
                more.textContent = `+${items.length - maxVisible}`;
                container.appendChild(more);
            }
            return container;
        },
    };

    avatarRenderers["7004"] = avatarRenderers["user_reference"];
    avatarRenderers["7005"] = avatarRenderers["multi_user_reference"];
    avatarRenderers["7009"] = avatarRenderers["shared_emails"];
    avatarRenderers["6012"] = avatarRenderers["avatar_picker"];
    avatarRenderers["logo"] = avatarRenderers["logo_thumbnail"];
    avatarRenderers["logo_url"] = avatarRenderers["logo_thumbnail"];
    avatarRenderers["brand_logo"] = avatarRenderers["logo_thumbnail"];
    avatarRenderers["company_logo"] = avatarRenderers["logo_thumbnail"];

    globalThis.AmmonlyGridSpecializedRenderers = globalThis.AmmonlyGridSpecializedRenderers || { renderers: {} };
    Object.assign(globalThis.AmmonlyGridSpecializedRenderers.renderers, avatarRenderers);
})();
