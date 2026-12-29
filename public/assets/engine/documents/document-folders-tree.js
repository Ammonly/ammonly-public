/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-folders-tree.js
 * @description Interactive hierarchical Document Folders Tree controller (`sidebar-right` on `/documents`).
 *              Filters the `documents` DataGrid in real time, supports nested folder creation/rename/delete,
 *              drag-and-drop row assignment, and bulk selection move.
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const DROP_TARGET_SELECTOR = ".js-doc-folder-dropzone, "
        + ".js-doc-folder-system-node[data-folder-scope='unfiled']";

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    function resolveApiEndpoint(sidebarEl) {
        const rawPath = "/api/v1/documents/folders";
        let scoped = String(sidebarEl.dataset.basePath || "");
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        if (scoped) return rawPath.startsWith(`${scoped}/`) ? rawPath : `${scoped}${rawPath}`;
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawPath);
        let fb = String(document.body?.dataset?.basePath || "");
        while (fb.endsWith("/")) fb = fb.slice(0, -1);
        return fb ? `${fb}${rawPath}` : rawPath;
    }

    function applyGridFolderFilter(moduleName, filterExpr, singleFolderId) {
        const addBtn = document.getElementById(`btn-add-record-${moduleName}`);
        if (addBtn) {
            const rawHref = addBtn.dataset.baseCreateHref || addBtn.getAttribute("href") || "/documents/create";
            const baseHref = rawHref.split("?")[0];
            addBtn.dataset.baseCreateHref = baseHref;
            addBtn.setAttribute("href", singleFolderId ? `${baseHref}?folder_id=${singleFolderId}` : baseHref);
        }

        const gridState = globalThis.AmmonlyGridCore?.getCurrentState?.();
        if (gridState && gridState.module === moduleName) {
            if (filterExpr) {
                gridState.filters.folder_id = filterExpr;
            } else {
                delete gridState.filters.folder_id;
            }
            gridState.page = 1;
            globalThis.AmmonlyGridCore.refreshCurrentGrid?.();
            return;
        }

        let hiddenInput = document.querySelector(
            `#grid-table-${moduleName} thead input[data-field="folder_id"]`
        );
        if (!hiddenInput) {
            const host = document.querySelector(`#grid-table-${moduleName} thead tr`)
                || document.getElementById(`view-list-container-${moduleName}`);
            if (host) {
                hiddenInput = document.createElement("input");
                hiddenInput.type = "hidden";
                hiddenInput.className = "engine-filter-input";
                hiddenInput.dataset.module = moduleName;
                hiddenInput.dataset.field = "folder_id";
                host.appendChild(hiddenInput);
            }
        }
        if (hiddenInput) {
            hiddenInput.value = filterExpr;
            hiddenInput.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", bubbles: true }));
        }
    }

    function bindRowDragAndSelection(sidebarEl, moduleName, assignDocsCallback) {
        const table = document.getElementById(`grid-table-${moduleName}`);
        const selBar = sidebarEl.querySelector(".js-doc-folder-selection-bar");
        const selLabel = sidebarEl.querySelector(".js-doc-folder-selected-label");

        const getCheckedIds = () => Array.from(
            document.querySelectorAll(`#grid-table-${moduleName} tbody input.grid-row-checkbox:checked`)
        ).map((c) => Number.parseInt(c.value, 10)).filter((n) => n > 0);

        const syncSelectionBar = () => {
            const ids = getCheckedIds();
            if (!selBar || !selLabel) {
                return;
            }
            selBar.classList.toggle("d-none", ids.length === 0);
            selBar.classList.toggle("d-flex", ids.length > 0);
            selLabel.textContent = `${ids.length} ${__t("selected")}`;
        };

        document.addEventListener("change", (e) => {
            if (e.target.closest?.(`#grid-table-${moduleName}`)) {
                syncSelectionBar();
            }
        });

        table?.addEventListener("dragstart", (e) => {
            const row = e.target.closest?.("tbody tr[data-record-id], tbody tr[data-id]");
            const recId = Number.parseInt(row?.dataset?.recordId || row?.dataset?.id || "0", 10);
            if (recId > 0 && e.dataTransfer) {
                const checked = getCheckedIds();
                const payload = checked.includes(recId) ? checked : [recId];
                e.dataTransfer.setData("application/x-ammonly-doc-ids", JSON.stringify(payload));
                e.dataTransfer.effectAllowed = "move";
            }
        });

        const markRowsDraggable = () => {
            document.querySelectorAll(`#grid-table-${moduleName} tbody tr`).forEach((tr) => {
                if (tr.dataset.recordId || tr.dataset.id) {
                    tr.setAttribute("draggable", "true");
                }
            });
            syncSelectionBar();
        };
        markRowsDraggable();
        document.body.addEventListener("htmx:afterSwap", markRowsDraggable);

        sidebarEl.querySelector(".js-doc-folder-move-selected")?.addEventListener("click", () => {
            const ids = getCheckedIds();
            if (ids.length > 0) {
                assignDocsCallback(ids);
            }
        });
    }

    function bindDropZoneHandlers(sidebarEl, assignDocumentsTo) {
        sidebarEl.addEventListener("dragover", (e) => {
            const dropNode = e.target.closest(DROP_TARGET_SELECTOR);
            if (dropNode) {
                e.preventDefault();
                dropNode.classList.add("is-drop-target");
            }
        });
        sidebarEl.addEventListener("dragleave", (e) => {
            e.target.closest(".is-drop-target")?.classList.remove("is-drop-target");
        });
        sidebarEl.addEventListener("drop", (e) => {
            const dropNode = e.target.closest(DROP_TARGET_SELECTOR);
            if (!dropNode) {
                return;
            }
            e.preventDefault();
            dropNode.classList.remove("is-drop-target");
            const raw = e.dataTransfer?.getData("application/x-ammonly-doc-ids") || "[]";
            try {
                const ids = JSON.parse(raw);
                if (Array.isArray(ids) && ids.length > 0) {
                    const targetFid = dropNode.dataset.folderId
                        ? Number.parseInt(dropNode.dataset.folderId, 10)
                        : null;
                    assignDocumentsTo(ids, targetFid);
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
    }

    function mountFoldersTree(sidebarEl) {
        if (!sidebarEl || sidebarEl.dataset.initialized === "1") {
            return;
        }
        sidebarEl.dataset.initialized = "1";
        const renderer = root.AmmonlyDocumentFoldersTreeRender;
        const moduleName = sidebarEl.dataset.documentFoldersTree || "documents";
        const apiBase = resolveApiEndpoint(sidebarEl);
        const treeRoot = sidebarEl.querySelector(".js-doc-folder-tree-root");
        const addRootBtn = sidebarEl.querySelector(".js-doc-folder-add-root");
        const countAllEl = sidebarEl.querySelector(".js-doc-count-all");
        const countUnfiledEl = sidebarEl.querySelector(".js-doc-count-unfiled");

        const queryFolderFilter = typeof URLSearchParams === "function"
            ? (new URLSearchParams(globalThis.location?.search || "")).get("filter[folder_id]")
            : "";
        const initialRawFilter = String(
            globalThis.AmmonlyGridCore?.getCurrentState?.()?.filters?.folder_id || queryFolderFilter || ""
        ).trim();
        const initialFolderNum = /^\d+$/.test(initialRawFilter) ? Number.parseInt(initialRawFilter, 10) : null;
        let initialScope = "all";
        if (initialRawFilter === "__null__") {
            initialScope = "unfiled";
        } else if (initialFolderNum) {
            initialScope = `folder:${initialFolderNum}`;
        }

        const state = {
            folders: [],
            canCreate: false,
            activeScope: initialScope,
            activeFolderId: initialFolderNum,
            search: "",
            collapsedIds: new Set(),
        };

        const renderTree = () => {
            sidebarEl.querySelectorAll(".js-doc-folder-system-node").forEach((btn) => {
                const isAct = btn.dataset.folderScope === state.activeScope;
                btn.classList.toggle("is-active", isAct);
                if (isAct) {
                    btn.setAttribute("aria-current", "true");
                } else {
                    btn.removeAttribute("aria-current");
                }
            });
            if (!treeRoot || !renderer) {
                return;
            }
            const dom = globalThis.AmmonlyDom;
            const html = renderer.renderFolderBranches(state.folders, state);
            if (html === "") {
                const emptyMsg = state.search ? __t("No matching folders.") : __t("No custom folders yet.");
                dom.emptyState(treeRoot, {
                    message: emptyMsg,
                    className: "text-secondary small py-3 text-center",
                });
                return;
            }
            dom.setSanitizedHtml(treeRoot, html);
        };

        const fetchTree = async () => {
            try {
                const res = await globalThis.AmmonlyApiClient.raw(apiBase, {
                    credentials: "same-origin",
                    headers: { Accept: "application/json" },
                });
                if (!res.ok) {
                    return;
                }
                const json = await res.json();
                const data = json?.data || {};
                state.folders = Array.isArray(data.folders) ? data.folders : [];
                state.canCreate = Boolean(data.can_create);
                if (countAllEl) {
                    countAllEl.textContent = String(data.total_documents ?? 0);
                }
                if (countUnfiledEl) {
                    countUnfiledEl.textContent = String(data.unfiled_documents ?? 0);
                }
                addRootBtn?.classList.toggle("d-none", !state.canCreate);
                renderTree();
            } catch (err) {
                console.error("[AmmonlyDocumentFoldersTree] Failed loading folders:", err);
            }
        };

        const resolveCurrentScopeFilter = () => {
            if (state.activeScope === "unfiled") {
                return "__null__";
            }
            return state.activeFolderId ? String(state.activeFolderId) : "";
        };

        const assignDocumentsTo = async (docIds, targetFolderId) => {
            const res = await globalThis.AmmonlyApiClient.raw(`${apiBase}/assign`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ document_ids: docIds, folder_id: targetFolderId }),
            });
            if (res.ok) {
                await fetchTree();
                applyGridFolderFilter(moduleName, resolveCurrentScopeFilter(), state.activeFolderId);
            }
        };

        const deleteFolderById = async (fid) => {
            const promptMsg = __t("Delete this folder? Documents inside will remain safe as unfiled.");
            if (fid <= 0 || !globalThis.confirm?.(promptMsg)) {
                return;
            }
            const res = await globalThis.AmmonlyApiClient.raw(`${apiBase}/${fid}`, {
                method: "DELETE",
                headers: { Accept: "application/json", "X-CSRF-Token": getCsrfToken() },
            });
            if (!res.ok) {
                return;
            }
            if (state.activeFolderId === fid) {
                state.activeScope = "all";
                state.activeFolderId = null;
                applyGridFolderFilter(moduleName, "", null);
            }
            await fetchTree();
        };

        const toggleCollapsedFolder = (fid) => {
            if (state.collapsedIds.has(fid)) {
                state.collapsedIds.delete(fid);
            } else {
                state.collapsedIds.add(fid);
            }
            renderTree();
        };

        const openEditModalForFolder = (fid) => {
            const node = renderer?.flattenFolders(state.folders).find((f) => Number(f.id) === fid);
            if (node) {
                renderer?.openFolderModal(state, node, null);
            }
        };

        sidebarEl.addEventListener("click", async (e) => {
            const sysBtn = e.target.closest(".js-doc-folder-system-node");
            if (sysBtn) {
                state.activeScope = sysBtn.dataset.folderScope || "all";
                state.activeFolderId = null;
                renderTree();
                applyGridFolderFilter(moduleName, resolveCurrentScopeFilter(), null);
                return;
            }
            const toggleBtn = e.target.closest(".js-doc-tree-toggle");
            if (toggleBtn) {
                toggleCollapsedFolder(Number.parseInt(toggleBtn.dataset.folderId || "0", 10));
                return;
            }
            const selBtn = e.target.closest(".js-doc-folder-select");
            if (selBtn) {
                const fid = Number.parseInt(selBtn.dataset.folderId || "0", 10);
                state.activeScope = `folder:${fid}`;
                state.activeFolderId = fid;
                renderTree();
                applyGridFolderFilter(moduleName, selBtn.dataset.descendantIds || String(fid), fid);
                return;
            }
            const addSubBtn = e.target.closest(".js-doc-folder-add-sub");
            if (addSubBtn) {
                renderer?.openFolderModal(state, null, Number.parseInt(addSubBtn.dataset.parentId || "0", 10));
                return;
            }
            const editBtn = e.target.closest(".js-doc-folder-edit");
            if (editBtn) {
                openEditModalForFolder(Number.parseInt(editBtn.dataset.folderId || "0", 10));
                return;
            }
            const delBtn = e.target.closest(".js-doc-folder-delete");
            if (delBtn) {
                await deleteFolderById(Number.parseInt(delBtn.dataset.folderId || "0", 10));
            }
        });

        bindDropZoneHandlers(sidebarEl, assignDocumentsTo);
        addRootBtn?.addEventListener("click", () => renderer?.openFolderModal(state, null, state.activeFolderId));
        sidebarEl.querySelector(".js-doc-folder-refresh")?.addEventListener("click", fetchTree);
        sidebarEl.querySelector(".js-doc-folder-expand-all")?.addEventListener("click", () => {
            if (state.collapsedIds.size > 0) {
                state.collapsedIds.clear();
            } else {
                renderer?.flattenFolders(state.folders).forEach((f) => {
                    if (Array.isArray(f.children) && f.children.length > 0) {
                        state.collapsedIds.add(Number(f.id));
                    }
                });
            }
            renderTree();
        });
        sidebarEl.querySelector(".js-doc-folder-search")?.addEventListener("input", (e) => {
            state.search = e.target.value || "";
            renderTree();
        });

        renderer?.bindModalSubmit(apiBase, getCsrfToken, fetchTree);
        bindRowDragAndSelection(sidebarEl, moduleName, (docIds) => assignDocumentsTo(docIds, state.activeFolderId));
        fetchTree();
    }

    function initAll() {
        document.querySelectorAll("[data-document-folders-tree]").forEach(mountFoldersTree);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAll);
    } else {
        initAll();
    }

    root.AmmonlyDocumentFoldersTree = Object.freeze({
        initAll,
        mountFoldersTree,
    });
})(globalThis);
