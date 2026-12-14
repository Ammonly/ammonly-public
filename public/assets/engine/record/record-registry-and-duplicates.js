/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-registry-and-duplicates.js
 * @description Zero-hardcoding frontend assistant for:
 *              1. Company Registry Lookup (`GET /api/v1/engine/{module}/registry-lookup`):
 *                 attaches a lookup button to `lookup_field` ONLY when an active `company_registry`
 *                 integration is enabled for the current module in `{$prefix}mod_integrations_records`.
 *              2. Single-Record Duplicate Detection & Merge (`GET .../duplicates`, `POST .../merge`):
 *                 alerts operators about potential duplicate records on the detail card and executes
 *                 one-click authorized merges via `UniversalRecordMergeService`.
 * @module Engine/Record/RegistryAndDuplicates
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function prefixUrl(path) {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(path);
        }
        const prefix = globalThis.AmmonlyUtils?.resolveBasePath?.() || document.body?.dataset?.basePath || "";
        return prefix && !path.startsWith(prefix + "/") ? `${prefix}${path}` : path;
    }

    function applyMappedFieldsToForm(formEl, mappedFields) {
        if (!mappedFields || typeof mappedFields !== "object") { return 0; }
        let updated = 0;
        for (const [fieldKey, val] of Object.entries(mappedFields)) {
            const safeKey = String(fieldKey).replaceAll(/\W/g, "");
            const input = formEl.querySelector?.(`[name="${safeKey}"]`);
            if (input && val !== null && val !== undefined) {
                input.value = String(val);
                input.dispatchEvent?.(new Event("input", { bubbles: true }));
                input.dispatchEvent?.(new Event("change", { bubbles: true }));
                updated += 1;
            }
        }
        return updated;
    }

    async function executeRegistryLookup(formEl, moduleName, lookupField) {
        const safeKey = String(lookupField).replaceAll(/\W/g, "");
        const input = formEl.querySelector?.(`[name="${safeKey}"]`);
        const rawId = (input?.value || "").trim();
        if (!rawId) { return null; }

        const url = prefixUrl(
            `/api/v1/engine/${encodeURIComponent(moduleName)}/registry-lookup?identifier=${encodeURIComponent(rawId)}`
        );
        const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
        const json = await res.json().catch(() => ({}));
        if (res.ok && json?.data?.matched) {
            applyMappedFieldsToForm(formEl, json.data.mapped_fields);
            globalThis.showToast?.("success", __t("Entity details populated from registry."));
            return json.data;
        }
        globalThis.showToast?.("warning", json?.error || __t("No matching entity found in active registries."));
        return json?.data || null;
    }

    async function hydrateFormRegistryButton(formEl) {
        const mod = formEl?.dataset?.module || "";
        if (!mod || formEl?.dataset?.registryChecked === mod) { return false; }
        if (formEl?.dataset) {
            formEl.dataset.registryChecked = mod;
        }
        const res = await globalThis.AmmonlyApiClient.raw(
            prefixUrl(`/api/v1/engine/${encodeURIComponent(mod)}/registry-lookup?describe=1`),
            { headers: { "Accept": "application/json" } }
        );
        const json = await res.json().catch(() => ({}));
        const meta = json?.data;
        if (!meta?.enabled || !meta?.lookup_field) { return false; }

        const safeKey = String(meta.lookup_field).replaceAll(/\W/g, "");
        const input = formEl.querySelector?.(`[name="${safeKey}"]`);
        if (!input || input.parentElement?.querySelector?.(".js-registry-lookup-btn")) { return false; }

        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-sm btn-outline-primary mt-1 js-registry-lookup-btn";
        btn.setAttribute("aria-label", __t("Fetch from Registry"));
        btn.title = __t("Fetch from Registry");
        const btnLabelHtml = escapeHtml(__t("Fetch from Registry"));
        btn.innerHTML = `<i class="bi bi-building-check me-1" aria-hidden="true"></i>${btnLabelHtml}`;
        btn.addEventListener("click", () => executeRegistryLookup(formEl, mod, safeKey));
        input.parentElement?.appendChild?.(btn);
        return true;
    }

    async function mergeDuplicateIntoMaster(moduleName, masterId, duplicateId) {
        const url = prefixUrl(
            `/api/v1/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(masterId)}/merge`
        );
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify({ merged_ids: [Number(duplicateId)] }),
        });
        return res.json().catch(() => ({ success: false }));
    }

    async function hydrateDetailDuplicateBanner(detailRoot) {
        const outlet = detailRoot?.querySelector?.("#engine-record-view-outlet") || detailRoot;
        const mod = outlet?.dataset?.module || "";
        const recId = outlet?.dataset?.recordId || "";
        const checkKey = `${mod}:${recId}`;
        if (!mod || !recId || outlet?.dataset?.duplicatesChecked === checkKey
            || outlet?.querySelector?.('[data-duplicate-banner="1"]')) {
            return [];
        }
        if (outlet?.dataset) {
            outlet.dataset.duplicatesChecked = checkKey;
        }

        const url = prefixUrl(`/api/v1/engine/${encodeURIComponent(mod)}/${encodeURIComponent(recId)}/duplicates`);
        const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
        const json = await res.json().catch(() => ({}));
        const dups = Array.isArray(json?.data?.duplicates) ? json.data.duplicates : [];
        const canMerge = Boolean(json?.data?.can_merge);
        if (dups.length === 0) { return []; }

        const banner = document.createElement("div");
        banner.className = "alert alert-warning py-2 px-3 mb-2 d-flex align-items-center justify-content-between gap-2";
        banner.dataset.duplicateBanner = "1";
        const first = dups[0];
        const mergeBtnHtml = canMerge
            ? `<button type="button" class="btn btn-sm btn-warning js-merge-duplicate-btn" `
                + `data-dup-id="${Number(first.id || 0)}">${escapeHtml(__t("Merge Duplicate"))}</button>`
            : "";
        banner.innerHTML = `<span class="small"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>`
            + `${escapeHtml(__t("Potential duplicate"))}: <strong>${escapeHtml(first.title)}</strong> `
            + `(${escapeHtml(first.matched_field)})</span>${mergeBtnHtml}`;
        banner.querySelector?.(".js-merge-duplicate-btn")?.addEventListener("click", async () => {
            const merged = await mergeDuplicateIntoMaster(mod, recId, first.id);
            if (merged?.success) { banner.classList.add("d-none"); }
        });
        outlet.prepend?.(banner);
        return dups;
    }

    function init(root = document) {
        const scope = root || document;
        const formEl = scope?.id === "record-form"
            ? scope
            : (scope?.querySelector?.("#record-form") || scope?.querySelector?.("form[data-module]"));
        if (formEl) { hydrateFormRegistryButton(formEl); }
        const detailEl = scope?.id === "engine-detail-section"
            ? scope
            : scope?.querySelector?.("#engine-detail-section");
        if (detailEl) { hydrateDetailDuplicateBanner(detailEl); }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => init(document));
    } else {
        init(document);
    }
    document.addEventListener?.("htmx:afterSwap", (evt) => {
        init(evt?.detail?.target || evt?.detail?.elt || document);
    });
    document.addEventListener?.("amm:surfaceSwapped", () => init(document));

    globalThis.AmmonlyRegistryAndDuplicates = {
        init,
        hydrateFormRegistryButton,
        executeRegistryLookup,
        hydrateDetailDuplicateBanner,
        mergeDuplicateIntoMaster,
        applyMappedFieldsToForm,
    };
})();
