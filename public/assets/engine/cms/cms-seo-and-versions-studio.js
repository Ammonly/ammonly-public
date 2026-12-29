/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-seo-and-versions-studio.js
 * @description 8/12 Live Google SERP SEO Studio + Immutable Content Version History & Restore controller.
 */
(function () {
    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    function buildRecordApiBase(root) {
        const mod = root.dataset.module || "";
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        const rawPath = `/api/v1/engine/${encodeURIComponent(mod)}/${id}`;
        let b = String(root.dataset.basePath || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        let base = rawPath;
        if (b) base = rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        else if (globalThis.AmmonlyUtils?.prefixPath) base = globalThis.AmmonlyUtils.prefixPath(rawPath);
        const tier = (root.dataset.tier || "").trim();
        return { base, tier, id };
    }

    function updateCounter(badge, len, optMin, optMax) {
        if (!badge) return;
        badge.textContent = `${len} / ${optMax}`;
        let cls = "bg-secondary-lt text-secondary";
        if (len >= optMin && len <= optMax) cls = "bg-success-lt text-success";
        else if (len > optMax) cls = "bg-warning-lt text-warning";
        badge.className = `badge tabular-nums ${cls}`;
    }

    function initSeoStudio(root) {
        if (!root || root.dataset.seoStudioBound === "1") return;
        root.dataset.seoStudioBound = "1";

        const titleIn = root.querySelector('[data-seo-key="meta_title"]');
        const descIn = root.querySelector('[data-seo-key="meta_description"]');
        const slugIn = root.querySelector('[data-seo-key="slug"]');
        const serpTitle = root.querySelector(".js-seo-serp-title");
        const serpDesc = root.querySelector(".js-seo-serp-desc");
        const serpUrl = root.querySelector(".js-seo-serp-url");
        const titleBadge = root.querySelector(".js-seo-title-counter");
        const descBadge = root.querySelector(".js-seo-desc-counter");
        const saveBtn = root.querySelector(".js-seo-studio-save");
        const statusEl = root.querySelector(".js-seo-studio-status");

        const refresh = () => {
            const fbTitle = root.dataset.fallbackTitle || t("Page Title", "Page Title");
            const fbDesc = root.dataset.fallbackDesc || t("Meta description preview...", "Meta description preview...");
            const mt = (titleIn?.value || "").trim();
            const md = (descIn?.value || "").trim();
            const slug = (slugIn?.value || "").trim();
            const cmsBase = root.dataset.publicBasePath
                ?? globalThis.AmmonlyUtils?.resolveTierBasePath?.("cms", "/cms")
                ?? "/cms";
            if (serpTitle) serpTitle.textContent = (mt || fbTitle).slice(0, 65);
            if (serpDesc) serpDesc.textContent = (md || fbDesc).slice(0, 165);
            if (serpUrl) serpUrl.textContent = `${cmsBase}/${slug || "example-slug"}`;
            updateCounter(titleBadge, mt.length, 45, 60);
            updateCounter(descBadge, md.length, 115, 160);
        };

        root.querySelectorAll(".js-seo-field").forEach((el) => el.addEventListener("input", refresh));
        refresh();

        saveBtn?.addEventListener("click", async () => {
            if (root.dataset.canEdit !== "1") return;
            const { base, tier, id } = buildRecordApiBase(root);
            if (id <= 0) return;
            const payload = {};
            root.querySelectorAll(".js-seo-field").forEach((el) => {
                if (el.dataset.seoKey && "value" in el) payload[el.dataset.seoKey] = el.value;
            });
            saveBtn.disabled = true;
            if (statusEl) statusEl.textContent = t("Saving SEO metadata...", "Saving SEO metadata...");
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(base, {
                    method: "PUT",
                    headers: {
                        "Content-Type": "application/json",
                        "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                        ...(tier ? { "X-Admin-Tier": tier } : {}),
                    },
                    body: JSON.stringify(payload),
                });
                if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
                if (statusEl) statusEl.textContent = t("SEO metadata saved.", "SEO metadata saved.");
                globalThis.AmmonlyUtils?.showToast?.("success", t("SEO metadata saved.", "SEO metadata saved."));
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`;
            } finally {
                saveBtn.disabled = false;
            }
        });
    }

    function renderVersionRow(v, canRestore, onRestore) {
        const item = document.createElement("div");
        item.className = "list-group-item d-flex align-items-center justify-content-between gap-2 py-2";
        const left = document.createElement("div");
        left.className = "min-w-0";
        const head = document.createElement("div");
        head.className = "small fw-semibold";
        const noteSuffix = v.version_note ? ` — ${v.version_note}` : "";
        head.textContent = `v${v.version_number ?? "?"}${noteSuffix}`;
        const meta = document.createElement("div");
        meta.className = "extra-small text-secondary font-monospace";
        meta.textContent = `${v.created_at || ""} · ${String(v.sha1_hash || "").slice(0, 8)}`;
        left.append(head, meta);
        item.appendChild(left);

        if (canRestore) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn btn-xs btn-outline-primary flex-shrink-0";
            btn.textContent = t("Restore", "Restore");
            btn.addEventListener("click", () => onRestore(Number(v.id || 0), v.version_number));
            item.appendChild(btn);
        }
        return item;
    }

    function initVersionsPanel(root) {
        if (!root || root.dataset.versionsBound === "1") return;
        root.dataset.versionsBound = "1";

        const listEl = root.querySelector(".js-versions-list");
        const statusEl = root.querySelector(".js-versions-status");
        const refreshBtn = root.querySelector(".js-versions-refresh");
        const canRestore = root.dataset.canRestore === "1";

        const loadVersions = async () => {
            const { base, tier, id } = buildRecordApiBase(root);
            if (!listEl || id <= 0) return;
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(`${base}/content-versions`, {
                    headers: {
                        "Accept": "application/json",
                        ...(tier ? { "X-Admin-Tier": tier } : {}),
                    },
                });
                if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
                const payload = await resp.json();
                const versions = payload?.data?.versions || payload?.versions || [];
                listEl.replaceChildren();
                if (!Array.isArray(versions) || versions.length === 0) {
                    const empty = document.createElement("div");
                    empty.className = "text-center text-secondary py-4 small";
                    empty.textContent = t("No saved versions yet.", "No saved versions yet.");
                    listEl.appendChild(empty);
                    return;
                }
                const ul = document.createElement("div");
                ul.className = "list-group list-group-flush border rounded";
                versions.forEach((v) => ul.appendChild(renderVersionRow(v, canRestore, restoreVersion)));
                listEl.appendChild(ul);
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Load error", "Load error")}: ${err.message}`;
            }
        };

        const restoreVersion = async (versionId, verNum) => {
            if (versionId <= 0 || !globalThis.confirm?.(`Restore version v${verNum}?`)) return;
            const { base, tier } = buildRecordApiBase(root);
            if (statusEl) statusEl.textContent = t("Restoring version...", "Restoring version...");
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(`${base}/content-versions-restore`, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                        ...(tier ? { "X-Admin-Tier": tier } : {}),
                    },
                    body: JSON.stringify({ version_id: versionId, version_note: `Restored from v${verNum}` }),
                });
                if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
                if (statusEl) statusEl.textContent = t("Version restored. Reloading...", "Version restored.");
                globalThis.AmmonlyUtils?.showToast?.("success", t("Version restored.", "Version restored."));
                loadVersions();
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Restore failed", "Restore failed")}: ${err.message}`;
            }
        };

        refreshBtn?.addEventListener("click", loadVersions);
        loadVersions();
    }

    function initAll(scope) {
        const container = scope instanceof Element || scope instanceof Document ? scope : document;
        container.querySelectorAll(".js-cms-seo-studio").forEach(initSeoStudio);
        container.querySelectorAll(".js-cms-versions-panel").forEach(initVersionsPanel);
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));

    globalThis.AmmonlyCmsSeoAndVersionsStudio = { initAll, initSeoStudio, initVersionsPanel };
})();
