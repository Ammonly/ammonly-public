/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/sidebar-pinned-menu.js
 * @description Manages pinned navigation items in the sidebar and lazy-hydrated configuration modal dialog.
 */

(function () {
    const STORAGE_KEY_PREFIX = "ammonly_pinned_menu_";
    const SAFE_ICON_RE = /^[a-z0-9 -]+$/i;

    /** Resolves active tier identifier dynamically via AmmonlyUtils or URL path. */
    function resolveTier() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        const fromDom = accordion?.dataset?.appTier || document.body?.dataset?.appTier;
        if (fromDom) return fromDom;
        const fromUtils = globalThis.AmmonlyUtils?.resolveActiveTierSlug?.();
        if (fromUtils) return fromUtils;
        const path = globalThis.location?.pathname || "";
        const apiMatch = /^\/api\/v1\/([a-z][a-z0-9_-]{1,31})(?:\/|$)/.exec(path);
        const seg = apiMatch ? apiMatch[1] : (path.replace(/^\/+/, "").split("/")[0]?.toLowerCase() || "");
        if (seg && globalThis.AmmonlyUtils?.isValidTierSlug?.(seg)) return seg;
        if (seg === "helpdesk" || seg === "crm") return seg;
        return "panel";
    }

    /** Resolves active storage key according to tier, scope, and optional user ID. */
    function resolveStorageKey() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        const tier = resolveTier();
        const scope = accordion?.dataset?.currentScope || "admin";
        const userId = document.body?.dataset?.userId || "";
        const userSuffix = userId ? "_" + userId : "";
        return `${STORAGE_KEY_PREFIX}${tier}_${scope}${userSuffix}`;
    }

    /** Safely reads pinned items list from localStorage. */
    function getPinnedItems() {
        try {
            const raw = globalThis.localStorage?.getItem(resolveStorageKey());
            if (raw) {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) return parsed;
            }
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
        return getDefaultPinnedItems();
    }

    /** Resolves default pinned navigation items when none are stored yet. */
    function getDefaultPinnedItems() {
        const dCb = document.querySelector(
            '.pinned-menu-checkbox[data-url$="/dashboard"], .pinned-menu-checkbox[value$="/dashboard"]'
        );
        const basePath = document.body?.dataset?.basePath || "";
        return [{
            url: dCb?.getAttribute("data-url") || (basePath ? `${basePath}/dashboard` : "/dashboard"),
            title: dCb?.getAttribute("data-title") || "Dashboard",
            icon: dCb?.getAttribute("data-icon") || "bi bi-speedometer2",
        }];
    }

    /** Syncs compact pinned items payload into a tier-scoped cookie for zero-CLS SSR rendering. */
    function syncPinnedCookie(items) {
        try {
            if (typeof document === "undefined" || !("cookie" in document)) return;
            const accordion = document.getElementById("sidebar-menu-accordion");
            const safeTier = String(resolveTier() || "panel").toLowerCase().replace(/[^a-z0-9_-]/g, "") || "panel";
            const rawScope = String(accordion?.dataset?.currentScope || "panel").toLowerCase();
            const safeScope = rawScope.replace(/[^a-z0-9_-]/g, "") || "panel";
            const compact = (Array.isArray(items) ? items : []).slice(0, 12).map((it) => ({
                u: String(it?.url ?? ""),
                t: String(it?.title ?? "").slice(0, 80),
                i: String(it?.icon ?? ""),
            }));
            const secureAttr = globalThis.location?.protocol === "https:" ? "; Secure" : "";
            document.cookie = `ammonly_pinned_${safeTier}_${safeScope}=${encodeURIComponent(JSON.stringify(compact))}`
                + `; Path=/; Max-Age=31536000; SameSite=Lax${secureAttr}`;
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
    }

    /** Persists pinned navigation items array into localStorage and SSR cookie. */
    function savePinnedItems(items) {
        try {
            globalThis.localStorage?.setItem(resolveStorageKey(), JSON.stringify(items));
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
        syncPinnedCookie(items);
    }

    /** Checks if a pinned link matches the current browser location path. */
    function isLinkActive(targetUrl, currentPath) {
        if (!targetUrl || targetUrl === "#") return false;
        if (targetUrl === currentPath) return true;
        return targetUrl !== "/" && targetUrl !== "/dashboard" && currentPath.startsWith(targetUrl + "/");
    }

    function sanitizePinnedUrl(rawUrl) {
        if (typeof rawUrl !== "string") return "#";
        const trimmed = rawUrl.trim();
        const low = trimmed.toLowerCase();
        if (!trimmed.startsWith("/") || trimmed.startsWith("//") || trimmed.startsWith("/\\")
            || low.startsWith("javascript:") || low.startsWith("vbscript:") || low.startsWith("data:")) {
            return "#";
        }
        try { return "/" + encodeURI(decodeURI(trimmed.slice(1))); } catch { return "#"; }
    }

    function sanitizeIconClass(rawIcon, fallback = "bi bi-circle") {
        return typeof rawIcon === "string" && SAFE_ICON_RE.test(rawIcon) ? rawIcon : fallback;
    }

    function setAttrs(el, attrs) {
        for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
        return el;
    }

    function buildCatalogEntryRow(entry, groupTitle) {
        const safeUrl = sanitizePinnedUrl(entry?.url);
        const safeTitle = String(entry?.title ?? "");
        const safeIcon = sanitizeIconClass(entry?.icon);
        const label = setAttrs(document.createElement("label"), {
            "data-item-url": safeUrl, "data-item-title": safeTitle,
            "data-item-icon": safeIcon, "data-item-group": groupTitle,
        });
        label.className = "list-group-item list-group-item-action d-flex align-items-center gap-3 py-2 px-3 "
            + "pinned-menu-item cursor-pointer";
        const cb = setAttrs(Object.assign(document.createElement("input"), {
            type: "checkbox", className: "form-check-input flex-shrink-0 m-0 pinned-menu-checkbox", value: safeUrl,
        }), { "data-url": safeUrl, "data-title": safeTitle, "data-icon": safeIcon, "data-group": groupTitle });
        const iconWrap = Object.assign(document.createElement("span"), {
            className: "nav-link-icon d-inline-flex align-items-center justify-content-center flex-shrink-0",
        });
        iconWrap.appendChild(setAttrs(Object.assign(document.createElement("i"), {
            className: `${safeIcon} fs-4 text-secondary`,
        }), { "aria-hidden": "true" }));
        const titleEl = Object.assign(document.createElement("span"), {
            className: "flex-grow-1 text-truncate fw-medium pinned-menu-item-label", textContent: safeTitle,
        });
        const badgeEl = Object.assign(document.createElement("span"), {
            className: "badge bg-secondary-lt text-secondary fs-8 flex-shrink-0", textContent: safeUrl,
        });
        label.append(cb, iconWrap, titleEl, badgeEl);
        return label;
    }

    function hydratePinnedCatalogIfNeeded() {
        const listEl = document.getElementById("pinned-menu-available-items");
        if (!listEl || listEl.getAttribute("data-catalog-hydrated") === "1") return;
        const rawCatalog = listEl.getAttribute("data-pinned-catalog");
        if (!rawCatalog) return;
        listEl.setAttribute("data-catalog-hydrated", "1");
        try {
            const groups = JSON.parse(rawCatalog);
            if (!Array.isArray(groups)) return;
            for (const grp of groups) {
                const entries = Array.isArray(grp?.items) ? grp.items : [];
                if (entries.length === 0) continue;
                const grpTitle = String(grp?.group ?? "");
                const grpWrap = document.createElement("div");
                grpWrap.className = "pinned-menu-group mb-3";
                grpWrap.setAttribute("data-group-name", grpTitle);

                const hdr = document.createElement("div");
                hdr.className = "text-uppercase text-secondary fw-bold fs-7 mb-2 pinned-menu-group-header";
                const hdrIcon = document.createElement("i");
                hdrIcon.className = `${sanitizeIconClass(grp?.icon, "bi bi-folder")} me-1`;
                hdrIcon.setAttribute("aria-hidden", "true");
                hdr.appendChild(hdrIcon);
                hdr.appendChild(document.createTextNode(grpTitle));

                const listGroup = document.createElement("div");
                listGroup.className = "list-group list-group-flush border rounded-2 overflow-hidden shadow-xs";
                for (const entry of entries) {
                    listGroup.appendChild(buildCatalogEntryRow(entry, grpTitle));
                }
                grpWrap.appendChild(hdr);
                grpWrap.appendChild(listGroup);
                listEl.appendChild(grpWrap);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    /** Renders pinned navigation items into the sidebar pinned container. */
    function renderPinnedItems() {
        const container = document.getElementById("sidebar-pinned-items-container");
        if (!container) return;
        while (container.firstChild) container.firstChild.remove();

        const items = getPinnedItems();
        const currentPath = globalThis.location.pathname;
        if (items.length === 0) {
            const emptyLi = document.createElement("li");
            emptyLi.className = "nav-item sidebar-pinned-empty";
            const emptyTextStr = container.getAttribute("data-empty-text") || "Pin shortcuts...";
            const emptyTitleStr = container.getAttribute("data-empty-title")
                || "Click to configure pinned navigation items";

            const emptyBtn = document.createElement("button");
            emptyBtn.type = "button";
            emptyBtn.className = "sidebar-pinned-empty-btn w-100 d-flex align-items-center justify-content-center "
                + "gap-1 border-0";
            emptyBtn.setAttribute("data-bs-toggle", "modal");
            emptyBtn.setAttribute("data-bs-target", "#sidebarPinnedMenuModal");
            emptyBtn.setAttribute("title", emptyTitleStr);
            emptyBtn.setAttribute("aria-label", emptyTitleStr);

            const plusIcon = document.createElement("i");
            plusIcon.className = "bi bi-plus-circle fs-6";
            plusIcon.setAttribute("aria-hidden", "true");
            const emptyText = document.createElement("span");
            emptyText.className = "sidebar-pinned-empty-text small";
            emptyText.textContent = emptyTextStr;

            emptyBtn.appendChild(plusIcon);
            emptyBtn.appendChild(emptyText);
            emptyLi.appendChild(emptyBtn);
            container.appendChild(emptyLi);
            return;
        }

        items.forEach((item) => {
            const li = document.createElement("li");
            li.className = "nav-item";
            const safeUrl = sanitizePinnedUrl(item?.url);
            const safeTitle = String(item?.title ?? "");
            const a = document.createElement("a");
            a.className = `nav-link sidebar-pinned-link ${isLinkActive(safeUrl, currentPath) ? "active" : ""}`;
            a.href = safeUrl;
            a.setAttribute("data-sidebar-title", safeTitle);
            a.setAttribute("aria-label", safeTitle);
            a.setAttribute("data-bs-placement", "right");

            const iconSpan = document.createElement("span");
            iconSpan.className = "nav-link-icon d-inline-flex align-items-center justify-content-center "
                + "sidebar-icon-parent";
            const iconEl = document.createElement("i");
            iconEl.className = `${sanitizeIconClass(item?.icon)} fs-5`;
            iconEl.setAttribute("aria-hidden", "true");
            iconSpan.appendChild(iconEl);

            const titleSpan = document.createElement("span");
            titleSpan.className = "nav-link-title";
            titleSpan.textContent = safeTitle;

            a.appendChild(iconSpan);
            a.appendChild(titleSpan);
            li.appendChild(a);
            container.appendChild(li);
        });
    }

    /** Initializes the modal dialog: relocates to body, hydrates lazily, and binds actions. */
    function initPinnedModal() {
        const modalEl = document.getElementById("sidebarPinnedMenuModal");
        if (!modalEl) return;
        if (modalEl.parentElement !== document.body) {
            document.body.appendChild(modalEl);
        }

        const searchInput = document.getElementById("pinned-menu-search-input");
        const emptyState = document.getElementById("pinned-menu-search-empty");
        const btnSave = document.getElementById("btn-pinned-menu-save");
        const btnClear = document.getElementById("btn-pinned-menu-clear");
        const btnDefault = document.getElementById("btn-pinned-menu-default");

        function filterMenuItems(query) {
            const normalized = query.trim().toLowerCase();
            let totalVisible = 0;
            modalEl.querySelectorAll(".pinned-menu-group").forEach((grp) => {
                let grpVisibleCount = 0;
                grp.querySelectorAll(".pinned-menu-item").forEach((item) => {
                    const title = (item.getAttribute("data-item-title") || "").toLowerCase();
                    const group = (item.getAttribute("data-item-group") || "").toLowerCase();
                    const url = (item.getAttribute("data-item-url") || "").toLowerCase();
                    const isMatch = normalized === "" || title.includes(normalized)
                        || group.includes(normalized) || url.includes(normalized);
                    item.classList.toggle("d-none", !isMatch);
                    if (isMatch) grpVisibleCount++;
                });
                grp.classList.toggle("d-none", grpVisibleCount === 0);
                totalVisible += grpVisibleCount;
            });
            emptyState?.classList.toggle("d-none", totalVisible > 0);
        }

        modalEl.addEventListener("show.bs.modal", () => {
            hydratePinnedCatalogIfNeeded();
            const pinnedUrls = new Set(getPinnedItems().map((item) => item.url));
            modalEl.querySelectorAll(".pinned-menu-checkbox").forEach((cb) => {
                cb.checked = pinnedUrls.has(cb.value);
            });
            if (searchInput) {
                searchInput.value = "";
                filterMenuItems("");
            }
        });

        searchInput?.addEventListener("input", (e) => filterMenuItems(e.target.value));
        btnClear?.addEventListener("click", () => {
            modalEl.querySelectorAll(".pinned-menu-checkbox").forEach((cb) => { cb.checked = false; });
        });
        btnDefault?.addEventListener("click", () => {
            modalEl.querySelectorAll(".pinned-menu-checkbox").forEach((cb) => { cb.checked = false; });
            const dCb = modalEl.querySelector(
                '.pinned-menu-checkbox[data-url$="/dashboard"], .pinned-menu-checkbox[value$="/dashboard"]'
            );
            if (dCb) dCb.checked = true;
        });
        btnSave?.addEventListener("click", () => {
            const checkedBoxes = modalEl.querySelectorAll(".pinned-menu-checkbox:checked");
            const newPinned = Array.from(checkedBoxes).map((cb) => ({
                url: cb.getAttribute("data-url") || cb.value,
                title: cb.getAttribute("data-title") || "Item",
                icon: cb.getAttribute("data-icon") || "bi bi-circle",
            }));
            savePinnedItems(newPinned);
            renderPinnedItems();
            if (globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
            } else {
                modalEl.querySelector('[data-bs-dismiss="modal"]')?.click();
            }
        });
    }

    function initTriggerListener() {
        const configBtn = document.getElementById("btn-open-pinned-config");
        if (!configBtn) return;
        function openModal(e) {
            e.stopPropagation();
            e.preventDefault();
            const modalEl = document.getElementById("sidebarPinnedMenuModal");
            if (modalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        }
        configBtn.addEventListener("click", openModal);
        configBtn.addEventListener("keydown", (e) => {
            if (e.key === "Enter" || e.key === " ") openModal(e);
        });
    }

    function initProfileSwitchListener() {
        document.body?.addEventListener("change", async (event) => {
            const target = event.target;
            if (!target) return;
            let isHidden;
            if (target.id === "switch-profile-pinned-menu") isHidden = !target.checked;
            else if (target.id === "switch-profile-hide-pinned-menu") isHidden = target.checked;
            else return;

            document.getElementById("sidebar-pinned-category-item")?.classList.toggle("d-none", isHidden);
            try {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
                const basePath = document.body?.dataset?.basePath || "";
                await globalThis.AmmonlyApiClient.raw(`${basePath}/api/v1/user/pinned-menu`, {
                    method: "POST",
                    headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
                    body: JSON.stringify({ hide_pinned_menu: isHidden }),
                });
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
    }

    function init() {
        initPinnedModal();
        initTriggerListener();
        initProfileSwitchListener();
        syncPinnedCookie(getPinnedItems());
        renderPinnedItems();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
    document.body?.addEventListener("htmx:afterOnLoad", renderPinnedItems);
})();
