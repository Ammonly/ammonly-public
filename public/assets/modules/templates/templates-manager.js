/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/templates/templates-manager.js
 * @description Full-width Configuration & Sandboxed Preview (`tree`) controller for
 *              `pdf_templates` (`#60`) and `mail_templates` (`#22`).
 *              Renders template HTML inside an isolated `<iframe sandbox="">` (`srcdoc`),
 *              supports viewport toggling (A4 Portrait/Landscape, Desktop/Mobile, Full),
 *              bidirectional `?record_id=` deep-linking, and 1-click Visual Builder navigation.
 * @module Modules/Templates/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);

    let activeModule = "pdf_templates";
    let currentTemplateId = 0;
    let cachedTemplates = [];

    function getContainer() {
        return byId(`view-tree-container-${activeModule}`)
            || byId("view-tree-container-pdf_templates")
            || byId("view-tree-container-mail_templates");
    }

    function resolveTierQueryParam() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        return params.get("tier") || "";
    }

    function resolveInitialTemplateId() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const id = Number.parseInt(params.get("record_id") || params.get("template_id") || "0", 10);
        return Number.isNaN(id) || id <= 0 ? 0 : id;
    }

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) {
            return json.data.records;
        }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function extractSingleRecord(json) {
        if (json?.data?.record && typeof json.data.record === "object") {
            return json.data.record;
        }
        if (json?.data && typeof json.data === "object" && !Array.isArray(json.data)) {
            return json.data;
        }
        return json && typeof json === "object" ? json : {};
    }

    function buildBuilderUrl(basePath, modName, id, routeUrl, tier) {
        const prefix = modName === "pdf_templates" ? "/pdf/templates/builder/" : "/mail/templates/builder/";
        const tierSuffix = tier ? `&tier=${encodeURIComponent(tier)}` : "";
        const returnPath = `${routeUrl}?view_mode=tree&record_id=${encodeURIComponent(String(id))}${tierSuffix}`;
        const query = new URLSearchParams({ return_url: returnPath });
        if (tier) {
            query.set("tier", tier);
        }
        return `${basePath}${prefix}${encodeURIComponent(String(id))}?${query.toString()}`;
    }

    function toggleLinkButton(btn, href, visible) {
        if (!btn) {
            return;
        }
        if (visible) {
            btn.setAttribute("href", href);
        }
        btn.classList.toggle("d-none", !visible);
        btn.classList.toggle("d-inline-flex", visible);
    }

    function updateStatusBadge(record, hasId) {
        const statusBadge = byId("templates-manager-status-badge");
        if (!statusBadge) {
            return;
        }
        const isActive = Number(record?.special_access ?? 1) === 1
            && String(record?.status || "active") !== "archived";
        statusBadge.className = isActive
            ? "badge bg-success-lt text-success"
            : "badge bg-secondary-lt text-secondary";
        statusBadge.textContent = isActive ? __t("Active") : __t("Inactive");
        statusBadge.classList.toggle("d-none", !hasId);
    }

    function updateHeaderLinksAndMeta(record) {
        const container = getContainer();
        if (!container) {
            return;
        }
        const modName = container.dataset.moduleName || activeModule;
        const basePath = container.dataset.basePath || "";
        const defaultRoute = modName === "pdf_templates" ? "/pdf-templates" : "/mail-templates";
        const routeUrl = container.dataset.routeUrl || defaultRoute;
        const tier = resolveTierQueryParam();
        const tierQuery = tier ? `?tier=${encodeURIComponent(tier)}` : "";
        const hasId = Boolean(record?.id);
        const encId = hasId ? encodeURIComponent(String(record.id)) : "";

        toggleLinkButton(
            byId("btn-templates-open-builder"),
            hasId ? buildBuilderUrl(basePath, modName, record.id, routeUrl, tier) : "",
            hasId
        );
        toggleLinkButton(byId("btn-templates-edit-record"), `${routeUrl}/${encId}/edit${tierQuery}`, hasId);
        toggleLinkButton(byId("btn-templates-open-record"), `${routeUrl}/${encId}${tierQuery}`, hasId);
        updateStatusBadge(record, hasId);
        updateMetadataStrip(record, modName);
    }

    function updateMetadataStrip(record, modName) {
        const setTxt = (id, val) => {
            const el = byId(id);
            if (el) { el.textContent = val || "—"; }
        };
        if (!record) {
            setTxt("tpl-meta-code", "—");
            setTxt("tpl-meta-primary", "—");
            setTxt("tpl-meta-secondary", "—");
            setTxt("tpl-meta-lang", "—");
            return;
        }
        const isPdf = modName === "pdf_templates";
        setTxt("tpl-meta-code", String(record.code || record.template_code || "—"));
        setTxt("tpl-meta-primary", String(isPdf ? (record.target_module || "—") : (record.subject || "—")));
        const formatText = isPdf
            ? `${record.page_format || "A4"} (${record.page_orientation || "portrait"})`
            : String(record.category || "general");
        setTxt("tpl-meta-secondary", formatText);
        setTxt("tpl-meta-lang", String(record.language_code || record.lang || "ALL").toUpperCase());
    }

    function buildPreviewSrcdoc(record) {
        const css = String(record?.css_styles || "");
        const header = String(record?.header_html || "");
        const body = String(record?.body_html || "");
        const footer = String(record?.footer_html || "");
        const hasContent = header.trim() !== "" || body.trim() !== "" || footer.trim() !== "";
        const fallbackStyle = "padding:3rem;text-align:center;color:#64748b;font-family:system-ui,sans-serif;";
        const fallbackBody = `<div style="${fallbackStyle}">`
            + `${__t("This template has no HTML body yet. Click \"Open Visual Builder\" to design it.")}</div>`;

        return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:;">
<style>
  html, body {
    margin: 0; padding: 0; background: #ffffff; color: #1e293b;
    font-family: system-ui, -apple-system, sans-serif;
  }
  .ammonly-tpl-wrap { padding: 24px 28px; box-sizing: border-box; }
  .ammonly-tpl-header { margin-bottom: 16px; }
  .ammonly-tpl-footer { margin-top: 24px; }
  img { max-width: 100%; height: auto; }
  table { max-width: 100%; }
  ${css}
</style>
</head>
<body>
  <div class="ammonly-tpl-wrap">
    ${header ? `<header class="ammonly-tpl-header">${header}</header>` : ""}
    <main class="ammonly-tpl-body">${hasContent ? body : fallbackBody}</main>
    ${footer ? `<footer class="ammonly-tpl-footer">${footer}</footer>` : ""}
  </div>
</body>
</html>`;
    }

    function syncUrlRecordId() {
        try {
            const url = new URL(globalThis.location.href);
            if (currentTemplateId > 0) {
                url.searchParams.set("record_id", String(currentTemplateId));
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Templates URL sync skipped:", err);
        }
    }

    async function selectTemplate(templateId) {
        const id = Number.parseInt(String(templateId || "0"), 10);
        const container = getContainer();
        if (Number.isNaN(id) || id <= 0 || !container) {
            updateHeaderLinksAndMeta(null);
            return;
        }
        currentTemplateId = id;
        const select = byId("templates-manager-select");
        if (select && select.value !== String(id)) {
            select.value = String(id);
        }
        syncUrlRecordId();

        const basePath = container.dataset.basePath || "";
        const modName = container.dataset.moduleName || activeModule;
        const tier = resolveTierQueryParam();
        const tierSuffix = tier ? `?tier=${encodeURIComponent(tier)}` : "";
        const spinner = byId("templates-loading-spinner");
        spinner?.classList.remove("d-none");

        const detailUrl = `${basePath}/api/v1/engine/`
            + `${encodeURIComponent(modName)}/${encodeURIComponent(String(id))}${tierSuffix}`;
        try {
            const res = await globalThis.fetch(detailUrl, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const json = await res.json();
            const fullRecord = extractSingleRecord(json);
            const merged = { ...cachedTemplates.find((t) => Number(t.id) === id), ...fullRecord, id };
            updateHeaderLinksAndMeta(merged);
            const frame = byId("templates-manager-preview-frame");
            if (frame) {
                frame.setAttribute("sandbox", "");
                frame.setAttribute("referrerpolicy", "no-referrer");
                frame.srcdoc = buildPreviewSrcdoc(merged);
            }
        } catch (err) {
            globalThis.console?.warn?.("[TemplatesManager] Detail load error:", err);
        } finally {
            spinner?.classList.add("d-none");
        }
    }

    async function loadTemplatesCatalog(preferredId = 0) {
        const container = getContainer();
        const select = byId("templates-manager-select");
        if (!container || !select) {
            return;
        }
        const basePath = container.dataset.basePath || "";
        const modName = container.dataset.moduleName || activeModule;
        const tier = resolveTierQueryParam();
        const query = new URLSearchParams({ limit: "200" });
        if (tier) {
            query.set("tier", tier);
        }

        try {
            const res = await globalThis.fetch(
                `${basePath}/api/v1/engine/${encodeURIComponent(modName)}?${query.toString()}`,
                { headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } }
            );
            const json = await res.json();
            cachedTemplates = extractRecords(json);
            select.replaceChildren();

            const emptyState = byId("templates-empty-state");
            const stage = byId("templates-manager-stage");
            if (cachedTemplates.length === 0) {
                const emptyOpt = document.createElement("option");
                emptyOpt.value = "";
                emptyOpt.textContent = __t("No templates available");
                select.appendChild(emptyOpt);
                emptyState?.classList.remove("d-none");
                stage?.classList.add("d-none");
                updateHeaderLinksAndMeta(null);
                return;
            }
            emptyState?.classList.add("d-none");
            stage?.classList.remove("d-none");

            cachedTemplates.forEach((tpl) => {
                const opt = document.createElement("option");
                opt.value = String(tpl.id);
                const name = tpl.name || tpl.label || tpl.code || `Template #${tpl.id}`;
                const suffix = tpl.code ? ` (${tpl.code})` : "";
                opt.textContent = `#${tpl.id} ${name}${suffix}`;
                select.appendChild(opt);
            });
            const hasPref = preferredId > 0 && cachedTemplates.some((t) => Number(t.id) === preferredId);
            const chosenId = hasPref ? preferredId : Number(cachedTemplates[0].id);
            await selectTemplate(chosenId);
        } catch (err) {
            globalThis.console?.warn?.("[TemplatesManager] Catalog load error:", err);
        }
    }

    function applyViewport(viewportMode) {
        const sheet = byId("templates-preview-sheet");
        if (!sheet) {
            return;
        }
        sheet.className = `templates-preview-sheet templates-preview-sheet--${viewportMode}`;
        document.querySelectorAll(".js-tpl-viewport-btn").forEach((btn) => {
            btn.classList.toggle("active", btn.dataset.viewport === viewportMode);
        });
    }

    function bindEvents() {
        byId("templates-manager-select")?.addEventListener("change", (e) => {
            selectTemplate(e.target.value);
        });
        byId("btn-templates-refresh")?.addEventListener("click", () => {
            loadTemplatesCatalog(currentTemplateId);
        });
        document.querySelectorAll(".js-tpl-viewport-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                applyViewport(btn.dataset.viewport || "full");
            });
        });
    }

    async function init(modName) {
        if (modName) {
            activeModule = modName;
        } else if (byId("view-tree-container-mail_templates")) {
            activeModule = "mail_templates";
        } else {
            activeModule = "pdf_templates";
        }
        const container = getContainer();
        if (!container) {
            return;
        }
        const preferredId = resolveInitialTemplateId();
        if (container.dataset.bound !== "1") {
            container.dataset.bound = "1";
            bindEvents();
            await loadTemplatesCatalog(preferredId);
            return;
        }
        if (preferredId > 0 && preferredId !== currentTemplateId) {
            await selectTemplate(preferredId);
        }
    }

    function autoInitVisibleContainer() {
        const c = getContainer();
        if (c && !c.classList.contains("d-none")) {
            init(c.dataset.moduleName);
        }
    }

    globalThis.AmmonlyTemplatesManager = { init, selectTemplate, reload: loadTemplatesCatalog, buildPreviewSrcdoc };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", autoInitVisibleContainer);
    } else {
        autoInitVisibleContainer();
    }
    document.addEventListener("htmx:afterSwap", autoInitVisibleContainer);
})();
