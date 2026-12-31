/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-specialized-renderers.js
 * @description Specialized DOM cell renderers for interactive, media, and contact fields.
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SAFE_COLORS = new Set([
        "primary", "secondary", "success", "danger", "warning", "info", "indigo", "azure", "purple", "teal",
    ]);
    const el = (tag, props) => Object.assign(document.createElement(tag), props);
    const setIconText = (targetEl, iconCls, labelText, sep = "") => {
        const dom = globalThis.AmmonlyDom;
        dom.setChildren(targetEl, [dom.icon(iconCls), `${sep}${labelText}`]);
        return targetEl;
    };
    function pickDisplay(val, key, record) {
        const d = record && key ? (record[`${key}_display`] ?? record[`${key}_label`]) : undefined;
        return d !== undefined && d !== null && d !== "" ? d : val;
    }
    function resolvePolymorphicTarget(val, key, record) {
        let [targetModule, targetId] = [record?.[key + "_module"] || "", record?.[key + "_id"] ?? null];
        if ((!targetModule || !targetId) && typeof val === "string" && val.includes(":")) {
            [targetModule, targetId] = val.split(":");
        }
        const fallbackVal = (record?.[key] && !String(record[key]).includes(":")) ? record[key] : "";
        const text = formatValue(pickDisplay(fallbackVal, key, record)).trim() || (targetId ? `#${targetId}` : "-");
        return { modStr: String(targetModule || "").trim(), idStr: String(targetId ?? "").trim(), text };
    }
    function buildSafeEntityHref(modStr, idStr) {
        if (!/^[a-z0-9_-]+$/i.test(modStr) || !/^\d+$/.test(idStr)) return "#";
        const prefixed = globalThis.AmmonlyUtils.prefixPath(`/${modStr}/${idStr}`);
        return globalThis.AmmonlySafeRedirector?.sanitizeUrl?.(prefixed, "#")
            ?? (/^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(prefixed) ? prefixed : "#");
    }
    function formatValue(val) {
        if (val === null || val === undefined) return "";
        if (typeof val === "string") return val;
        if (typeof val === "number" || typeof val === "boolean" || typeof val === "bigint") return val.toString();
        try { return typeof val === "object" ? JSON.stringify(val) : ""; } catch { return ""; }
    }

    function splitRawMultiValues(source) {
        if (Array.isArray(source)) return source;
        const str = formatValue(source).trim();
        if (str === "" || str === "[]") return [];
        if (!str.startsWith("[") || !str.endsWith("]")) return str.split(",");
        try { const parsed = JSON.parse(str); return Array.isArray(parsed) ? parsed : []; } catch { return []; }
    }
    const toPrimaryBadges = (items) => items.map((p) => String(p ?? "").trim()).filter(Boolean)
        .map((label) => ({ label, color: "primary", icon: "" }));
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
        const pill = el(href !== "#" ? "a" : "span", {
            className: `badge bg-${color}-subtle text-${color} border border-${color}-subtle `
                + "text-decoration-none d-inline-flex align-items-center gap-1",
        });
        if (href !== "#") pill.href = href;
        const iconStr = String(badge?.icon || "").trim();
        if (/^bi[\w -]{1,48}$/.test(iconStr)) {
            const iconEl = el("i", { className: `${iconStr} small` });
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
                const span = el("span", {
                    className: "badge bg-danger-subtle text-danger font-monospace text-truncate d-inline-block mw-100",
                    title: str,
                });
                span.style.maxWidth = "280px";
                return setIconText(span, "bi bi-exclamation-triangle-fill me-1", str.slice(0, 65));
            }
            return str.length > 80
                ? el("span", { title: str, textContent: str.slice(0, 77) + "..." }) : document.createTextNode(str);
        },
        email_input: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            const a = el("a", {
                href: `mailto:${encodeURIComponent(str)}`, title: `${__t("Compose message:")} ${str}`, textContent: str,
                className: "text-decoration-none text-primary text-truncate d-inline-block js-trigger-email-compose",
            });
            Object.assign(a.dataset, { email: str, action: "compose-email" });
            return a;
        },
        phone_input: function (val) {
            const str = formatValue(val).trim();
            return str === "" ? document.createTextNode("") : el("a", {
                href: `tel:${encodeURIComponent(str.replace(/[^\d+]/g, ""))}`, textContent: str,
                className: "text-decoration-none text-primary font-monospace text-truncate d-inline-block",
            });
        },
        url_input: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("");
            const href = str.startsWith("http://") || str.startsWith("https://") ? str : `https://${str}`;
            const a = el("a", {
                href, target: "_blank", rel: "noopener noreferrer", textContent: str,
                className: "text-decoration-none text-primary text-truncate d-inline-block",
            });
            a.style.maxWidth = "220px";
            return a;
        },
        datetime_picker: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record)).trim();
            if (str === "") return document.createTextNode("-");
            const cls = "text-nowrap d-inline-flex align-items-center gap-1 font-monospace fs-7";
            if (str.startsWith("<time") && str.endsWith("</time>")) {
                try {
                    const tmp = document.createElement("div");
                    globalThis.AmmonlyDom.setRichHtml(tmp, str);
                    const t = tmp.querySelector?.("time");
                    if (t) {
                        const st = el("time", { textContent: t.textContent || "" });
                        if (t.getAttribute("datetime")) st.setAttribute("datetime", t.getAttribute("datetime"));
                        const w = el("span", { className: cls });
                        w.append(globalThis.AmmonlyDom.icon("bi bi-clock text-secondary small"), " ", st);
                        return w;
                    }
                } catch (err) { globalThis.AmmonlyDebug?.(err); }
            }
            return setIconText(
                el("span", { className: cls }), "bi bi-clock text-secondary small", str.replace(/\.\d{1,6}$/, ""), " "
            );
        },
        json_display: function (val) {
            const str = formatValue(val).trim();
            if (str === "" || str === "{}" || str === "[]") return document.createTextNode("-");
            if (str.startsWith("[") && str.endsWith("]")) {
                try {
                    const arr = JSON.parse(str);
                    if (Array.isArray(arr) && arr.length > 0 && arr.every((x) => typeof x === "string")) {
                        const w = el("span", {
                            className: "d-inline-flex align-items-center gap-1 font-monospace", title: arr.join(", "),
                        });
                        w.appendChild(el("code", { className: "text-secondary font-monospace", textContent: arr[0] }));
                        if (arr.length > 1) {
                            w.appendChild(el("span", {
                                className: "badge bg-secondary-subtle text-secondary small px-1",
                                textContent: `+${arr.length - 1}`,
                            }));
                        }
                        return w;
                    }
                } catch (err) { globalThis.AmmonlyDebug?.(err); }
            }
            return el("code", { className: "badge bg-dark-lt font-monospace", textContent: "{ JSON }", title: str });
        },
        color_picker: function (val) {
            const raw = formatValue(val).trim() || "primary";
            const span = document.createElement("span");
            if (raw.startsWith("#")) {
                span.className = "badge d-inline-flex align-items-center gap-1.5 px-2 py-0.5 border font-monospace";
                Object.assign(span.style, { backgroundColor: `${raw}20`, color: raw, borderColor: `${raw}40` });
                const dot = el("span", { className: "rounded-circle d-inline-block flex-shrink-0" });
                Object.assign(dot.style, { width: "8px", height: "8px", backgroundColor: raw });
                span.append(dot, document.createTextNode(raw.toUpperCase()));
                return span;
            }
            const safeTone = SAFE_COLORS.has(raw) ? raw : "primary";
            span.className = `badge bg-${safeTone}-subtle text-${safeTone} border border-${safeTone}-subtle `
                + "d-inline-flex align-items-center gap-1.5 px-2 py-0.5";
            const dot = el("span", { className: `rounded-circle d-inline-block bg-${safeTone}` });
            Object.assign(dot.style, { width: "8px", height: "8px" });
            const labelSpan = el("span", { className: "text-capitalize", textContent: raw });
            globalThis.AmmonlyDom.setChildren(span, [dot, labelSpan]);
            return span;
        },
        multi_image: function (val) {
            let items = Array.isArray(val) ? val : [];
            if (!Array.isArray(val) && typeof val === "string" && val.trim() !== "") {
                try { const p = JSON.parse(val); if (Array.isArray(p)) items = p; }
                catch (err) { globalThis.AmmonlyDebug?.(err); }
            }
            if (items.length === 0) return document.createTextNode("-");
            const [first, c] = [items[0] || {}, el("div", { className: "d-inline-flex align-items-center gap-1.5" })];
            const src = first.thumb || first.path || "";
            if (src) {
                const img = el("img", {
                    src, alt: first.name || "Photo", loading: "lazy",
                    className: "rounded border object-fit-cover shadow-xs",
                });
                Object.assign(img.style, { width: "20px", height: "20px" });
                c.appendChild(img);
            }
            if (items.length > 1) {
                c.appendChild(el("span", {
                    className: "badge bg-secondary-subtle text-secondary small px-1.5 py-0.5",
                    textContent: `+${items.length - 1}`, title: `${items.length} photos`,
                }));
            }
            return c;
        },
        star_rating: function (val) {
            const num = Number.parseInt(String(val), 10);
            if (Number.isNaN(num) || num <= 0) return document.createTextNode("-");
            const clamped = Math.min(5, Math.max(1, num));
            const c = el("div", {
                className: "d-inline-flex align-items-center gap-0.5 star-rating-grid", title: `${clamped} / 5`,
            });
            c.setAttribute("aria-label", `${clamped} / 5`);
            for (let i = 1; i <= 5; i++) {
                const cls = i <= clamped ? "bi-star-fill text-warning" : "bi-star text-muted opacity-25";
                c.appendChild(el("i", { className: `bi ${cls} fs-6 me-0.5 star-rating__grid-star` }));
            }
            const b = el("span", {
                className: "badge bg-warning-subtle text-warning border border-warning-subtle "
                    + "font-monospace ms-1.5 px-1 py-0.5",
                textContent: `${clamped}/5`,
            });
            b.style.fontSize = "0.72rem";
            c.appendChild(b);
            return c;
        },
        multi_select: function (val, key, record, relModule, _moduleName, canViewRel) {
            const items = parseMultiSelectBadges(val, key, record);
            if (items.length === 0) return document.createTextNode("-");
            const title = items.map((b) => __t(String(b?.label || b?.raw || ""))).filter(Boolean).join(", ");
            const wrap = el("div", { className: "d-inline-flex flex-wrap align-items-center gap-1", title });
            items.slice(0, 3).forEach((b) => wrap.appendChild(buildMultiSelectBadgeEl(b, relModule, canViewRel)));
            if (items.length > 3) {
                wrap.appendChild(el("span", {
                    className: "badge bg-secondary-subtle text-secondary border border-secondary-subtle small px-1.5",
                    textContent: `+${items.length - 3}`,
                }));
            }
            return wrap;
        },
        favorite: function (val, _key, record, _relModule, moduleName) {
            const isFav = Boolean(val == 1 || val === true || record?.is_favorite == 1);
            return createToggleButton(record, moduleName, "btn-ghost-warning js-grid-toggle-favorite", "isFavorite",
                isFav, __t(isFav ? "Remove from favorites" : "Add to favorites"),
                isFav ? "bi-star-fill text-warning" : "bi-star text-secondary opacity-50");
        },
        pin: function (val, _key, record, _relModule, moduleName) {
            const isPin = Boolean(val == 1 || val === true || record?.is_pinned == 1);
            return createToggleButton(record, moduleName, "btn-ghost-danger js-grid-toggle-pin", "isPinned",
                isPin, __t(isPin ? "Unpin record" : "Pin record"),
                isPin ? "bi-pin-angle-fill text-danger" : "bi-pin-angle text-secondary opacity-50");
        },
        relation_polymorphic: function (val, key, record, _relModule, _moduleName, canViewRel) {
            const isUnlinked = Boolean(record?.[key + "_unlinked"]);
            const hasDisp = Boolean(record?.[key + "_display"] ?? record?.[key + "_label"]);
            if (isUnlinked && !hasDisp) return document.createTextNode("-");
            const { modStr, idStr, text } = resolvePolymorphicTarget(val, key, record);
            if (text === "" || text === "-") return document.createTextNode("-");
            if (canViewRel === false || canViewRel === 0 || isUnlinked) return el("span", { textContent: text });
            const safeHref = buildSafeEntityHref(modStr, idStr);
            if (safeHref === "#") return document.createTextNode(text);
            const a = el("a", {
                href: safeHref, title: text, textContent: text,
                className: "engine-relation-link text-decoration-none fw-medium "
                    + "text-primary text-truncate d-inline-block",
            });
            Object.assign(a.style, { maxWidth: "260px", verticalAlign: "middle" });
            return a;
        },
        virtual_composite: function (val, key, record) {
            const str = formatValue(val).trim();
            if (str === "" || str === "-") return document.createTextNode("-");
            const cls = "d-inline-flex align-items-center gap-1.5 text-truncate";
            const span = el("span", { className: cls, title: str });
            span.style.maxWidth = "280px";
            const cat = globalThis.AmmonlyCountryCatalog;
            const flagEl = (key.includes("address") && record?.address_country && cat?.createFlagElement)
                ? cat.createFlagElement(record.address_country) : null;
            if (flagEl) { span.append(flagEl, document.createTextNode(str)); }
            else if (key.includes("address") || key.includes("city")) {
                setIconText(span, "bi bi-geo-alt text-secondary opacity-75", str, " ");
            } else { span.textContent = str; }
            return span;
        },
        country_picker: function (val, key, record) {
            const raw = formatValue(record?.[`${key}_raw`] ?? val).trim();
            const cat = globalThis.AmmonlyCountryCatalog;
            if (cat?.renderGridCell) return cat.renderGridCell(raw);
            return raw === "" || raw === "-" ? document.createTextNode("-") : el("span", { textContent: raw });
        },
        qrcode: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("-");
            const span = el("span", {
                className: "d-inline-flex align-items-center gap-1 badge bg-body-tertiary text-body border",
            });
            if (str.startsWith("data:image/svg+xml") || str.startsWith("data:image/png")) {
                const img = el("img", { src: str, alt: "QR" });
                Object.assign(img.style, { width: "18px", height: "18px" });
                span.appendChild(img);
            } else span.appendChild(globalThis.AmmonlyDom.icon("bi bi-qr-code text-primary"));
            span.appendChild(document.createTextNode("QR"));
            return span;
        },
        editor_fullscreen: function (val) {
            const str = formatValue(val).trim();
            if (str === "") return document.createTextNode("-");
            const plain = globalThis.AmmonlyHtmlSanitizer?.stripHtmlToText(str) ?? str;
            const trunc = plain.length > 70 ? plain.slice(0, 67) + "..." : plain;
            return setIconText(el("span", {
                className: "d-inline-flex align-items-center gap-1 text-truncate", title: plain,
            }), "bi bi-file-earmark-richtext text-secondary small", trunc, " ");
        },
        sla_countdown_badge: function (val, key, record) {
            const str = formatValue(pickDisplay(val, key, record)).trim().replace(/\.\d{1,6}$/, "");
            if (str === "") return document.createTextNode("-");
            const isPaused = Boolean(record?.sla_is_paused == 1 || record?.sla_is_paused === true);
            const cls = isPaused ? "secondary" : ({ breached: "danger", at_risk: "warning" }[
                String(record?.sla_status || "within_sla")
            ] || "success");
            const iconCls = isPaused ? "bi-pause-circle-fill" : "bi-stopwatch-fill";
            return setIconText(el("span", {
                className: `badge bg-${cls}-subtle text-${cls} border border-${cls}-subtle ` +
                    "font-monospace d-inline-flex align-items-center gap-1",
            }), `bi ${iconCls}`, `${str.slice(0, 16)}${isPaused ? " (PAUSED)" : ""}`, " ");
        },
        counterparty_roles: function (val, key, record, relModule, _moduleName, canViewRel) {
            let text = "";
            const rawSnap = record?.buyer_snapshot_json;
            try {
                const snap = typeof rawSnap === "string" && rawSnap.startsWith("{") ? JSON.parse(rawSnap) : rawSnap;
                if (snap?.name) text = String(snap.name).trim();
            } catch (err) { globalThis.AmmonlyDebug?.(err); }
            if (!text) text = formatValue(pickDisplay(val, key, record)).trim();
            if (!text || text === "-") return document.createTextNode("-");
            const wrap = el("span", { className: "d-inline-flex align-items-center gap-1 max-w-100" });
            const cid = String(record?.[key] || "").trim();
            const href = (canViewRel !== false && cid && /^\d+$/.test(cid))
                ? buildSafeEntityHref(relModule || "companies", cid) : "#";
            const main = href !== "#"
                ? el("a", {
                    href, title: text, textContent: text,
                    className: "engine-relation-link text-decoration-none fw-medium text-primary text-truncate",
                })
                : el("span", { textContent: text, className: "text-truncate" });
            main.style.maxWidth = "220px";
            wrap.appendChild(main);
            const extra = (Number(record?.recipient_company_id) > 0 ? 1 : 0)
                + (Number(record?.payer_company_id) > 0 ? 1 : 0);
            if (extra > 0) {
                wrap.appendChild(el("span", {
                    className: "badge bg-info-subtle text-info-emphasis border border-info-subtle small px-1",
                    textContent: `+${extra}`,
                }));
            }
            return wrap;
        },
    };
    function createToggleButton(record, moduleName, extraCls, dataProp, isActive, title, iconCls) {
        const btn = el("button", { type: "button", className: `btn btn-icon btn-sm ${extraCls}`, title });
        globalThis.AmmonlyDom.setChildren(btn, [globalThis.AmmonlyDom.icon(`bi ${iconCls} fs-5`)]);
        Object.assign(btn.dataset, {
            recordId: String(record?.id || ""), module: String(moduleName || record?.module_name || ""),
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
        "6015": specialized.multi_select, "6016": specialized.country_picker,
        country: specialized.country_picker, iso_country: specialized.country_picker,
        relation_mm_badges: specialized.multi_select,
        "7010": specialized.multi_select, virtual_relation_omnibox: specialized.multi_select,
        "7011": specialized.multi_select, "7012": specialized.counterparty_roles,
    });
    globalThis.AmmonlyGridSpecializedRenderers = { renderers: specialized };
})();
