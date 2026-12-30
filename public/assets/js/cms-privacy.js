/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file cms-privacy.js
 * @description Role-isolated Guest & Customer GDPR Privacy, Cookie Consent, Preferences & Data Clearing Controller.
 * @module Shop/Privacy
 */

(() => {
    const CHAT_PREFIX = "ammonly_chat_token_";
    const CLEARABLE_SCOPES = new Set(["cart", "preferences", "consent", "all_optional"]);

    function t(key, fallback) {
        const resolver = globalThis.AmmonlyUtils?.t || globalThis.t;
        const resolved = typeof resolver === "function" ? resolver(key) : "";
        return typeof resolved === "string" && resolved !== "" && resolved !== key ? resolved : fallback;
    }

    function readCsrfToken() {
        const shared = globalThis.AmmonlyUtils?.getCsrfToken?.();
        if (typeof shared === "string" && shared.trim() !== "") { return shared.trim(); }
        const meta = (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "");
        if (typeof meta === "string" && meta.trim() !== "") { return meta.trim(); }
        const hxRaw = document.body?.getAttribute("hx-headers") || "";
        if (!hxRaw.startsWith("{")) { return ""; }
        try {
            const parsed = JSON.parse(hxRaw);
            return typeof parsed?.["X-CSRF-Token"] === "string" ? parsed["X-CSRF-Token"] : "";
        } catch (err) {
            globalThis.console?.warn?.("Unable to parse hx-headers JSON", err);
            return "";
        }
    }

    function resolveStoreBase() {
        const b = globalThis.AmmonlyUtils?.resolveBasePath?.();
        return (typeof b === "string" && b !== "") ? b : (document?.body?.dataset?.basePath ?? "/cms");
    }
    function navigateSameOrigin(rawUrl, fallback = resolveStoreBase() || "/") {
        const candidate = typeof rawUrl === "string" ? rawUrl.trim() : "";
        const isSafe = /^\/(?!\/)[\w\-.~/?=&%#]*$/.test(candidate);
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(isSafe ? candidate : fallback, fallback);
    }

    function getEndpoints() {
        const ds = document.body?.dataset || {};
        return {
            actorType: ds.shopActorType || "guest", pageUrl: ds.shopPrivacyPage || "",
            modalUrl: ds.shopPrivacyModal || "", consentUrl: ds.shopPrivacyConsent || "",
            preferencesUrl: ds.shopPrivacyPreferences || "", clearUrl: ds.shopPrivacyClear || "",
        };
    }

    function maskToken(value) {
        const str = String(value || "").trim();
        if (str === "") { return ""; }
        return str.length <= 6 ? "******" : `${str.slice(0, 4)}...${str.slice(-4)}`;
    }

    function showStatus(message, kind = "success") {
        const cls = kind === "error" ? "alert-danger" : "alert-success";
        document.querySelectorAll("[data-shop-privacy-status]").forEach((box) => {
            box.textContent = message;
            box.className = `alert ${cls} small rounded-3 py-2 px-3 mb-3`;
            box.hidden = false;
        });
    }

    function getActiveDomThemeMode() {
        const htmlDark = document.documentElement?.dataset?.bsTheme === "dark";
        const bodyDark = Boolean(document.body?.classList?.contains?.("shop-body-dark"));
        return htmlDark || bodyDark ? "dark" : "light";
    }

    function applyThemeDom(themeMode) {
        const cleanMode = themeMode === "light" ? "light" : "dark";
        if (document.body) {
            document.body.classList.toggle("shop-body-light", cleanMode === "light");
            document.body.classList.toggle("shop-body-dark", cleanMode === "dark");
        }
        if (document.documentElement?.dataset) { document.documentElement.dataset.bsTheme = cleanMode; }
        document.querySelectorAll("[data-shop-theme-toggle]").forEach((btn) => {
            btn.setAttribute("aria-pressed", cleanMode === "dark" ? "true" : "false");
            const icon = btn.querySelector("i");
            if (icon) { icon.className = cleanMode === "light" ? "bi bi-moon-stars" : "bi bi-sun"; }
        });
    }

    function syncCheckboxes(consent) {
        if (!consent || typeof consent !== "object") { return; }
        for (const key of ["functional", "analytics", "marketing"]) {
            const checked = Boolean(consent[key]);
            const cap = key[0].toUpperCase() + key.slice(1);
            document.querySelectorAll(`#cookieOpt${cap}, [data-consent-toggle="${key}"]`).forEach((el) => {
                if ("checked" in el) { el.checked = checked; }
            });
        }
    }

    function setTextAll(selector, value) {
        document.querySelectorAll(selector).forEach((el) => { el.textContent = value; });
    }

    function syncCartUi(cart) {
        if (cart.items_count !== undefined) {
            const label = String(Math.max(0, Number(cart.items_count) || 0));
            ["cart-counter-badge", "cart-counter-badge-mobile", "header-cart-badge"].forEach((id) => {
                const el = document.getElementById(id);
                if (el) { el.textContent = label; }
            });
            setTextAll("[data-shop-privacy-cart-count]", label);
        }
        const ccy = String(cart.currency || "").trim();
        const ccySuffix = ccy ? " " + ccy : "";
        const cartTotal = `${Number(cart.total_gross || 0).toFixed(2)}${ccySuffix}`;
        const cartToken = cart.token_masked ? String(cart.token_masked) : t("privacy_none", "None");
        setTextAll("[data-shop-privacy-cart-total]", cartTotal);
        setTextAll("[data-shop-privacy-cart-token]", cartToken);
    }

    function syncPreferenceTexts(prefs, consent, applyTheme = false) {
        if (applyTheme && prefs.theme_mode) { applyThemeDom(prefs.theme_mode); }
        const persistText = prefs.persisted_in_cookies
            ? t("privacy_storage_session_cookie", "Server session + preference cookies")
            : t("privacy_storage_session_only", "Server session only");
        const activeThemeLabel = applyTheme
            ? String(prefs.theme_mode || getActiveDomThemeMode())
            : getActiveDomThemeMode();
        const localeLabel = String(prefs.locale || document.documentElement?.lang || "").toUpperCase();
        [
            ["[data-shop-privacy-cookie-mode]", String(consent.mode || "essential")],
            ["[data-shop-privacy-pref-persistence]", persistText],
            ["[data-shop-privacy-pref-locale]", localeLabel],
            ["[data-shop-privacy-pref-theme]", activeThemeLabel],
            ["[data-shop-privacy-pref-ui]", String(prefs.ui_theme || "tabler")],
        ].forEach(([sel, val]) => setTextAll(sel, val));
    }

    function syncNewsletterUi(nl) {
        if (!nl || typeof nl !== "object") { return; }
        setTextAll("[data-shop-newsletter-status]", String(nl.status || "unsubscribed"));
        const active = new Set(Array.isArray(nl.active_categories) ? nl.active_categories : []);
        document.querySelectorAll("[data-newsletter-cat]").forEach((el) => {
            if ("checked" in el) { el.checked = active.has(el.dataset.newsletterCat || ""); }
        });
    }

    function syncFromSnapshot(privacy, options = {}) {
        if (!privacy || typeof privacy !== "object") { return; }
        const consent = privacy.consent || {};
        if (document.body?.dataset) { document.body.dataset.shopConsentDecided = consent.decided ? "1" : "0"; }
        const banner = document.getElementById("shopCookieBanner");
        if (banner && consent.decided) { banner.hidden = true; }
        syncCheckboxes(consent);
        syncCartUi(privacy.clearable_data?.cart || {});
        syncPreferenceTexts(privacy.preferences || {}, consent, Boolean(options?.applyTheme));
        syncNewsletterUi(privacy.newsletter);
        if (typeof CustomEvent === "function") {
            document.dispatchEvent?.(new CustomEvent("ammonly:privacy-consent-updated", { detail: consent }));
        }
    }

    async function postJson(url, payload) {
        if (!url || typeof globalThis.fetch !== "function") {
            return { ok: false, error: "Request endpoint unavailable." };
        }
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: "POST", credentials: "same-origin", body: JSON.stringify(payload),
            headers: {
                "Content-Type": "application/json", Accept: "application/json",
                "X-CSRF-Token": readCsrfToken(),
            },
        });
        let data = {};
        try { data = await res.json(); } catch (err) {
            data = { ok: false, error: `HTTP ${res.status}` };
            globalThis.console?.warn?.("Non-JSON response from privacy endpoint", err);
        }
        const base = resolveStoreBase();
        if (res.status === 401 && data?.login_url) navigateSameOrigin(data.login_url, `${base}/login`);
        else if (res.status === 403 && data?.redirect_url) {
            navigateSameOrigin(data.redirect_url, `${base}/account/privacy`);
        }
        return data;
    }

    function listChatTokenEntries() {
        const storage = globalThis.localStorage;
        if (!storage || typeof storage.length !== "number" || typeof storage.key !== "function") return [];
        const entries = [];
        for (let i = 0; i < storage.length; i += 1) {
            const key = storage.key(i);
            if (typeof key === "string" && key.startsWith(CHAT_PREFIX)) {
                entries.push({ key, masked: maskToken(storage.getItem(key) || "") });
            }
        }
        return entries;
    }

    function clearChatTokens(specificKey = "") {
        const storage = globalThis.localStorage;
        if (!storage || typeof storage.removeItem !== "function") return 0;
        if (specificKey !== "") {
            if (!specificKey.startsWith(CHAT_PREFIX)) return 0;
            storage.removeItem(specificKey);
            return 1;
        }
        const keys = listChatTokenEntries().map((item) => item.key);
        keys.forEach((k) => storage.removeItem(k));
        return keys.length;
    }

    function renderChatTokens() {
        const containers = document.querySelectorAll("[data-shop-privacy-storage-list]");
        if (containers.length === 0) return;
        const entries = listChatTokenEntries();
        containers.forEach((container) => {
            while (container.firstChild) container.firstChild.remove();
            if (entries.length === 0) {
                const empty = document.createElement("span");
                empty.className = "small shop-text-muted";
                empty.textContent = t("privacy_chat_tokens_empty", "No browser chat tokens stored.");
                container.appendChild(empty);
                return;
            }
            entries.forEach((entry) => {
                const row = document.createElement("div");
                row.className = "d-flex align-items-center justify-content-between gap-2 py-1 border-bottom";
                const info = document.createElement("code");
                info.className = "extra-small shop-text-body";
                info.textContent = `${entry.key}: ${entry.masked}`;
                const btn = document.createElement("button");
                btn.type = "button";
                btn.className = "btn btn-sm btn-outline-danger rounded-pill px-2 py-0";
                btn.dataset.shopClearStorageKey = entry.key;
                btn.textContent = t("privacy_clear_item_btn", "Clear");
                row.appendChild(info);
                row.appendChild(btn);
                container.appendChild(row);
            });
        });
    }

    function loadModalContent(explicitUrl = "") {
        const targetUrl = explicitUrl || getEndpoints().modalUrl;
        if (targetUrl && document.getElementById("shopPrivacyModalBody")) {
            globalThis.htmx?.ajax?.("GET", targetUrl, { target: "#shopPrivacyModalBody", swap: "innerHTML" });
        }
    }

    async function submitAndSync(endpoint, payload, okKey, okFallback, opts = {}) {
        const cfg = typeof opts === "function" ? { onOk: opts } : (opts || {});
        const data = await postJson(endpoint, payload);
        if (data?.ok) {
            cfg.onOk?.(data);
            syncFromSnapshot(data.privacy, { applyTheme: Boolean(cfg.applyTheme) });
            showStatus(t(okKey, okFallback), "success");
        } else {
            const fallback = t("privacy_save_error", "Unable to save privacy settings.");
            showStatus(globalThis.AmmonlyApiClient.extractError(data, fallback), "error");
        }
        return data;
    }

    async function handleConsentSubmit(form) {
        const endpoint = form.dataset?.endpoint || getEndpoints().consentUrl;
        const readToggle = (k, id) => Boolean(form.querySelector(`[data-consent-toggle="${k}"], #${id}`)?.checked);
        await submitAndSync(endpoint, {
            preset: "custom",
            functional: readToggle("functional", "cookieOptFunctional"),
            analytics: readToggle("analytics", "cookieOptAnalytics"),
            marketing: readToggle("marketing", "cookieOptMarketing"),
        }, "privacy_consent_saved", "Cookie consent preferences have been updated.");
    }

    async function handlePreferencesSubmit(form) {
        const endpoint = form.dataset?.endpoint || getEndpoints().preferencesUrl;
        const prevLocale = (document.documentElement?.lang || "").toLowerCase();
        const nextLocale = String(form.querySelector('[name="locale"]')?.value || "").trim().toLowerCase();
        const payload = {
            locale: nextLocale,
            theme_mode: String(form.querySelector('[name="theme_mode"]')?.value || getActiveDomThemeMode()).trim(),
            ui_theme: String(form.querySelector('[name="ui_theme"]')?.value || "tabler").trim(),
        };
        await submitAndSync(endpoint, payload, "privacy_prefs_saved", "Storefront preferences updated in your session.",
            {
                applyTheme: true,
                onOk: () => {
                    if (nextLocale !== "" && prevLocale !== "" && nextLocale !== prevLocale) {
                        globalThis.location?.reload?.();
                    }
                },
            });
    }

    async function handlePresetClick(btn) {
        const raw = String(btn.dataset.shopPrivacyPreset || "essential").trim();
        const preset = ["essential", "functional", "all"].includes(raw) ? raw : "essential";
        await submitAndSync(btn.dataset.endpoint || getEndpoints().consentUrl, { preset },
            "privacy_consent_saved", "Cookie consent preferences have been updated.");
    }

    function clearLocalAndNotify(specificKey = "", notify = true) {
        clearChatTokens(specificKey);
        renderChatTokens();
        if (notify) { showStatus(t("privacy_data_cleared", "Selected optional data has been cleared."), "success"); }
    }

    async function handleClearClick(btn) {
        const scope = String(btn.dataset.shopPrivacyClear || "").trim();
        if (!CLEARABLE_SCOPES.has(scope)) {
            showStatus(t("privacy_protected_denied", "Protected security data cannot be deleted."), "error");
            return;
        }
        await submitAndSync(btn.dataset.endpoint || getEndpoints().clearUrl, { scope },
            "privacy_data_cleared", "Selected optional data has been cleared.", {
                applyTheme: scope === "preferences" || scope === "all_optional",
                onOk: () => {
                    if (scope === "all_optional") { clearLocalAndNotify("", false); }
                },
            });
    }

    async function handleNewsletterSubmit(form, submitter) {
        const endpoint = form.dataset?.endpoint || `${resolveStoreBase()}/account/privacy/newsletter`;
        const unsubscribeAll = Boolean(submitter?.dataset?.shopNewsletterUnsubAll === "1");
        const quickSub = Boolean(submitter?.dataset?.shopNewsletterQuickSub === "1");
        const categories = unsubscribeAll
            ? []
            : Array.from(form.querySelectorAll('[name="categories[]"]:checked')).map((el) => String(el.value || ""));
        const payload = quickSub
            ? { categories, unsubscribe_all: unsubscribeAll, quick_subscribe_default: true }
            : { categories, unsubscribe_all: unsubscribeAll };
        const res = await submitAndSync(endpoint, payload,
            "privacy_newsletter_saved", "Newsletter category preferences have been updated.");
        if (res?.newsletter?.doi_sent) {
            showStatus(
                t("privacy_newsletter_doi_sent", "Check your email to confirm newly added categories within 24 hours."),
                "success"
            );
        }
    }

    function bindEvents() {
        document.addEventListener("submit", (e) => {
            if (e.target?.matches?.("[data-shop-privacy-consent-form]")) {
                e.preventDefault();
                handleConsentSubmit(e.target);
            } else if (e.target?.matches?.("[data-shop-privacy-preferences-form]")) {
                e.preventDefault();
                handlePreferencesSubmit(e.target);
            } else if (e.target?.matches?.("[data-shop-privacy-newsletter-form]")) {
                e.preventDefault();
                handleNewsletterSubmit(e.target, e.submitter || null);
            }
        });
        document.addEventListener("click", (e) => {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) { return; }
            const presetBtn = target.closest("[data-shop-privacy-preset]");
            if (presetBtn instanceof HTMLElement) { handlePresetClick(presetBtn); return; }
            const clearBtn = target.closest("[data-shop-privacy-clear]");
            if (clearBtn instanceof HTMLElement) { handleClearClick(clearBtn); return; }
            const storageKeyBtn = target.closest("[data-shop-clear-storage-key]");
            if (storageKeyBtn instanceof HTMLElement) {
                clearLocalAndNotify(storageKeyBtn.dataset.shopClearStorageKey || "");
            } else if (target.closest("[data-shop-privacy-clear-local]")) {
                clearLocalAndNotify();
            }
        });
        document.addEventListener("htmx:afterSwap", renderChatTokens);
        renderChatTokens();
    }

    globalThis.AmmonlyShopPrivacy = {
        loadModalContent, syncFromSnapshot, renderChatTokens, clearChatTokens,
        listChatTokenEntries, postJson, navigateSameOrigin, readCsrfToken,
    };
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", bindEvents);
    } else {
        bindEvents();
    }
})();
