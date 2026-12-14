/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file context-switcher.js
 * @description Handles session-scoped client instance and Panel managed-tier context switching
 *              plus consumption of SSR bottom-right tier toast notifications (`data-tier-toast`).
 */

(function () {
    const TIER_TOAST_FALLBACKS = Object.freeze({
        tier_switched_toast: "Active tier switched to: {tier}",
        tier_fallback_panel_toast:
            "Switched active tier to {tier} because this module does not support multi-tier mode for {previous_tier}.",
    });

    function resetTriggerButton(triggerEl) {
        if (!triggerEl) {
            return;
        }
        triggerEl.classList?.remove("disabled");
        triggerEl.removeAttribute?.("aria-busy");
        if ("disabled" in triggerEl) {
            triggerEl.disabled = false;
        }
    }

    function handleContextRedirect() {
        const currentUrl = new URL(globalThis.location.href);
        const hadContextParam = currentUrl.searchParams.has("context");
        currentUrl.searchParams.delete("context");
        if (hadContextParam) {
            globalThis.AmmonlySafeRedirector?.safeRedirect(currentUrl.toString(), "/");
            return;
        }
        globalThis.location.reload();
    }

    /**
     * Sends API request to switch active instance context and reloads the page on success.
     *
     * @param {number|string} instanceId 0 for local console, >0 for remote instance.
     * @param {HTMLElement|null} triggerBtn Optional trigger button element.
     * @returns {Promise<void>}
     */
    async function switchInstanceContext(instanceId, triggerBtn = null) {
        const parsedId = Number.parseInt(String(instanceId), 10);
        if (triggerBtn) {
            triggerBtn.classList?.add("disabled");
            triggerBtn.setAttribute?.("aria-busy", "true");
        }

        try {
            const endpoint = typeof globalThis.AmmonlyUtils?.prefixPath === "function"
                ? globalThis.AmmonlyUtils.prefixPath("/api/v1/system/context/switch")
                : "/api/v1/system/context/switch";
            await globalThis.AmmonlyApiClient.post(endpoint, {
                instance_id: Number.isNaN(parsedId) ? 0 : parsedId,
            });
            handleContextRedirect();
        } catch (err) {
            console.error("Error switching instance context:", err);
            resetTriggerButton(triggerBtn);
        }
    }

    /**
     * Switches the Panel active managed tier in session via `POST /api/v1/system/tier-context/switch`.
     *
     * @param {string} tier Target tier slug (`panel`, `helpdesk`, `crm`, `shop`, ...).
     * @param {HTMLSelectElement|HTMLElement|null} [triggerEl=null] Optional trigger select/button.
     * @returns {Promise<void>}
     */
    async function switchAdminTierContext(tier, triggerEl = null) {
        const cleanTier = String(tier || "").trim().toLowerCase();
        if (cleanTier === "") {
            return;
        }
        const previousTier = String(document.body?.dataset?.managedTier || "panel");
        if (triggerEl) {
            triggerEl.setAttribute?.("aria-busy", "true");
            if ("disabled" in triggerEl) {
                triggerEl.disabled = true;
            }
        }

        try {
            const currentPath = globalThis.location?.pathname || "/dashboard";
            const payload = await globalThis.AmmonlyApiClient.post("/api/v1/system/tier-context/switch", {
                tier: cleanTier,
                currentPath,
            });
            const redirectUrl = payload?.data?.redirect_url || currentPath;
            if (typeof globalThis.AmmonlySafeRedirector?.safeRedirect === "function") {
                globalThis.AmmonlySafeRedirector.safeRedirect(redirectUrl, "/dashboard");
                return;
            }
            globalThis.location.reload();
        } catch (err) {
            if (triggerEl && "value" in triggerEl) {
                triggerEl.value = previousTier;
            }
            resetTriggerButton(triggerEl);
            globalThis.AmmonlyUtils?.showToast?.("danger", err?.message || "Failed to switch active tier.");
        }
    }

    function formatTierToastMessage(key, params) {
        const fallback = TIER_TOAST_FALLBACKS[key] || key;
        if (typeof globalThis.AmmonlyUtils?.t === "function") {
            return globalThis.AmmonlyUtils.t(key, fallback, params || null);
        }
        let msg = fallback;
        for (const [k, v] of Object.entries(params || {})) {
            msg = msg.replaceAll(`{${k}}`, String(v ?? ""));
        }
        return msg;
    }

    /**
     * Reads one-shot `data-tier-toast` JSON emitted by `admin_main.twig` and shows a bottom-right toast.
     */
    function consumePendingTierToast() {
        const raw = document.body?.dataset?.tierToast;
        if (!raw || typeof raw !== "string") {
            return;
        }
        delete document.body.dataset.tierToast;
        document.body.removeAttribute?.("data-tier-toast");
        try {
            const toast = JSON.parse(raw);
            if (!toast || typeof toast !== "object" || typeof toast.key !== "string" || toast.key === "") {
                return;
            }
            const type = typeof toast.type === "string" && toast.type !== "" ? toast.type : "info";
            const params = toast.params && typeof toast.params === "object" ? toast.params : {};
            const message = formatTierToastMessage(toast.key, params);
            globalThis.AmmonlyUtils?.showToast?.(type, message);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function initSidebarTierSwitcher() {
        const tierSelect = document.getElementById("sidebar-tier-switcher");
        if (tierSelect && tierSelect.dataset.tierSwitcherBound !== "1") {
            tierSelect.dataset.tierSwitcherBound = "1";
            tierSelect.addEventListener("change", () => {
                if (tierSelect.value) {
                    switchAdminTierContext(tierSelect.value, tierSelect);
                }
            });
        }
    }

    function initContextSwitcher() {
        const searchInput = document.getElementById("contextSearchInput");
        const contextList = document.getElementById("contextModalList");

        if (searchInput && contextList) {
            searchInput.addEventListener("input", () => {
                const term = searchInput.value.toLowerCase().trim();
                const items = contextList.querySelectorAll(".context-option-item");
                items.forEach((item) => {
                    const text = (item.textContent || "").toLowerCase();
                    item.style.display = text.includes(term) ? "" : "none";
                });
            });
        }

        document.addEventListener("click", (event) => {
            const instanceBtn = event.target?.closest?.("[data-switch-instance]");
            if (instanceBtn) {
                event.preventDefault();
                if (instanceBtn.dataset.switchInstance !== undefined) {
                    switchInstanceContext(instanceBtn.dataset.switchInstance, instanceBtn);
                }
                return;
            }
            const tierBtn = event.target?.closest?.("#sidebar-tier-switcher [data-tier-target], [data-switch-tier]");
            if (tierBtn) {
                event.preventDefault();
                const target = tierBtn.dataset.tierTarget || tierBtn.dataset.switchTier || "";
                if (target !== "") {
                    switchAdminTierContext(target, tierBtn);
                }
            }
        });

        initSidebarTierSwitcher();
        consumePendingTierToast();
    }

    globalThis.switchInstanceContext = switchInstanceContext;
    globalThis.switchAdminTierContext = switchAdminTierContext;
    globalThis.consumePendingTierToast = consumePendingTierToast;

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initContextSwitcher);
    } else {
        initContextSwitcher();
    }
})();
