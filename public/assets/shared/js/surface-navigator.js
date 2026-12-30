/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** @file public/assets/shared/js/surface-navigator.js — Central View-Transition & Surface Navigator (ADR-0040). */
(function (root) {
    const STACK_KEY = "ammonly_nav_context_stack_v1", MAX_STACK_DEPTH = 12;
    const HDR_REQ = "X-Ammonly-Surface", HDR_RES = "X-Ammonly-Surface-Rendered", HDR_ASSETS = "X-Ammonly-Assets";
    const HDR_TITLE = "X-Ammonly-Title", HDR_MENU_ID = "X-Ammonly-Menu-Id", HDR_RETURN = "X-Ammonly-Return-Url";

    let activeAbortController = null, lastDrawerTriggerEl = null;

    function isSafeInternalUrl(candidate) {
        if (typeof candidate !== "string") return false;
        const t = candidate.trim();
        if (t === "" || !t.startsWith("/") || t.startsWith("//") || t.includes("\\")) return false;
        return !/[\x00-\x1f\x7f]/.test(t);
    }

    function normalizeInternalUrl(candidate, fallback = "/") {
        if (!candidate || typeof candidate !== "string") return fallback;
        try {
            const baseOrigin = root.location?.origin || "http://localhost";
            const parsed = new URL(candidate, baseOrigin);
            if (parsed.origin !== baseOrigin) return fallback;
            const pathWithQuery = parsed.pathname + parsed.search + parsed.hash;
            return isSafeInternalUrl(pathWithQuery) ? pathWithQuery : fallback;
        } catch {
            return isSafeInternalUrl(candidate) ? candidate.trim() : fallback;
        }
    }

    function currentRelativeUrl() {
        return normalizeInternalUrl((root.location?.pathname || "/") + (root.location?.search || ""), "/");
    }

    function readContextStack() {
        try {
            const parsed = JSON.parse(root.sessionStorage?.getItem(STACK_KEY) || "[]");
            return Array.isArray(parsed) ? parsed : [];
        } catch { return []; }
    }

    function writeContextStack(stack) {
        try {
            root.sessionStorage?.setItem(STACK_KEY, JSON.stringify(stack.slice(-MAX_STACK_DEPTH)));
        } catch (err) { root.AmmonlyDebug?.(err); }
    }

    function pushReturnContext(entry) {
        if (!entry || !isSafeInternalUrl(entry.url)) return;
        const stack = readContextStack().filter((item) => item && item.url !== entry.url);
        stack.push({
            url: entry.url, module: String(entry.module || ""), scrollY: Number(entry.scrollY || 0), ts: Date.now(),
        });
        writeContextStack(stack);
    }

    function peekReturnContext(moduleName = "") {
        const stack = readContextStack();
        for (let i = stack.length - 1; moduleName && i >= 0; i--) {
            if (stack[i]?.module === moduleName && isSafeInternalUrl(stack[i].url)) return stack[i];
        }
        const top = stack.at(-1);
        return top && isSafeInternalUrl(top.url) ? top : null;
    }

    function popReturnContext() {
        const stack = readContextStack();
        const popped = stack.pop();
        writeContextStack(stack);
        return popped && isSafeInternalUrl(popped.url) ? popped : null;
    }

    function shouldAnimateTransition() {
        const doc = root.document;
        if (!doc || typeof doc.startViewTransition !== "function" || doc.documentElement?.dataset?.theme === "wcag") {
            return false;
        }
        return !(typeof root.matchMedia === "function" && root.matchMedia("(prefers-reduced-motion: reduce)").matches);
    }

    async function hasUnsavedDirtyForm(scopeEl) {
        const dirtyForm = (scopeEl || root.document)?.querySelector?.('form[data-amm-dirty="1"]');
        if (!dirtyForm) return false;
        const msg = (root.AmmonlyUtils?.t || ((s) => s))("You have unsaved changes. Discard changes and continue?");
        let confirmed = true;
        if (typeof root.AmmonlyModal?.confirm === "function") {
            confirmed = await root.AmmonlyModal.confirm(msg);
        } else if (typeof root["confirm"] === "function") {
            confirmed = Boolean(root["confirm"](msg));
        }
        if (!confirmed) return true;
        dirtyForm.dataset.ammDirty = "0";
        return false;
    }

    function findHeadAsset(doc, tagName, attrName, expectedPath) {
        const cleanExpected = expectedPath.split("?")[0];
        const nodes = doc.querySelectorAll ? doc.querySelectorAll(`${tagName}[${attrName}]`) : [];
        for (const node of nodes) {
            const val = node.getAttribute(attrName) || "";
            if (val === expectedPath || val.split("?")[0] === cleanExpected) return true;
        }
        return false;
    }

    function loadExternalScript(doc, safeSrc) {
        return new Promise((resolve) => {
            const scriptEl = root.AmmonlyDom.el("script", { src: safeSrc });
            scriptEl.async = false;
            const cspNonce = doc.querySelector?.("script[nonce]")?.getAttribute("nonce");
            if (cspNonce) scriptEl.setAttribute("nonce", cspNonce);
            let settled = false;
            const finish = () => {
                if (!settled) { settled = true; resolve(); }
            };
            scriptEl.addEventListener?.("load", finish);
            scriptEl.addEventListener?.("error", finish);
            doc.head.appendChild(scriptEl);
            if (!scriptEl.addEventListener || doc.readyState === "test") finish();
        });
    }

    async function synchronizeHeadAssets(rawAssetsHeader) {
        const doc = root.document;
        if (!doc?.head || !rawAssetsHeader) return;
        let manifest = null;
        try {
            manifest = typeof rawAssetsHeader === "string" ? JSON.parse(rawAssetsHeader) : rawAssetsHeader;
        } catch { return; }
        for (const href of Array.isArray(manifest?.css) ? manifest.css : []) {
            const safeHref = normalizeInternalUrl(href, "");
            if (safeHref && !findHeadAsset(doc, "link", "href", safeHref)) {
                doc.head.appendChild(root.AmmonlyDom.el("link", { rel: "stylesheet", href: safeHref }));
            }
        }
        const pendingJs = [];
        for (const src of Array.isArray(manifest?.js) ? manifest.js : []) {
            const safeSrc = normalizeInternalUrl(src, "");
            if (safeSrc && !findHeadAsset(doc, "script", "src", safeSrc)) {
                pendingJs.push(loadExternalScript(doc, safeSrc));
            }
        }
        if (pendingJs.length > 0) await Promise.all(pendingJs);
    }

    function syncSidebarMenuHighlight(doc, menuIdRaw) {
        const menuId = Number(menuIdRaw || 0);
        if (menuId <= 0 || typeof doc.querySelectorAll !== "function") return;
        for (const el of doc.querySelectorAll("[data-menu-item-id]")) {
            if (el.tagName === "SECTION") continue;
            const match = Number(el.getAttribute("data-menu-item-id") || 0) === menuId;
            el.classList?.toggle("active", match);
            if (match) el.setAttribute("aria-current", "page");
            else el.removeAttribute("aria-current");
        }
    }

    function applyPostSwapMetadata(doc, outlet, payload, options) {
        if (payload.title) {
            try {
                const decoded = decodeURIComponent(payload.title).trim();
                if (decoded !== "") doc.title = decoded;
            } catch (err) {
                root.AmmonlyDebug?.(err);
            }
        }
        syncSidebarMenuHighlight(doc, payload.menuId);
        if (options.pushHistory !== false && root.history?.pushState) {
            root.history.pushState({ ammSurface: "workspace", url: payload.finalUrl }, "", payload.finalUrl);
        }
        if (typeof options.restoreScrollY === "number" && typeof root.scrollTo === "function") {
            root.scrollTo(0, options.restoreScrollY);
            return;
        }
        const mainEl = doc.getElementById?.("main-content") || outlet;
        if (typeof mainEl?.focus === "function") {
            mainEl.setAttribute?.("tabindex", "-1");
            mainEl.focus({ preventScroll: false });
        }
    }

    function ensureDrawerElement() {
        const doc = root.document;
        if (!doc) return null;
        const existing = doc.getElementById("global-record-surface-drawer");
        if (existing) return existing;
        const host = doc.getElementById("global-record-surface-drawer-container") || doc.body;
        if (!host) return null;
        const drawer = root.AmmonlyDom.el("div", {
            id: "global-record-surface-drawer", className: "offcanvas offcanvas-end offcanvas-lg shadow-lg",
            tabindex: "-1", role: "dialog", "aria-labelledby": "global-record-surface-drawer-title",
        });
        host.appendChild(drawer);
        return drawer;
    }
    function closeSurfaceDrawer() {
        const drawer = root.document?.getElementById?.("global-record-surface-drawer");
        if (!drawer) return;
        root.bootstrap?.Offcanvas?.getInstance?.(drawer)?.hide?.();
        drawer.classList?.remove("show");
        drawer.removeAttribute?.("aria-modal");
        if (lastDrawerTriggerEl && typeof lastDrawerTriggerEl.focus === "function") {
            lastDrawerTriggerEl.focus();
            lastDrawerTriggerEl = null;
        }
    }

    async function fetchSurfacePayload(safeUrl, surfaceMode, returnUrl) {
        if (activeAbortController) activeAbortController.abort();
        activeAbortController = typeof AbortController === "function" ? new AbortController() : null;
        if (!root.AmmonlyApiClient?.raw) return null;
        const headers = { [HDR_REQ]: surfaceMode };
        if (returnUrl && isSafeInternalUrl(returnUrl)) headers[HDR_RETURN] = returnUrl;
        const res = await root.AmmonlyApiClient.raw(safeUrl, {
            method: "GET", headers, signal: activeAbortController?.signal,
        });
        if (!res?.ok || (res.headers?.get?.(HDR_RES) || "") !== surfaceMode) return null;
        return {
            html: await res.text(), assets: res.headers?.get?.(HDR_ASSETS) || "",
            title: res.headers?.get?.(HDR_TITLE) || "", menuId: res.headers?.get?.(HDR_MENU_ID) || "",
            finalUrl: res.url ? normalizeInternalUrl(res.url, safeUrl) : safeUrl,
        };
    }

    async function applyWorkspacePayload(doc, outlet, safeUrl, payload, options) {
        await synchronizeHeadAssets(payload.assets);
        const runSwap = () => {
            closeSurfaceDrawer();
            if (!root.AmmonlyDom.swapServerFragment(outlet, payload.html)) {
                root.AmmonlySafeRedirector?.safeRedirect(safeUrl, "/");
                return;
            }
            applyPostSwapMetadata(doc, outlet, payload, options);
            doc.dispatchEvent?.(new CustomEvent("amm:surfaceSwapped", {
                detail: { surface: "workspace", url: payload.finalUrl },
            }));
        };
        if (!shouldAnimateTransition()) {
            runSwap();
            return true;
        }
        const vt = doc.startViewTransition(runSwap);
        await (vt?.updateCallbackDone || vt?.finished);
        return true;
    }

    function setSurfaceBusy(doc, outlet, busy) {
        if (doc?.documentElement?.dataset) {
            if (busy) doc.documentElement.dataset.ammSurfaceBusy = "1";
            else delete doc.documentElement.dataset.ammSurfaceBusy;
        }
        outlet?.setAttribute?.("aria-busy", busy ? "true" : "false");
    }

    async function navigateWorkspace(targetUrl, options = {}) {
        const doc = root.document, safeUrl = normalizeInternalUrl(targetUrl, "");
        if (!safeUrl) return false;
        const outlet = doc?.getElementById?.("ammonly-workspace-outlet");
        if (!outlet) { root.AmmonlySafeRedirector?.safeRedirect(safeUrl, "/"); return false; }
        if (options.skipDirtyCheck !== true && (await hasUnsavedDirtyForm(outlet))) return false;
        const curUrl = currentRelativeUrl();
        if (options.recordReturnContext === true) {
            pushReturnContext({ url: curUrl, module: options.sourceModule || "", scrollY: Number(root.scrollY || 0) });
        }
        setSurfaceBusy(doc, outlet, true);
        try {
            const payload = await fetchSurfacePayload(safeUrl, "workspace", options.returnUrl || curUrl);
            if (!payload) { root.AmmonlySafeRedirector?.safeRedirect(safeUrl, "/"); return false; }
            return await applyWorkspacePayload(doc, outlet, safeUrl, payload, options);
        } catch (err) {
            if (err?.name !== "AbortError") root.AmmonlySafeRedirector?.safeRedirect(safeUrl, "/");
            return false;
        } finally { setSurfaceBusy(doc, outlet, false); }
    }
    async function openDrawer(targetUrl, options = {}) {
        const safeUrl = normalizeInternalUrl(targetUrl, "");
        if (!safeUrl) return false;
        const drawer = ensureDrawerElement();
        if (!drawer) return navigateWorkspace(safeUrl, options);
        const shouldGuardDrawer = options.skipDirtyCheck !== true && drawer.classList?.contains("show");
        if (shouldGuardDrawer && (await hasUnsavedDirtyForm(drawer))) {
            return false;
        }
        if (options.triggerEl) lastDrawerTriggerEl = options.triggerEl;
        setSurfaceBusy(root.document, drawer, true);
        try {
            const payload = await fetchSurfacePayload(safeUrl, "drawer", currentRelativeUrl());
            if (!payload) return navigateWorkspace(safeUrl, options);
            await synchronizeHeadAssets(payload.assets);
            if (!root.AmmonlyDom.swapServerFragment(drawer, payload.html)) return navigateWorkspace(safeUrl, options);
            drawer.dataset.ammCurrentUrl = payload.finalUrl;
            const bsOffcanvas = root.bootstrap?.Offcanvas;
            if (bsOffcanvas) bsOffcanvas.getOrCreateInstance(drawer).show();
            else { drawer.classList?.add("show"); drawer.setAttribute?.("aria-modal", "true"); }
            root.document?.dispatchEvent?.(new CustomEvent("amm:surfaceSwapped", {
                detail: { surface: "drawer", url: payload.finalUrl },
            }));
            return true;
        } catch (err) {
            return err?.name === "AbortError" ? false : navigateWorkspace(safeUrl, options);
        } finally { setSurfaceBusy(root.document, drawer, false); }
    }

    function promoteDrawerToWorkspace() {
        const drawer = root.document?.getElementById?.("global-record-surface-drawer");
        const promoteLink = drawer?.querySelector?.("[data-amm-promote='workspace']");
        const targetUrl = promoteLink?.getAttribute("href") || drawer?.dataset?.ammCurrentUrl || "";
        return targetUrl ? navigateWorkspace(targetUrl, { recordReturnContext: true }) : Promise.resolve(false);
    }

    function handleBackTrigger(event, backTrigger) {
        const explicitHref = backTrigger.getAttribute("href") || "";
        const hasExplicitReturn = (root.location?.search || "").includes("return_url=");
        const stacked = hasExplicitReturn ? null : popReturnContext();
        const resolvedBack = stacked ? stacked.url : explicitHref;
        if (resolvedBack && isSafeInternalUrl(resolvedBack)) {
            event.preventDefault();
            navigateWorkspace(resolvedBack, { restoreScrollY: stacked ? stacked.scrollY : undefined });
        }
    }

    function handleNavTrigger(event, navTrigger) {
        if (navTrigger.getAttribute("target") === "_blank") return;
        const surface = (navTrigger.getAttribute("data-amm-nav") || "").toLowerCase();
        const href = navTrigger.getAttribute("href") || navTrigger.getAttribute("data-amm-href") || "";
        if (!href || (surface !== "workspace" && surface !== "drawer")) return;
        if (surface === "workspace" && !root.document?.getElementById?.("ammonly-workspace-outlet")) return;
        event.preventDefault();
        if (surface === "drawer") {
            openDrawer(href, { triggerEl: navTrigger });
            return;
        }
        const action = navTrigger.getAttribute("data-amm-action") || "";
        navigateWorkspace(href, {
            recordReturnContext: action === "detail" || action === "edit" || action === "create",
            sourceModule: navTrigger.getAttribute("data-amm-module") || "",
            returnUrl: navTrigger.getAttribute("data-amm-return-url") || "",
        });
    }

    function isPlainPrimaryClick(event) {
        const hasModifier = Boolean(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey);
        return !event.defaultPrevented && (event.button === undefined || event.button === 0) && !hasModifier;
    }

    function handleDocumentClick(event) {
        if (!isPlainPrimaryClick(event)) return;
        const promoteBtn = event.target?.closest?.("[data-amm-promote='workspace']");
        if (promoteBtn) {
            event.preventDefault();
            const href = promoteBtn.getAttribute("href") || promoteBtn.dataset?.ammHref || "";
            if (href) navigateWorkspace(href, { recordReturnContext: true });
            else promoteDrawerToWorkspace();
            return;
        }
        const backTrigger = event.target?.closest?.("[data-amm-back]");
        if (backTrigger) { handleBackTrigger(event, backTrigger); return; }
        const navTrigger = event.target?.closest?.("[data-amm-nav]");
        if (navTrigger) handleNavTrigger(event, navTrigger);
    }
    function init() {
        const doc = root.document;
        if (!doc || typeof doc.addEventListener !== "function") return;
        const markDirty = (flag) => (ev) => {
            const form = ev.target?.closest?.("form[data-amm-dirty-guard='1']");
            if (form) form.dataset.ammDirty = flag;
        };
        const refreshCurrentOutlet = () => {
            if (doc.getElementById("ammonly-workspace-outlet")) {
                navigateWorkspace(currentRelativeUrl(), { pushHistory: false, skipDirtyCheck: true });
            }
        };
        doc.addEventListener("click", handleDocumentClick);
        doc.addEventListener("input", markDirty("1"));
        doc.addEventListener("submit", markDirty("0"));
        root.addEventListener?.("popstate", refreshCurrentOutlet);
        doc.addEventListener("amm:recordMutated", () => { closeSurfaceDrawer(); refreshCurrentOutlet(); });
    }
    init();
    root.AmmonlySurfaceNavigator = Object.freeze({
        isSafeInternalUrl, normalizeInternalUrl, pushReturnContext, peekReturnContext, popReturnContext,
        synchronizeHeadAssets, navigateWorkspace, openDrawer, closeSurfaceDrawer, promoteDrawerToWorkspace,
    });
})(globalThis);
