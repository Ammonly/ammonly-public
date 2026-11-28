/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/email-builder/email-builder-renderers.js
 * @description Canvas block preview HTML rendering for modular email builder.
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function escapeHtml(str) {
        if (!str) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function sanitizeCssColor(val, fallback) {
        const str = String(val || "").trim();
        if (/^#[0-9a-fA-F]{3,8}$/.test(str)
            || /^(?:rgb|rgba|hsl|hsla)\([0-9.,%\s/]+\)$/i.test(str)
            || /^var\(--[a-zA-Z0-9_-]+\)$/.test(str)
            || /^[a-zA-Z]{3,20}$/.test(str)) {
            return str;
        }
        return fallback;
    }

    function sanitizeCssLength(val, fallback) {
        const str = String(val || "").trim();
        return /^\d+(?:\.\d+)?(?:px|rem|em|%)$/.test(str) ? str : fallback;
    }

    function sanitizePreviewUrl(rawUrl) {
        const str = String(rawUrl || "").trim();
        if (!str || str.startsWith("//") || str.startsWith("/\\")) {
            return "#";
        }
        if (str.startsWith("#") || str.startsWith("/") || str.startsWith("{{")) {
            return str;
        }
        try {
            const parsed = new URL(str, globalThis.location?.origin || "https://localhost");
            if (parsed.protocol === "https:" || parsed.protocol === "http:" || parsed.protocol === "mailto:") {
                return str;
            }
        } catch {
            return "#";
        }
        return "#";
    }

    function renderBlockPreviewHtml(block) {
        const props = block.props || {};
        switch (block.type) {
            case "email_preheader":
                return `
                    <div class="email-canvas-preheader small p-2 border rounded" style="font-size: 0.75rem;">
                        <i class="bi bi-eye me-1 text-primary"></i>
                        <strong>${__t("Message preview:")}</strong> ${escapeHtml(props.text || "")}
                    </div>
                `;
            case "email_header_logo":
                return `
                    <div class="text-center py-2 border-bottom">
                        <span class="fs-4 fw-bold text-dark">${escapeHtml(props.app_name || "Ammonly")}</span>
                    </div>
                `;
            case "email_heading":
                return `
                    <h2 class="fw-bold mb-0 email-canvas-heading"
                        style="color: ${sanitizeCssColor(props.color, "#1e293b")};">
                        ${escapeHtml(props.text || __t("Heading"))}
                    </h2>
                `;
            case "email_paragraph":
                return `
                    <div class="email-canvas-paragraph"
                         style="color: ${sanitizeCssColor(props.color, "#334155")}; line-height: 1.6;">
                        ${escapeHtml(props.content || "")}
                    </div>
                `;
            case "email_cta_button": {
                const safeHref = escapeHtml(sanitizePreviewUrl(props.url));
                const displayUrl = safeHref === "#" && props.url && !String(props.url).trim().startsWith("#")
                    ? "#"
                    : escapeHtml(props.url || "");
                return `
                    <div class="text-center my-3">
                        <a href="#"
                           data-preview-href="${safeHref}"
                           class="btn text-white px-4 py-2 text-decoration-none shadow-sm"
                           style="background-color: ${sanitizeCssColor(props.background_color, "#206bc4")};
                                  border-radius: ${sanitizeCssLength(props.border_radius, "6px")};">
                            ${escapeHtml(props.text || __t("Button"))}
                        </a>
                        <div class="small text-muted mt-1" style="font-size: 0.7rem;">
                            Link: ${displayUrl}
                        </div>
                    </div>
                `;
            }
            case "email_callout_box":
                return `
                    <div class="email-canvas-callout p-3 my-2 border-start border-4 rounded"
                         style="--callout-bg: ${sanitizeCssColor(props.background_color, "#f0f6fc")};
                                --callout-border: ${sanitizeCssColor(props.border_color, "#206bc4")};">
                        ${props.title
                            ? `<div class="fw-bold mb-1 email-callout-title">${escapeHtml(props.title)}</div>`
                            : ""}
                        <div class="email-callout-content small">${escapeHtml(props.content || "")}</div>
                    </div>
                `;
            case "email_divider": {
                const borderColor = sanitizeCssColor(props.color, "#e2e8f0");
                return `<hr class="my-3" style="border-color: ${borderColor}; opacity: 1;">`;
            }
            case "email_key_value_list": {
                const items = Array.isArray(props.items) ? props.items : [];
                return `
                    <table class="table table-sm mb-0">
                        ${items.map((it) => `
                            <tr>
                                <td class="text-muted fw-semibold" style="width: 35%;">
                                    ${escapeHtml(it.label || "")}:
                                </td>
                                <td>${escapeHtml(it.value || "")}</td>
                            </tr>
                        `).join("")}
                    </table>
                `;
            }
            case "email_spacer":
                return `
                    <div class="text-center text-muted"
                         style="height: ${Number.parseInt(props.height || 24, 10)}px;
                                border: 1px dashed rgba(0,0,0,0.1); line-height: 24px; font-size: 0.7rem;">
                        ${__t("Spacer (")}${Number.parseInt(props.height || 24, 10)}px)
                    </div>
                `;
            case "email_footer_unsubscribe":
                return `
                    <div class="text-center pt-3 border-top text-muted small mt-3" style="font-size: 0.75rem;">
                        <p class="fw-bold mb-1">${escapeHtml(props.company_name || "Ammonly")}</p>
                        <p class="mb-0">${escapeHtml(props.notice_text || "")}</p>
                    </div>
                `;
            default:
                return `<div class="p-2 border rounded">${escapeHtml(block.type)}</div>`;
        }
    }


    globalThis.AmmonlyEmailRenderers = {
        renderBlockPreviewHtml,
    };
})();
