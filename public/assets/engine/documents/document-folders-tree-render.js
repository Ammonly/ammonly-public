/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-folders-tree-render.js
 * @description Tree HTML renderer and Folder Modal controller for `AmmonlyDocumentFoldersTree`.
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };

    function flattenFolders(nodes, prefix = "", acc = []) {
        (nodes || []).forEach((n) => {
            const pathLabel = prefix ? `${prefix} / ${n.folder_name}` : n.folder_name;
            acc.push({ ...n, path_label: pathLabel });
            if (Array.isArray(n.children) && n.children.length > 0) {
                flattenFolders(n.children, pathLabel, acc);
            }
        });
        return acc;
    }

    function matchesSearch(node, needle) {
        if (!needle) {
            return true;
        }
        if (String(node.folder_name || "").toLowerCase().includes(needle)) {
            return true;
        }
        return (node.children || []).some((child) => matchesSearch(child, needle));
    }

    function buildNodeActionsHtml(node, id, canCreate) {
        const actions = [];
        if (canCreate) {
            actions.push(
                `<button type="button" class="ammonly-doc-tree-act js-doc-folder-add-sub" `
                + `data-parent-id="${id}" title="${escapeHtml(__t("Add subfolder"))}" `
                + `aria-label="${escapeHtml(__t("Add subfolder"))}">`
                + `<i class="bi bi-plus-lg" aria-hidden="true"></i></button>`
            );
        }
        if (node.can_edit) {
            actions.push(
                `<button type="button" class="ammonly-doc-tree-act js-doc-folder-edit" `
                + `data-folder-id="${id}" title="${escapeHtml(__t("Edit"))}" `
                + `aria-label="${escapeHtml(__t("Edit"))}">`
                + `<i class="bi bi-pencil" aria-hidden="true"></i></button>`
            );
        }
        if (node.can_delete) {
            actions.push(
                `<button type="button" class="ammonly-doc-tree-act text-danger js-doc-folder-delete" `
                + `data-folder-id="${id}" title="${escapeHtml(__t("Delete"))}" `
                + `aria-label="${escapeHtml(__t("Delete"))}">`
                + `<i class="bi bi-trash" aria-hidden="true"></i></button>`
            );
        }
        return actions.join("");
    }

    function renderFolderBranches(nodes, state) {
        const needle = state.search.trim().toLowerCase();
        const visible = (nodes || []).filter((n) => matchesSearch(n, needle));
        if (visible.length === 0) {
            return "";
        }

        return visible.map((node) => {
            const id = Number(node.id);
            const hasChildren = Array.isArray(node.children) && node.children.length > 0;
            const isExpanded = needle !== "" || !state.collapsedIds.has(id);
            const isActive = state.activeScope === `folder:${id}`;
            const tone = escapeHtml(node.color || "blue");
            const folderIcon = isActive || (hasChildren && isExpanded) ? "bi-folder2-open" : "bi-folder-fill";
            const chevronDir = isExpanded ? "down" : "right";
            const toggleHtml = hasChildren
                ? `<button type="button" class="btn btn-icon btn-xs p-0 text-secondary border-0 bg-transparent `
                    + `js-doc-tree-toggle" data-folder-id="${id}" `
                    + `aria-label="${escapeHtml(__t("Toggle subfolders"))}" `
                    + `title="${escapeHtml(__t("Toggle subfolders"))}">`
                    + `<i class="bi bi-chevron-${chevronDir} extra-small" aria-hidden="true"></i>`
                    + `</button>`
                : `<span class="ammonly-doc-tree-spacer"></span>`;

            const actionsHtml = buildNodeActionsHtml(node, id, state.canCreate);
            const childrenHtml = hasChildren && isExpanded
                ? `<div class="ammonly-doc-tree-children ms-3 ps-2 border-start" role="group">`
                    + `${renderFolderBranches(node.children, state)}</div>`
                : "";

            const descAttr = escapeHtml((node.descendant_ids || [id]).join(","));
            const countNum = Number(node.total_count || 0);
            return `<div class="ammonly-doc-tree-branch" role="treeitem" aria-expanded="${isExpanded}">`
                + `<div class="ammonly-doc-tree-node ${isActive ? "is-active" : ""} d-flex align-items-center `
                + `gap-1.5 py-1 px-1.5 rounded js-doc-folder-dropzone" data-folder-id="${id}" `
                + `data-descendant-ids="${descAttr}">`
                + `${toggleHtml}`
                + `<button type="button" class="btn p-0 border-0 bg-transparent d-flex align-items-center `
                + `gap-1.5 flex-grow-1 min-w-0 text-start js-doc-folder-select" `
                + `data-folder-id="${id}" data-descendant-ids="${descAttr}">`
                + `<i class="bi ${folderIcon} text-${tone} flex-shrink-0" aria-hidden="true"></i>`
                + `<span class="small fw-medium text-truncate">${escapeHtml(node.folder_name)}</span>`
                + `</button>`
                + `<div class="ammonly-doc-tree-actions d-inline-flex align-items-center gap-0.5">`
                + `${actionsHtml}</div>`
                + `<span class="badge bg-secondary-subtle text-secondary tabular-nums">${countNum}</span>`
                + `</div>${childrenHtml}</div>`;
        }).join("");
    }

    function populateParentSelect(parentSelect, flat, editNode, defaultParentId) {
        if (!parentSelect) {
            return;
        }
        const dom = globalThis.AmmonlyDom;
        const blockedIds = new Set(editNode ? (editNode.descendant_ids || [editNode.id]).map(Number) : []);
        const opts = [
            dom.el("option", { value: "" }, [__t("— Root level —")]),
            ...flat
                .filter((f) => !blockedIds.has(Number(f.id)))
                .map((f) => dom.el("option", { value: String(Number(f.id)) }, [String(f.path_label || "")])),
        ];
        dom.setChildren(parentSelect, opts);
        const targetParent = editNode ? (editNode.parent_id || "") : (defaultParentId || "");
        parentSelect.value = String(targetParent);
    }

    function syncModalColorSwatches(modalEl, chosenColor) {
        const colorInput = modalEl.querySelector(".js-doc-folder-input-color");
        if (colorInput) {
            colorInput.value = chosenColor;
        }
        modalEl.querySelectorAll(".js-doc-folder-color-btn").forEach((btn) => {
            const active = btn.dataset.color === chosenColor;
            btn.classList.toggle("is-selected", active);
            btn.setAttribute("aria-checked", active ? "true" : "false");
        });
    }

    function setFieldTextOrValue(el, prop, value) {
        if (el) {
            el[prop] = value;
        }
    }

    function openFolderModal(state, editNode, defaultParentId) {
        const modalEl = document.getElementById("modal-document-folder-editor");
        if (!modalEl) {
            return;
        }
        const nameInput = modalEl.querySelector(".js-doc-folder-input-name");
        modalEl.querySelector(".js-doc-folder-form-error")?.classList.add("d-none");

        populateParentSelect(
            modalEl.querySelector(".js-doc-folder-input-parent"),
            flattenFolders(state.folders),
            editNode,
            defaultParentId
        );
        setFieldTextOrValue(
            modalEl.querySelector(".js-doc-folder-input-id"),
            "value",
            editNode ? String(editNode.id) : ""
        );
        setFieldTextOrValue(nameInput, "value", editNode ? editNode.folder_name : "");
        syncModalColorSwatches(modalEl, editNode?.color || "blue");
        setFieldTextOrValue(
            modalEl.querySelector(".js-doc-folder-modal-heading"),
            "textContent",
            editNode ? __t("Edit folder") : __t("New folder")
        );

        if (globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            setTimeout(() => nameInput?.focus(), 160);
        }
    }

    function bindModalSubmit(apiBase, getCsrfToken, onSaved) {
        const modalEl = document.getElementById("modal-document-folder-editor");
        if (!modalEl || modalEl.dataset.bound === "1") {
            return;
        }
        modalEl.dataset.bound = "1";
        modalEl.querySelectorAll(".js-doc-folder-color-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                const clr = btn.dataset.color || "blue";
                const clrInput = modalEl.querySelector(".js-doc-folder-input-color");
                if (clrInput) {
                    clrInput.value = clr;
                }
                modalEl.querySelectorAll(".js-doc-folder-color-btn").forEach((b) => {
                    const on = b === btn;
                    b.classList.toggle("is-selected", on);
                    b.setAttribute("aria-checked", on ? "true" : "false");
                });
            });
        });

        modalEl.querySelector(".js-doc-folder-form")?.addEventListener("submit", async (e) => {
            e.preventDefault();
            const errEl = modalEl.querySelector(".js-doc-folder-form-error");
            errEl?.classList.add("d-none");
            const editId = modalEl.querySelector(".js-doc-folder-input-id")?.value || "";
            const folderName = (modalEl.querySelector(".js-doc-folder-input-name")?.value || "").trim();
            const parentRaw = modalEl.querySelector(".js-doc-folder-input-parent")?.value || "";
            const color = modalEl.querySelector(".js-doc-folder-input-color")?.value || "blue";

            const res = await globalThis.AmmonlyApiClient.raw(
                editId ? `${apiBase}/${encodeURIComponent(editId)}` : apiBase, {
                method: editId ? "PUT" : "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    folder_name: folderName,
                    parent_id: parentRaw ? Number.parseInt(parentRaw, 10) : null,
                    color,
                }),
            });
            if (res.ok) {
                globalThis.bootstrap?.Modal?.getInstance(modalEl)?.hide();
                await onSaved();
            } else {
                const json = await res.json().catch(() => ({}));
                if (errEl) {
                    errEl.textContent = json?.error?.message || json?.message || __t("Validation failed.");
                    errEl.classList.remove("d-none");
                }
            }
        });
    }

    root.AmmonlyDocumentFoldersTreeRender = Object.freeze({
        escapeHtml,
        flattenFolders,
        renderFolderBranches,
        openFolderModal,
        bindModalSubmit,
    });
})(globalThis);
