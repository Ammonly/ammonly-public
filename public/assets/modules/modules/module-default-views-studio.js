/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Authoritative Module Default Views Configuration Studio Controller (`module-default-views-studio.js`).
 * Orchestrates collection-mode defaults, opening shared DataGrid/Cards customizer modals in `module_default`
 * scope, and clearing personal user overrides for a target module (`Panel -> [Tier] -> Modules`).
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundStudios = new WeakSet();
    const notify = (msg, type = "success") => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const csrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    const jsonHeaders = () => ({
        "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
    });
    const prefixPath = (rawPath) => globalThis.AmmonlyUtils?.prefixPath
        ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;

    function refreshSurface() {
        const nav = globalThis.AmmonlySurfaceNavigator;
        const curUrl = (globalThis.location?.pathname || "/") + (globalThis.location?.search || "");
        if (document.getElementById?.("ammonly-workspace-outlet") && typeof nav?.navigateWorkspace === "function") {
            nav.navigateWorkspace(curUrl, { pushHistory: false, skipDirtyCheck: true });
        } else {
            globalThis.location?.reload?.();
        }
    }

    async function sendStudioRequest(url, method, bodyObj, okMsg, errMsg) {
        if (!globalThis.AmmonlyApiClient?.raw) return false;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(prefixPath(url), {
                method,
                credentials: "same-origin",
                headers: jsonHeaders(),
                body: bodyObj ? JSON.stringify(bodyObj) : undefined,
            });
            const json = await res.json().catch(() => null);
            if (!res.ok || json?.success === false) {
                notify(globalThis.AmmonlyApiClient.extractError?.(json, __t(errMsg)) || __t(errMsg), "danger");
                return false;
            }
            notify(__t(okMsg), "success");
            return true;
        } catch {
            notify(__t(errMsg), "danger");
            return false;
        }
    }

    function readCollectionDraft(studioEl) {
        const defaultView = studioEl.querySelector?.('[data-studio-role="default-view"]')?.value || "list";
        const perPage = Number.parseInt(
            studioEl.querySelector?.('[data-studio-role="per-page"]')?.value || "25", 10
        ) || 25;
        const tabsStyle = studioEl.querySelector?.('[data-studio-role="filter-tabs-style"]')?.value || "full";
        return { default_view: defaultView, per_page: perPage, filter_tabs_style: tabsStyle };
    }

    async function dispatchStudioAction(act, studioEl, mod, tier, baseApi) {
        if (act === "open-columns-modal") {
            globalThis.AmmonlyGridFilterColumns?.openCustomizeModal?.(mod, 0, { scope: "module_default", tier });
            return;
        }
        if (act === "open-cards-modal") {
            globalThis.AmmonlyGridCardsConfigModal?.openCardsConfigModal?.(mod, 0, { scope: "module_default", tier });
            return;
        }
        if (act === "save-collection") {
            const body = { scope: "collection", preferences: readCollectionDraft(studioEl) };
            const ok = await sendStudioRequest(
                `${baseApi}/view-defaults`, "PUT", body,
                "Module default collection view saved.", "Failed to save module default view."
            );
            if (ok) refreshSurface();
            return;
        }
        if (act === "reset-collection") {
            const ok = await sendStudioRequest(
                `${baseApi}/view-defaults`, "PUT", { scope: "collection", reset_scope: true },
                "Factory collection defaults restored.", "Failed to restore defaults."
            );
            if (ok) refreshSurface();
            return;
        }
        if (act === "clear-user-overrides") {
            const msg = __t(
                "Clear personal view customizations for all users of this module so everyone sees module defaults?"
            );
            if (await askConfirm(msg)) {
                await sendStudioRequest(
                    `${baseApi}/user-view-overrides`, "DELETE", { scope: "all" },
                    "Personal user view overrides cleared.", "Failed to clear user view overrides."
                );
            }
        }
    }

    function mountStudio(studioEl) {
        if (!studioEl || boundStudios.has(studioEl) || studioEl.dataset?.studioBound === "1") return;
        boundStudios.add(studioEl);
        if (studioEl.dataset) studioEl.dataset.studioBound = "1";

        const mod = (studioEl.dataset?.targetModule || "").trim();
        const tier = (studioEl.dataset?.targetTier || "panel").trim();
        if (!mod) return;
        const baseApi = `/api/v1/system/modules/${encodeURIComponent(tier)}/${encodeURIComponent(mod)}`;

        studioEl.addEventListener("click", (e) => {
            const btn = e.target?.closest?.("[data-studio-action]");
            if (!btn) return;
            e.preventDefault();
            dispatchStudioAction(btn.dataset.studioAction, studioEl, mod, tier, baseApi);
        });
    }

    function init(scope = document) {
        (scope?.querySelectorAll?.('[data-module-default-views-studio="1"]') || []).forEach(mountStudio);
        globalThis.AmmonlyRecordFieldsCustomizer?.init?.(scope);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener("htmx:afterSwap", (e) => init(e?.detail?.elt || e?.target || document));
        document.addEventListener("amm:surfaceSwapped", () => init(document));
    }

    root.AmmonlyModuleDefaultViewsStudio = Object.freeze({ init, mountStudio });
})(globalThis);
