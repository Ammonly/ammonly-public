/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-specialized-renderers.js
 * @description Specialized DOM cell renderers for interactive, media, and contact fields.
 * @module EngineGrid/SpecializedRenderers
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SAFE_COLORS = new Set([
        "primary", "secondary", "success", "danger", "warning", "info", "indigo", "azure", "purple", "teal",
    ]);

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));
    function pickDisplay(val, key, record) {
        const d = record && key ? (record[`${key}_display`] ?? record[`${key}_label`]) : undefined;
        return d !== undefined && d !== null && d !== "" ? d : val;
    }
    function resolvePolymorphicTarget(val, key, record) {
        let targetModule = record?.[key + "_module"] || "";
        let targetId = record?.[key + "_id"] ?? null;
        if ((!targetModule || !targetId) && typeof val === "string" && val.includes(":")) {
            [targetModule, targetId] = val.split(":");
        }
        const fallbackVal = (record?.[key] && !String(record[key]).includes(":")) ? record[key] : "";
        const text = formatValue(pickDisplay(fallbackVal, key, record)).trim() || (targetId ? `#${targetId}` : "-");
        return { modStr: String(targetModule || "").trim(), idStr: String(targetId ?? "").trim(), text };
    }
    function buildSafeEntityHref(modStr, idStr) {
        if (!/^[a-z0-9_-]+$/i.test(modStr) || !/^\d+$/.test(idStr)) return "#";
        const rawHref = `/${modStr}/${idStr}`;
        const base = document.body?.dataset?.basePath || "";
        const prefixed = globalThis.AmmonlyUtils?.prefixPath?.(rawHref)
            ?? (base && !rawHref.startsWith(`${base}/`) ? `${base}${rawHref}` : rawHref);
        return sanitizeRelationHref(prefixed);
    }
    function sanitizeRelationHref(prefixedHref) {
        if (typeof globalThis.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(prefixedHref, "#");
        }
        return /^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(prefixedHref) ? prefixedHref : "#";
    }
    function formatValue(val) {
        if (val === null || val === undefined) return "";
        if (typeof val === "string") return val;
        if (typeof val === "number" || typeof val === "boolean" || typeof val === "bigint") return val.toString();
        if (typeof val === "object") { try { return JSON.stringify(val); } catch { return ""; } }
        return "";
    }

    function splitRawMultiValues(source) {
        if (Array.isArray(source)) return source;
        const str = formatValue(source).trim();
        if (str === "" || str === "[]") return [];
        if (str.startsWith("[") && str.endsWith("]")) {
            try { const parsed = JSON.parse(str); return Array.isArray(parsed) ? parsed : []; } catch { return []; }
        }
        return str.split(",");
    }
    function toPrimaryBadges(items) {
        return items.map((p) => String(p ?? "").trim()).filter(Boolean)
            .map((label) => ({ label, color: "primary", icon: "" }));
    }
    function parseMultiSelectBadges(val, key, record) {
        if (Array.isArray(record?.[key + "_badges"])) return record[key + "_badges"];
        if (Array.isArray(record?.[key + "_labels"]) && record[key + "_labels"].length > 0) {
            return toPrimaryBadges(record[key + "_labels"]);
        }
        return toPrimaryBadges(splitRawMultiValues(pickDisplay(val, key, record)));
    }
    function buildMultiSelectBadgeEl(badge, relModule, canViewRel) {
        const color = SAFE_COLORS.has(String(badge?.color || "")) ? badge.color : "primary";
        const canLink = canViewRel !== false && canViewRel !== 0 && badge?.linkable !== false && badge?.id;
        const mod = String(badge?.module || relModule || "").trim();
        const href = canLink ? buildSafeEntityHref(mod, `${badge.id}`) : "#";
        const pill = Object.assign(document.createElement(href !== "#" ? "a" : "span"), {
            className: `badge bg-${color}-subtle text-${color} border border-${color}-subtle ` +
                "text-decoration-none d-inline-flex align-items-center gap-1",
        });
        if (href !== "#") pill.href = href;
        const iconStr = String(badge?.icon || "").trim();
        if (/^bi[\w -]{1,48}$/.test(iconStr)) {
            const iconEl = Object.assign(document.createElement("i"), { className: `${iconStr} small` });
            iconEl.setAttribute("aria-hidden", "true");
            pill.appendChild(iconEl);
        }
        pill.appendChild(document.createTextNode(__t(String(badge?.label || badge?.raw || ""))));
        return pill;
    }
    const specialized = {
        text_area: function (val, key) {
            const str = formatValue(val);
            if (str === "") return document.createTextNode("-");
            if (key === "error_message" || (typeof str === "string" && str.startsWith("SQLSTATE"))) {
                const span = Object.assign(document.createElement("span"), {
                    className: "badge bg-danger-subtle text-danger font-monospace text-truncate d-inline-block mw-100",
                    title: str,
                    innerHTML: `<i class="bi bi-exclamation-triangle-fill me-1"></i>${escapeHtml(str.slice(0, 65))}`,
                });
                span.style.maxWidth = "280px";
                return span;
            }
            return str.length > 80
                ? Object.assign(document.createElement("span"), { title: str, textContent: str.slice(0, 77) + "..." })
                : document.createTextNode(str);
        },
        email_input: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            const a = Object.assign(document.createElement("a"), {
                href: `mailto:${encodeURIComponent(str)}`, title: `${__t("Compose message:")} ${str}`, textContent: str,
                className: "text-decoration-none text-primary text-truncate d-inline-block js-trigger-email-compose",
            });
            Object.assign(a.dataset, { email: str, action: "compose-email" });
            return a;
        },
        phone_input: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            return Object.assign(document.createElement("a"), {
                href: `tel:${encodeURIComponent(str.replace(/[^\d+]/g, ""))}`, textContent: str,
                className: "text-decoration-none text-primary font-monospace text-truncate d-inline-block",
            });
        },
        url_input: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            const href = str.startsWith("http://") || str.startsWith("https://") ? str : `https://${str}`;
            const a = Object.assign(document.createElement("a"), {
                href, target: "_blank", rel: "noopener noreferrer", textContent: str,
                className: "text-decoration-none text-primary text-truncate d-inline-block",
            });
            a.style.maxWidth = "220px";
            return a;
        },
        datetime_picker: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record)).trim();
            if (str === "") return document.createTextNode("-");
            if (str.startsWith("<time") && str.endsWith("</time>")) {
                try {
                    const timeEl = new DOMParser().parseFromString(str, "text/html").body.querySelector("time");
                    if (timeEl) {
                        const wrapper = Object.assign(document.createElement("span"), {
                            className: "text-nowrap d-inline-flex align-items-center gap-1 font-monospace fs-7",
                        });
                        const icon = Object.assign(document.createElement("i"), {
                            className: "bi bi-clock text-secondary small",
                        });
                        icon.setAttribute("aria-hidden", "true");
                        const safeTime = Object.assign(document.createElement("time"), {
                            textContent: timeEl.textContent || "",
                        });
                        const dt = timeEl.getAttribute("datetime");
                        if (dt) safeTime.setAttribute("datetime", dt);
                        wrapper.append(icon, document.createTextNode(" "), safeTime);
                        return wrapper;
                    }
                } catch (err) { globalThis.AmmonlyDebug?.(err); }
            }
            const cleanDt = escapeHtml(str.replace(/\.\d{1,6}$/, ""));
            return Object.assign(document.createElement("span"), {
                className: "text-nowrap d-inline-flex align-items-center gap-1 font-monospace fs-7",
                innerHTML: `<i class="bi bi-clock text-secondary small"></i> ${cleanDt}`,
            });
        },
        json_display: function (val) {
            const str = formatValue(val).trim();
            if (str === "" || str === "{}" || str === "[]") return document.createTextNode("-");
            if (str.startsWith("[") && str.endsWith("]")) {
                try {
                    const arr = JSON.parse(str);
                    if (Array.isArray(arr) && arr.length > 0 && arr.every((x) => typeof x === "string")) {
                        const wrap = Object.assign(document.createElement("span"), {
                            className: "d-inline-flex align-items-center gap-1 font-monospace", title: arr.join(", "),
                        });
                        wrap.appendChild(Object.assign(document.createElement("code"), {
                            className: "text-secondary font-monospace", textContent: arr[0],
                        }));
                        if (arr.length > 1) {
                            wrap.appendChild(Object.assign(document.createElement("span"), {
                                className: "badge bg-secondary-subtle text-secondary small px-1",
                                textContent: `+${arr.length - 1}`,
                            }));
                        }
                        return wrap;
                    }
                } catch (err) { console.debug("[GridCellRenderers] JSON badge fallback", err); }
            }
            return Object.assign(document.createElement("code"), {
                className: "badge bg-dark-lt font-monospace", textContent: "{ JSON }", title: str,
            });
        },
        color_picker: function (val) {
            const raw = formatValue(val).trim() || "primary";
            const span = document.createElement("span");
            if (raw.startsWith("#")) {
                span.className = "badge d-inline-flex align-items-center gap-1.5 px-2 py-0.5 border font-monospace";
                Object.assign(span.style, { backgroundColor: `${raw}20`, color: raw, borderColor: `${raw}40` });
                const circle = document.createElement("span");
                circle.className = "rounded-circle d-inline-block flex-shrink-0";
                Object.assign(circle.style, { width: "8px", height: "8px", backgroundColor: raw });
                span.append(circle, document.createTextNode(raw.toUpperCase()));
                return span;
            }
            const safe = escapeHtml(raw);
            span.className = `badge bg-${safe}-subtle text-${safe} border border-${safe}-subtle ` +
                "d-inline-flex align-items-center gap-1.5 px-2 py-0.5";
            span.innerHTML = `<span class="rounded-circle d-inline-block bg-${safe}" ` +
                `style="width:8px;height:8px;"></span><span class="text-capitalize">${safe}</span>`;
            return span;
        },
        multi_image: function (val) {
            let items = Array.isArray(val) ? val : [];
            if (!Array.isArray(val) && typeof val === "string" && val.trim() !== "") {
                try { const p = JSON.parse(val); if (Array.isArray(p)) items = p; }
                catch (err) { globalThis.AmmonlyDebug?.(err); }
            }
            if (items.length === 0) return document.createTextNode("-");
            const first = items[0] || {};
            const thumbSrc = first.thumb || first.path || "";
            const container = document.createElement("div");
            container.className = "d-inline-flex align-items-center gap-1.5";
            if (thumbSrc) {
                const img = Object.assign(document.createElement("img"), {
                    src: thumbSrc, alt: first.name || "Photo", loading: "lazy",
                    className: "rounded border object-fit-cover shadow-xs",
                });
                Object.assign(img.style, { width: "20px", height: "20px" });
                container.appendChild(img);
            }
            if (items.length > 1) {
                container.appendChild(Object.assign(document.createElement("span"), {
                    className: "badge bg-secondary-subtle text-secondary small px-1.5 py-0.5",
                    textContent: `+${items.length - 1}`, title: `${items.length} photos`,
                }));
            }
            return container;
        },
        star_rating: function (val) {
            const num = Number.parseInt(String(val), 10);
            if (Number.isNaN(num) || num <= 0) return document.createTextNode("-");
            const clamped = Math.min(5, Math.max(1, num));
            const container = Object.assign(document.createElement("div"), {
                className: "d-inline-flex align-items-center gap-0.5 star-rating-grid", title: `${clamped} / 5`,
            });
            container.setAttribute("aria-label", `${clamped} / 5`);
            for (let i = 1; i <= 5; i++) {
                const cls = i <= clamped ? "bi-star-fill text-warning" : "bi-star text-muted opacity-25";
                const star = document.createElement("i");
                star.className = `bi ${cls} fs-6 me-0.5 star-rating__grid-star`;
                container.appendChild(star);
            }
            const badge = Object.assign(document.createElement("span"), {
                className: "badge bg-warning-subtle text-warning border border-warning-subtle " +
                    "font-monospace ms-1.5 px-1 py-0.5", textContent: `${clamped}/5`,
            });
            badge.style.fontSize = "0.72rem";
            container.appendChild(badge);
            return container;
        },
        multi_select: function (val, key, record, relModule, _moduleName, canViewRel) {
            const items = parseMultiSelectBadges(val, key, record);
            if (items.length === 0) return document.createTextNode("-");
            const title = items.map((b) => __t(String(b?.label || b?.raw || ""))).filter(Boolean).join(", ");
            const wrap = Object.assign(document.createElement("div"), {
                className: "d-inline-flex flex-wrap align-items-center gap-1", title,
            });
            items.slice(0, 3).forEach((b) => wrap.appendChild(buildMultiSelectBadgeEl(b, relModule, canViewRel)));
            if (items.length > 3) {
                wrap.appendChild(Object.assign(document.createElement("span"), {
                    className: "badge bg-secondary-subtle text-secondary border border-secondary-subtle small px-1.5",
                    textContent: `+${items.length - 3}`,
                }));
            }
            return wrap;
        },
        favorite: function (val, _key, record, _relModule, moduleName) {
            const isFav = Boolean(val == 1 || val === true || record?.is_favorite == 1);
            return createToggleButton(record, moduleName, "btn-ghost-warning js-grid-toggle-favorite", "isFavorite",
                isFav, isFav ? __t("Remove from favorites") : __t("Add to favorites"),
                isFav ? "bi-star-fill text-warning" : "bi-star text-secondary opacity-50");
        },
        pin: function (val, _key, record, _relModule, moduleName) {
            const isPin = Boolean(val == 1 || val === true || record?.is_pinned == 1);
            return createToggleButton(record, moduleName, "btn-ghost-danger js-grid-toggle-pin", "isPinned",
                isPin, isPin ? __t("Unpin record") : __t("Pin record"),
                isPin ? "bi-pin-angle-fill text-danger" : "bi-pin-angle text-secondary opacity-50");
        },
        relation_polymorphic: function (val, key, record, _relModule, _moduleName, canViewRel) {
            const isUnlinked = Boolean(record?.[key + "_unlinked"]);
            if (isUnlinked && !(record?.[key + "_display"] ?? record?.[key + "_label"])) {
                return document.createTextNode("-");
            }
            const { modStr, idStr, text } = resolvePolymorphicTarget(val, key, record);
            if (text === "" || text === "-") return document.createTextNode("-");
            if (canViewRel === false || canViewRel === 0 || isUnlinked) {
                return Object.assign(document.createElement("span"), { textContent: text });
            }
            const safeHref = buildSafeEntityHref(modStr, idStr);
            if (safeHref === "#") return document.createTextNode(text);
            const a = Object.assign(document.createElement("a"), {
                href: safeHref, title: text, textContent: text,
                className: "engine-relation-link text-decoration-none fw-medium " +
                    "text-primary text-truncate d-inline-block",
            });
            Object.assign(a.style, { maxWidth: "260px", verticalAlign: "middle" });
            return a;
        },
        virtual_composite: function (val, key) {
            const str = formatValue(val).trim();
            if (str === "" || str === "-") return document.createTextNode("-");
            const span = Object.assign(document.createElement("span"), {
                className: "d-inline-flex align-items-center gap-1 text-truncate", title: str,
            });
            span.style.maxWidth = "280px";
            if (key.includes("address") || key.includes("city")) {
                span.innerHTML = `<i class="bi bi-geo-alt text-secondary opacity-75"></i> ${escapeHtml(str)}`;
            } else { span.textContent = str; }
            return span;
        },
        qrcode: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("-");
            const span = Object.assign(document.createElement("span"), {
                className: "d-inline-flex align-items-center gap-1 badge bg-body-tertiary text-body border",
            });
            if (str.startsWith("data:image/svg+xml") || str.startsWith("data:image/png")) {
                const img = Object.assign(document.createElement("img"), { src: str, alt: "QR" });
                Object.assign(img.style, { width: "18px", height: "18px" });
                span.appendChild(img);
            } else { span.innerHTML = '<i class="bi bi-qr-code text-primary"></i>'; }
            span.appendChild(document.createTextNode("QR"));
            return span;
        },
        editor_fullscreen: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("-");
            const plain = new DOMParser().parseFromString(str, "text/html").body.textContent || "";
            const truncated = plain.length > 70 ? plain.slice(0, 67) + "..." : plain;
            return Object.assign(document.createElement("span"), {
                className: "d-inline-flex align-items-center gap-1 text-truncate", title: plain,
                innerHTML: `<i class="bi bi-file-earmark-richtext text-secondary small"></i> ${escapeHtml(truncated)}`,
            });
        },
        sla_countdown_badge: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record)).trim().replace(/\.\d{1,6}$/, "");
            if (str === "") return document.createTextNode("-");
            const isPaused = record?.sla_is_paused === 1
                || record?.sla_is_paused === "1"
                || record?.sla_is_paused === true;
            const status = String(record?.sla_status || "within_sla");
            const cls = isPaused ? "secondary" : ({ breached: "danger", at_risk: "warning" }[status] || "success");
            const iconCls = isPaused ? "bi-pause-circle-fill" : "bi-stopwatch-fill";
            const suffix = isPaused ? " (PAUSED)" : "";
            return Object.assign(document.createElement("span"), {
                className: `badge bg-${cls}-subtle text-${cls} border border-${cls}-subtle ` +
                    "font-monospace d-inline-flex align-items-center gap-1",
                innerHTML: `<i class="bi ${iconCls}"></i> ${escapeHtml(str.slice(0, 16))}${escapeHtml(suffix)}`,
            });
        },
    };
    function createToggleButton(record, moduleName, extraCls, dataProp, isActive, title, iconCls) {
        const btn = Object.assign(document.createElement("button"), {
            type: "button", className: `btn btn-icon btn-sm ${extraCls}`, title,
            innerHTML: `<i class="bi ${iconCls} fs-5"></i>`,
        });
        Object.assign(btn.dataset, {
            recordId: String(record?.id || ""),
            module: String(moduleName || record?.module_name || ""),
            [dataProp]: isActive ? "1" : "0",
        });
        btn.setAttribute("aria-label", title);
        Object.assign(btn.style, { width: "28px", height: "28px" });
        return btn;
    }

    Object.assign(specialized, {
        email: specialized.email_input, phone: specialized.phone_input, tel: specialized.phone_input,
        url: specialized.url_input, website: specialized.url_input, link: specialized.url_input,
        datetime: specialized.datetime_picker, images_gallery: specialized.multi_image,
        rating: specialized.star_rating, "5002": specialized.favorite, "5003": specialized.pin,
        pinned: specialized.pin, "7008": specialized.relation_polymorphic, "1010": specialized.virtual_composite,
        composite_field: specialized.virtual_composite, "1020": specialized.qrcode, qr_code: specialized.qrcode,
        "1019": specialized.editor_fullscreen, rich_editor: specialized.editor_fullscreen,
        wysiwyg: specialized.editor_fullscreen, "8004": specialized.sla_countdown_badge,
        "6014": specialized.color_picker, business_hours_schedule: specialized.color_picker,
        "6015": specialized.multi_select, relation_mm_badges: specialized.multi_select,
        "7010": specialized.multi_select, virtual_relation_omnibox: specialized.multi_select,
        "7011": specialized.multi_select,
    });

    globalThis.AmmonlyGridSpecializedRenderers = { renderers: specialized };
})();
