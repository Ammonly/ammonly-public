/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/sidebar-pinned-menu.js
 * @description Manages pinned navigation items in the sidebar and configuration modal dialog.
 */

(function () {
    const STORAGE_KEY_PREFIX = "ammonly_pinned_menu_";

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
        if (seg && globalThis.AmmonlyUtils?.isValidTierSlug?.(seg)) {
            return seg;
        }
        if (seg === "helpdesk" || seg === "crm") return seg;
        return "panel";
    }

    /** Resolves active storage key according to tier, scope, and optional user ID. */
    function resolveStorageKey() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        const tier = resolveTier();
        const scope = accordion?.dataset?.currentScope || "admin";
        const userId = document.body?.dataset?.userId || "";
        const userSuffix = userId ? `_${userId}` : "";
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
            icon: dCb?.getAttribute("data-icon") || "bi bi-speedometer2"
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
                i: String(it?.icon ?? "")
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
        if (typeof rawUrl !== "string") {
            return "#";
        }
        const trimmed = rawUrl.trim();
        const lower = trimmed.toLowerCase();
        if (
            !trimmed.startsWith("/") ||
            trimmed.startsWith("//") ||
            trimmed.startsWith("/\\") ||
            lower.startsWith("javascript:") ||
            lower.startsWith("vbscript:") ||
            lower.startsWith("data:")
        ) {
            return "#";
        }
        try {
            return "/" + encodeURI(decodeURI(trimmed.slice(1)));
        } catch {
            return "#";
        }
    }

    /**
     * Renders pinned navigation items into the sidebar pinned container.
     */
    function renderPinnedItems() {
        const container = document.getElementById("sidebar-pinned-items-container");
        if (!container) {
            return;
        }

        while (container.firstChild) {
            container.firstChild.remove();
        }

        const items = getPinnedItems();
        const currentPath = globalThis.location.pathname;

        if (items.length === 0) {
            const emptyLi = document.createElement("li");
            emptyLi.className = "nav-item sidebar-pinned-empty";

            const emptyTextStr = container.getAttribute("data-empty-text") || "Pin shortcuts...";
            const emptyTitleStr = container.getAttribute("data-empty-title") ||
                "Click to configure pinned navigation items";

            const emptyBtn = document.createElement("button");
            emptyBtn.type = "button";
            emptyBtn.className = "sidebar-pinned-empty-btn w-100 d-flex align-items-center justify-content-center " +
                "gap-1 border-0";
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
            const active = isLinkActive(safeUrl, currentPath);
            a.className = `nav-link sidebar-pinned-link ${active ? "active" : ""}`;
            a.href = safeUrl;
            a.setAttribute("data-sidebar-title", safeTitle);
            a.setAttribute("aria-label", safeTitle);
            a.setAttribute("data-bs-placement", "right");

            const iconSpan = document.createElement("span");
            iconSpan.className = "nav-link-icon d-inline-flex align-items-center justify-content-center " +
                "sidebar-icon-parent";

            const rawIcon = typeof item?.icon === "string" && /^[a-z0-9 -]+$/i.test(item.icon)
                ? item.icon
                : "bi bi-circle";
            const iconEl = document.createElement("i");
            iconEl.className = `${rawIcon} fs-5`;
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

    /**
     * Initializes the modal dialog: relocates to body, synchronizes check states and binds actions.
     */
    function initPinnedModal() {
        const modalEl = document.getElementById("sidebarPinnedMenuModal");
        if (!modalEl) {
            return;
        }

        // Relocate modal out of the sidebar container directly into body to prevent clipping
        if (modalEl.parentElement !== document.body) {
            document.body.appendChild(modalEl);
        }

        const searchInput = document.getElementById("pinned-menu-search-input");
        const emptyState = document.getElementById("pinned-menu-search-empty");
        const btnSave = document.getElementById("btn-pinned-menu-save");
        const btnClear = document.getElementById("btn-pinned-menu-clear");
        const btnDefault = document.getElementById("btn-pinned-menu-default");

        // Sync modal checkbox states whenever modal opens
        modalEl.addEventListener("show.bs.modal", () => {
            const pinned = getPinnedItems();
            const pinnedUrls = new Set(pinned.map((item) => item.url));

            const checkboxes = modalEl.querySelectorAll(".pinned-menu-checkbox");
            checkboxes.forEach((cb) => {
                cb.checked = pinnedUrls.has(cb.value);
            });

            if (searchInput) {
                searchInput.value = "";
                filterMenuItems("");
            }
        });

        // Live Search Filtering
        function filterMenuItems(query) {
            const normalized = query.trim().toLowerCase();
            const groups = modalEl.querySelectorAll(".pinned-menu-group");
            let totalVisible = 0;

            groups.forEach((grp) => {
                const items = grp.querySelectorAll(".pinned-menu-item");
                let grpVisibleCount = 0;

                items.forEach((item) => {
                    const title = (item.getAttribute("data-item-title") || "").toLowerCase();
                    const group = (item.getAttribute("data-item-group") || "").toLowerCase();
                    const url = (item.getAttribute("data-item-url") || "").toLowerCase();
                    const isMatch = normalized === "" || title.includes(normalized) ||
                        group.includes(normalized) || url.includes(normalized);

                    if (isMatch) {
                        item.classList.remove("d-none");
                        grpVisibleCount++;
                    } else {
                        item.classList.add("d-none");
                    }
                });

                if (grpVisibleCount > 0) {
                    grp.classList.remove("d-none");
                    totalVisible += grpVisibleCount;
                } else {
                    grp.classList.add("d-none");
                }
            });

            emptyState?.classList.toggle("d-none", totalVisible > 0);
        }

        searchInput?.addEventListener("input", (e) => {
            filterMenuItems(e.target.value);
        });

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
                icon: cb.getAttribute("data-icon") || "bi bi-circle"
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

    /**
     * Intercepts clicks on the gear config trigger icon to prevent collapsing the parent accordion.
     */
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

    /**
     * Listens to change event on the profile drawer pinned menu switches.
     */
    function initProfileSwitchListener() {
        document.body?.addEventListener("change", async (event) => {
            const target = event.target;
            if (!target) return;
            let isHidden;
            if (target.id === "switch-profile-pinned-menu") {
                isHidden = !target.checked;
            } else if (target.id === "switch-profile-hide-pinned-menu") {
                isHidden = target.checked;
            } else {
                return;
            }
            const pinnedCategory = document.getElementById("sidebar-pinned-category-item");
            if (pinnedCategory) {
                pinnedCategory.classList.toggle("d-none", isHidden);
            }
            try {
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfToken = csrfMeta?.getAttribute("content") || "";
                const basePath = document.body?.dataset?.basePath || "";
                await fetch(`${basePath}/api/v1/user/pinned-menu`, {
                    method: "POST",
                    headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
                    body: JSON.stringify({ hide_pinned_menu: isHidden })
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
