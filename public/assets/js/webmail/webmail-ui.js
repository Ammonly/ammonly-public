/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-ui.js
 * @description Webmail pane resizers, collapsible layout state, tooltips, and folder hover menus.
 */

(function (root) {
    const STORAGE_KEY_COLS = "ammonly_webmail_cols";
    const STORAGE_KEY_FOLDERS_COLLAPSED = "ammonly_webmail_folders_collapsed";

    root.webmailToggleFoldersPane = function () {
        const foldersPane = document.getElementById("webmail-folders-pane");
        if (!foldersPane) {
            return;
        }

        const isCollapsed = foldersPane.classList.toggle("is-collapsed");

        const toggleBtn = document.getElementById("btn-webmail-toggle-sidebar");
        if (toggleBtn) {
            toggleBtn.classList.toggle("btn-primary", isCollapsed);
            toggleBtn.classList.toggle("btn-ghost-secondary", !isCollapsed);
        }

        try {
            if (globalThis.AmmonlyPreferenceManager) {
                globalThis.AmmonlyPreferenceManager.set("webmail_folders_collapsed", isCollapsed ? "1" : "0", {
                    module: "webmail",
                });
            } else {
                localStorage.setItem(STORAGE_KEY_FOLDERS_COLLAPSED, isCollapsed ? "1" : "0");
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    };

    function applyCollapsedFoldersState() {
        document.getElementById("webmail-folders-pane")?.classList.add("is-collapsed");
        const toggleBtn = document.getElementById("btn-webmail-toggle-sidebar");
        if (toggleBtn) {
            toggleBtn.classList.add("btn-primary");
            toggleBtn.classList.remove("btn-ghost-secondary");
        }
    }

    function readSavedColumnWidths() {
        const raw = globalThis.AmmonlyPreferenceManager
            ? globalThis.AmmonlyPreferenceManager.get("webmail_cols_w", { module: "webmail" })
            : localStorage.getItem(STORAGE_KEY_COLS);
        if (!raw) {
            return null;
        }
        return typeof raw === "string" ? JSON.parse(raw) : raw;
    }

    function applySavedColumnWidths(cols) {
        if (!cols) {
            return;
        }
        if (cols.folders >= 184 && cols.folders <= 420) {
            document.documentElement.style.setProperty("--webmail-folders-width", cols.folders + "px");
        }
        if (cols.list >= 250 && cols.list <= 650) {
            document.documentElement.style.setProperty("--webmail-list-width", cols.list + "px");
        }
    }

    function restoreColumnPreferences() {
        try {
            const collapsedVal = globalThis.AmmonlyPreferenceManager
                ? globalThis.AmmonlyPreferenceManager.get("webmail_folders_collapsed", { module: "webmail" })
                : localStorage.getItem(STORAGE_KEY_FOLDERS_COLLAPSED);

            if (collapsedVal === "1") {
                applyCollapsedFoldersState();
            }
            applySavedColumnWidths(readSavedColumnWidths());
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function initColumnResizers() {
        const workspace = document.getElementById("webmail-workspace");
        if (!workspace) {
            return;
        }

        const resizers = workspace.querySelectorAll(".webmail-resizer");
        let activeResizer = null;
        let startX = 0;
        let startWidth = 0;
        let targetPane = null;

        function onPointerDown(e) {
            const resizer = e.target.closest(".webmail-resizer");
            if (!resizer) {
                return;
            }

            const type = resizer.getAttribute("data-resize");
            if (type === "list" && workspace.getAttribute("data-layout") === "bottom") {
                return;
            }
            e.preventDefault();
            activeResizer = resizer;

            if (type === "folders") {
                targetPane = document.getElementById("webmail-folders-pane");
            } else if (type === "list") {
                targetPane = document.getElementById("webmail-list-pane");
            }

            if (!targetPane) {
                return;
            }

            startX = e.touches ? e.touches[0].clientX : e.clientX;
            startWidth = targetPane.getBoundingClientRect().width;

            workspace.classList.add("is-resizing");
            activeResizer.classList.add("is-resizing");

            document.addEventListener("mousemove", onPointerMove);
            document.addEventListener("touchmove", onPointerMove, { passive: false });
            document.addEventListener("mouseup", onPointerUp);
            document.addEventListener("touchend", onPointerUp);
        }

        function onPointerMove(e) {
            if (!activeResizer || !targetPane) {
                return;
            }

            if (e.cancelable) {
                e.preventDefault();
            }

            const clientX = e.touches ? e.touches[0].clientX : e.clientX;
            const deltaX = clientX - startX;
            const type = activeResizer.getAttribute("data-resize");

            if (type === "folders") {
                const newWidth = Math.max(184, Math.min(420, Math.round(startWidth + deltaX)));
                document.documentElement.style.setProperty("--webmail-folders-width", newWidth + "px");
            } else if (type === "list") {
                const newWidth = Math.max(250, Math.min(650, Math.round(startWidth + deltaX)));
                document.documentElement.style.setProperty("--webmail-list-width", newWidth + "px");
            }
        }

        function onPointerUp() {
            if (!activeResizer) {
                return;
            }

            workspace.classList.remove("is-resizing");
            activeResizer.classList.remove("is-resizing");

            document.removeEventListener("mousemove", onPointerMove);
            document.removeEventListener("touchmove", onPointerMove);
            document.removeEventListener("mouseup", onPointerUp);
            document.removeEventListener("touchend", onPointerUp);

            try {
                const foldersPane = document.getElementById("webmail-folders-pane");
                const listPane = document.getElementById("webmail-list-pane");
                const foldersW = foldersPane ? Math.round(foldersPane.getBoundingClientRect().width) : 224;
                const listW = listPane ? Math.round(listPane.getBoundingClientRect().width) : 340;

                const colsData = { folders: foldersW, list: listW };
                if (globalThis.AmmonlyPreferenceManager) {
                    globalThis.AmmonlyPreferenceManager.set("webmail_cols_w", colsData, { module: "webmail" });
                } else {
                    localStorage.setItem(STORAGE_KEY_COLS, JSON.stringify(colsData));
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            activeResizer = null;
            targetPane = null;
        }

        resizers.forEach(function (r) {
            r.addEventListener("mousedown", onPointerDown);
            r.addEventListener("touchstart", onPointerDown, { passive: false });
        });
    }

    function removeAllTooltips() {
        if (root.bootstrap?.Tooltip) {
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
                const instance = root.bootstrap.Tooltip.getInstance(el);
                if (instance) {
                    try {
                        instance.hide();
                    } catch (err) {
                        globalThis.AmmonlyDebug?.(err);
                    }
                }
            });
        }
        document.querySelectorAll(".tooltip").forEach((tipEl) => tipEl.remove());
    }

    function initTooltipDelegation() {
        document.addEventListener("mouseover", function (e) {
            const el = e.target.closest('[data-bs-toggle="tooltip"]');
            if (el && !el._hasTooltipInstance && root.bootstrap?.Tooltip) {
                el._hasTooltipInstance = true;
                const placement = el.getAttribute("data-bs-placement") || "top";
                const customClass = el.getAttribute("data-bs-custom-class") || "";
                const trigger = el.getAttribute("data-bs-trigger") || "hover";
                const tip = root.bootstrap.Tooltip.getOrCreateInstance(el, {
                    container: "body",
                    boundary: "window",
                    placement: placement,
                    customClass: customClass,
                    trigger: trigger
                });
                tip.show();
            }
        });

        document.addEventListener("click", function (e) {
            const el = e.target.closest('[data-bs-toggle="tooltip"]');
            if (el && root.bootstrap?.Tooltip) {
                const tip = root.bootstrap.Tooltip.getInstance(el);
                tip?.hide?.();
                el.blur?.();
            }
        }, true);

        document.addEventListener("show.bs.dropdown", removeAllTooltips);
        document.addEventListener("show.bs.offcanvas", removeAllTooltips);
        document.addEventListener("show.bs.modal", removeAllTooltips);
        document.addEventListener("show.bs.dropdown", function (e) {
            const dropdown = e.target.closest?.(".dropdown, .dropend, .dropup");
            if (!dropdown?.closest?.("#webmail-workspace, .webmail-folder-actions")) return;
            const trigger = dropdown.querySelector?.('[data-bs-toggle="dropdown"], .folder-action-trigger');
            const menu = dropdown.querySelector?.(".dropdown-menu");
            if (trigger && menu) positionFloatingMenu(trigger, menu);
        });
    }

    function positionFloatingMenu(referenceEl, floatingEl) {
        if (!referenceEl || !floatingEl || !root.FloatingUIDOM?.computePosition) return;
        const { computePosition, flip, shift, offset } = root.FloatingUIDOM;
        computePosition(referenceEl, floatingEl, {
            placement: "bottom-start",
            strategy: "fixed",
            middleware: [offset(4), flip(), shift({ padding: 8 })],
        }).then(({ x, y }) => {
            Object.assign(floatingEl.style, { position: "fixed", left: `${x}px`, top: `${y}px` });
        }).catch((err) => globalThis.AmmonlyDebug?.(err));
    }

    function closeOtherFolderMenus(exceptTrigger) {
        const selector = ".webmail-folder-actions .folder-action-trigger, "
            + ".webmail-account-actions .account-action-trigger";
        document.querySelectorAll(selector).forEach(function (trigger) {
            if (trigger !== exceptTrigger && root.bootstrap?.Dropdown) {
                const instance = root.bootstrap.Dropdown.getInstance(trigger);
                instance?.hide();
            }
        });
    }

    function initFolderActionsHover() {
        document.addEventListener("click", function (e) {
            const trigger = e.target.closest?.(".folder-action-trigger, .account-action-trigger");
            if (trigger) {
                closeOtherFolderMenus(trigger);
                return;
            }
            if (e.target.closest?.(".webmail-folder-menu .dropdown-item, .webmail-account-menu .dropdown-item")) {
                closeOtherFolderMenus(null);
            }
        }, true);

        document.addEventListener("contextmenu", function (e) {
            const folderRow = e.target.closest?.(".webmail-folder-row");
            const accountHeader = e.target.closest?.(".webmail-account-header");
            const container = folderRow || accountHeader;
            if (!container || !root.bootstrap?.Dropdown) {
                return;
            }
            const trigger = container.querySelector(".folder-action-trigger, .account-action-trigger");
            if (trigger) {
                e.preventDefault();
                closeOtherFolderMenus(trigger);
                root.bootstrap.Dropdown.getOrCreateInstance(trigger).show();
            }
        });

        document.body.addEventListener("htmx:afterSwap", function (e) {
            const targetId = e.detail?.target?.id;
            if (targetId === "webmail-folder-modal-container" ||
                targetId === "webmail-folder-delete-modal-container" ||
                targetId === "webmail-info-modal-container" ||
                targetId === "webmail-settings-modal-container" ||
                targetId === "webmail-unassign-modal-container") {
                closeOtherFolderMenus(null);
            }
            if (targetId === "webmail-preview-container") {
                const ws = document.getElementById("webmail-workspace");
                if (ws && (root.innerWidth < 768 || ws.getAttribute("data-layout") === "list")) {
                    ws.classList.add("is-viewing-message");
                    try {
                        root.history.pushState({ webmailMobileView: "preview" }, "");
                    } catch (err) {
                        globalThis.AmmonlyDebug?.(err);
                    }
                }
            }
        });

        root.addEventListener("popstate", function () {
            const ws = document.getElementById("webmail-workspace");
            if (ws && ws.classList.contains("is-viewing-message")) {
                ws.classList.remove("is-viewing-message");
            }
        });
    }

    root.AmmonlyWebmailUI = {
        restoreColumnPreferences: restoreColumnPreferences,
        initColumnResizers: initColumnResizers,
        removeAllTooltips: removeAllTooltips,
        initTooltipDelegation: initTooltipDelegation,
        closeOtherFolderMenus: closeOtherFolderMenus,
        initFolderActionsHover: initFolderActionsHover,
        init: function () {
            restoreColumnPreferences();
            initColumnResizers();
            initTooltipDelegation();
            initFolderActionsHover();
        }
    };
})(globalThis);
