/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Template Builder - Visual Grid Canvas Coordinator.
 *
 * Coordinates the interactive drag-and-drop GridStack template builder,
 * synchronizes block state, and links property editors with output JSON.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    let grid = null;
    let activeBlocks = [];
    let activeScope = "record";
    let activeConfigBlockId = null;

    /**
     * Safely inserts sanitized HTML nodes into target element without DOM XSS risks.
     *
     * @param {HTMLElement} targetEl Target container.
     * @param {string} rawHtml HTML string.
     */
    function setSanitizedHtml(targetEl, rawHtml) {
        if (!targetEl) {
            return;
        }
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
            return;
        }
        targetEl.textContent = rawHtml;
    }

    function createWidgetElement(block) {
        const metaDefaults = root.AmmonlyTemplateBuilderDefaults;
        const meta = metaDefaults?.blockTypeMeta?.[block.type]
            || metaDefaults?.blockTypeeMeta?.[block.type]
            || { label: block.type, defaultW: 12, defaultH: 2, icon: "bi-square" };
        const w = (typeof block.w === "number" && (block.w > 1 || meta.defaultW === 1))
            ? block.w : (meta.defaultW || 12);
        const h = (typeof block.h === "number" && block.h > 0) ? block.h : (meta.defaultH || 2);
        const x = typeof block.x === "number" ? block.x : 0;
        const y = typeof block.y === "number" ? block.y : 0;

        const widgetEl = document.createElement("div");
        widgetEl.className = "grid-stack-item";
        widgetEl.dataset.blockId = block.id;
        widgetEl.dataset.blockType = block.type;
        widgetEl.setAttribute("gs-x", String(x));
        widgetEl.setAttribute("gs-y", String(y));
        widgetEl.setAttribute("gs-w", String(w));
        widgetEl.setAttribute("gs-h", String(h));
        widgetEl.setAttribute("gs-id", String(block.id));

        const contentDiv = document.createElement("div");
        contentDiv.className = "grid-stack-item-content template-builder__block";

        const headerDiv = document.createElement("div");
        headerDiv.className = "template-builder__block-header";

        const dragHandle = document.createElement("span");
        dragHandle.className = "template-builder__block-drag-handle";
        const gripIcon = document.createElement("i");
        gripIcon.className = "bi bi-grip-vertical me-1";
        dragHandle.append(gripIcon, document.createTextNode(meta.label || ""));

        const actionsDiv = document.createElement("div");
        actionsDiv.className = "template-builder__block-actions";

        const configBtn = Object.assign(document.createElement("button"), {
            type: "button",
            className: "btn btn-sm btn-icon btn-ghost-secondary btn-config-block",
            title: __t("Properties"),
        });
        const configIcon = document.createElement("i");
        configIcon.className = "bi bi-gear";
        configBtn.appendChild(configIcon);

        const deleteBtn = Object.assign(document.createElement("button"), {
            type: "button",
            className: "btn btn-sm btn-icon btn-ghost-danger btn-delete-block",
            title: __t("Delete"),
        });
        const deleteIcon = document.createElement("i");
        deleteIcon.className = "bi bi-x";
        deleteBtn.appendChild(deleteIcon);

        actionsDiv.append(configBtn, deleteBtn);
        headerDiv.append(dragHandle, actionsDiv);

        const bodyDiv = document.createElement("div");
        bodyDiv.className = "template-builder__wysiwyg-body";
        const wysiwygContent = root.AmmonlyTemplateBuilderWysiwyg?.renderBlockWysiwyg(block) || "";
        setSanitizedHtml(bodyDiv, wysiwygContent);

        contentDiv.append(headerDiv, bodyDiv);
        widgetEl.replaceChildren(contentDiv);

        /** @type {any} */ (widgetEl).gridstackNode = { x, y, w, h };
        return widgetEl;
    }

    function populateGrid(gridElement) {
        grid.removeAll(false);
        const metaDefaults = root.AmmonlyTemplateBuilderDefaults;
        activeBlocks.forEach((block) => {
            const meta = metaDefaults?.blockTypeMeta?.[block.type]
                || metaDefaults?.blockTypeeMeta?.[block.type]
                || { defaultW: 12, defaultH: 2 };
            const effectiveW = (typeof block.w === "number" && (block.w > 1 || meta.defaultW === 1))
                ? block.w : (meta.defaultW || 12);
            const effectiveH = (typeof block.h === "number" && block.h > 0)
                ? block.h : (meta.defaultH || 2);
            const normalizedBlock = {
                ...block,
                w: effectiveW,
                h: effectiveH,
                x: typeof block.x === "number" ? block.x : 0,
                y: typeof block.y === "number" ? block.y : 0,
            };
            const widgetEl = createWidgetElement(normalizedBlock);
            grid.addWidget(widgetEl, {
                x: normalizedBlock.x,
                y: normalizedBlock.y,
                w: normalizedBlock.w,
                h: normalizedBlock.h,
                id: normalizedBlock.id,
            });
        });
    }

    function syncOutputs(blocksInput, bodyInput) {
        const items = grid.getGridItems();
        const updated = [];

        items.forEach((item) => {
            const node = item.gridstackNode;
            if (!node) {
                return;
            }
            const blockType = item.dataset.blockType || "rich_text_box";
            const blockId = item.dataset.blockId || "blk_auto";
            const existing = activeBlocks.find((b) => b.id === blockId);
            const props = existing?.props ?? {};

            updated.push({
                id: blockId,
                type: blockType,
                x: node.x ?? 0,
                y: node.y ?? 0,
                w: node.w ?? 12,
                h: node.h ?? 2,
                props,
            });
        });

        activeBlocks = updated;
        if (blocksInput) {
            const payload = { version: "2.0", layout: "a4_grid_12", scope: activeScope, blocks: activeBlocks };
            blocksInput.value = JSON.stringify(payload, null, 2);
        }
    }

    function handleBlockClickDelegation(evt, gridElement, targetModuleName) {
        const delBtn = evt.target.closest(".btn-delete-block");
        if (delBtn) {
            const item = delBtn.closest(".grid-stack-item");
            if (item) {
                const id = item.dataset.blockId;
                grid.removeWidget(item, true);
                activeBlocks = activeBlocks.filter((b) => b.id !== id);
                document.dispatchEvent(new CustomEvent("template-builder:changed"));
            }
            return;
        }

        const cfgBtn = evt.target.closest(".btn-config-block");
        if (cfgBtn) {
            const item = cfgBtn.closest(".grid-stack-item");
            if (item) {
                openBlockPropertiesModal(item.dataset.blockId, targetModuleName);
            }
        }
    }

    async function openBlockPropertiesModal(blockId, targetModuleName) {
        activeConfigBlockId = blockId;
        const block = activeBlocks.find((b) => b.id === blockId);
        if (!block) {
            return;
        }

        const propsModalBody = document.getElementById("block-properties-modal-body");
        const propsModalEl = document.getElementById("modal-block-properties");
        if (!propsModalBody || !propsModalEl) {
            return;
        }

        const spinner = document.createElement("div");
        spinner.className = "text-center py-4";
        const spinIcon = document.createElement("span");
        spinIcon.className = "spinner-border spinner-border-sm me-2";
        spinner.append(spinIcon, document.createTextNode(__t("Loading...")));
        propsModalBody.replaceChildren(spinner);

        const modal = globalThis.bootstrap?.Modal?.getOrCreateInstance(propsModalEl);
        modal?.show();

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/fields?module=${encodeURIComponent(targetModuleName)}`);
            const res = await resp.json();
            const fields = res?.data?.fields ?? [];
            const fieldsHtml = root.AmmonlyTemplateBuilderPropsModal?.renderModalFields(
                block, block.props || {}, fields, targetModuleName
            ) || "";
            setSanitizedHtml(propsModalBody, fieldsHtml);
        } catch {
            const fallbackHtml = root.AmmonlyTemplateBuilderPropsModal?.renderModalFields(
                block, block.props || {}, [], targetModuleName
            ) || "";
            setSanitizedHtml(propsModalBody, fallbackHtml);
        }
    }

    function attachPaletteAddListeners(rootEl, gridElement) {
        rootEl.querySelectorAll(".template-builder__block-item").forEach((btn) => {
            btn.addEventListener("click", () => {
                const type = btn.dataset.blockType || "rich_text_box";
                const meta = root.AmmonlyTemplateBuilderDefaults?.blockTypeeMeta[type]
                    || { defaultW: 12, defaultH: 2 };
                const newBlock = {
                    id: root.AmmonlyTemplateBuilderUi?.generateBlockId() || `blk_${Date.now()}`,
                    type,
                    w: meta.defaultW,
                    h: meta.defaultH,
                    props: {},
                };
                activeBlocks.push(newBlock);
                const widget = createWidgetElement(newBlock);
                grid.addWidget(widget, { w: newBlock.w, h: newBlock.h, autoPosition: true });
                document.dispatchEvent(new CustomEvent("template-builder:changed"));
            });
        });
    }

    function initTemplateBuilder() {
        const rootEl = document.querySelector(".template-builder");
        if (!rootEl || !globalThis.GridStack) {
            return;
        }

        const gridElement = rootEl.querySelector(".grid-stack");
        if (!gridElement) {
            return;
        }

        const blocksInput = /** @type {HTMLInputElement|null} */ (
            document.getElementById("template-blocks-json-input")
        );
        const bodyInput = /** @type {HTMLInputElement|null} */ (
            document.getElementById("template-body-html-input")
        );
        const orientationInput = /** @type {HTMLInputElement|null} */ (
            document.getElementById("template-page-orientation-input")
        );
        const targetModuleInput = /** @type {HTMLInputElement|null} */ (
            document.getElementById("template-target-module-input")
        );
        const a4Sheet = rootEl.querySelector(".template-builder__a4-sheet");
        const targetModuleName = targetModuleInput?.value || "tickets";

        grid = globalThis.GridStack.init({
            column: 12,
            cellHeight: 52,
            margin: 4,
            animate: true,
            float: false,
            draggable: { handle: ".template-builder__block-drag-handle" },
            resizable: { handles: "e,se,s,sw,w" },
        }, gridElement);

        try {
            const rawVal = blocksInput?.value?.trim() || "[]";
            const parsed = JSON.parse(rawVal);
            if (Array.isArray(parsed)) {
                activeBlocks = parsed;
            } else if (parsed && Array.isArray(parsed.blocks)) {
                activeBlocks = parsed.blocks;
                if (parsed.scope) {
                    activeScope = parsed.scope;
                }
            } else {
                activeBlocks = [];
            }
        } catch {
            activeBlocks = [];
        }

        if (activeBlocks.length === 0) {
            activeBlocks = root.AmmonlyTemplateBuilderDefaults?.defaultRecordBlocks || [];
        }

        populateGrid(gridElement);
        syncOutputs(blocksInput, bodyInput);

        grid.on("change", () => syncOutputs(blocksInput, bodyInput));
        document.addEventListener("template-builder:changed", () => syncOutputs(blocksInput, bodyInput));

        gridElement.addEventListener("click", (evt) => {
            handleBlockClickDelegation(evt, gridElement, targetModuleName);
        });

        document.getElementById("btn-apply-block-props")?.addEventListener("click", () => {
            if (!activeConfigBlockId) {
                return;
            }
            const block = activeBlocks.find((b) => b.id === activeConfigBlockId);
            if (!block) {
                return;
            }
            const newProps = root.AmmonlyTemplateBuilderPropsModal?.collectPropsFromModal?.() || {};
            block.props = Object.assign(block.props || {}, newProps);
            const widgetEl = gridElement.querySelector(`[data-block-id="${activeConfigBlockId}"]`);
            const bodyEl = widgetEl?.querySelector(".template-builder__wysiwyg-body");
            if (bodyEl) {
                const wysiwygContent = root.AmmonlyTemplateBuilderWysiwyg?.renderBlockWysiwyg(block) || "";
                setSanitizedHtml(bodyEl, wysiwygContent);
            }
            syncOutputs(blocksInput, bodyInput);
            const propsModalEl = document.getElementById("modal-block-properties");
            const modalInst = globalThis.bootstrap?.Modal?.getInstance(propsModalEl);
            modalInst?.hide();
        });

        attachPaletteAddListeners(rootEl, gridElement);
        root.AmmonlyTemplateBuilderUi?.setupOrientationHandlers(
            orientationInput, null, a4Sheet, null, grid
        );
        const fullscreenBtn = document.getElementById("btn-toggle-fullscreen");
        root.AmmonlyTemplateBuilderUi?.setupFullscreenHandlers(rootEl, fullscreenBtn, grid);
        root.AmmonlyTemplateBuilderUi?.setupVariableClipboard();

        document.getElementById("btn-clear-canvas")?.addEventListener("click", async () => {
            if (await askConfirm(__t("Are you sure you want to remove all blocks from the canvas?"))) {
                grid.removeAll(true);
                activeBlocks = [];
                syncOutputs(blocksInput, bodyInput);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initTemplateBuilder);
    } else {
        initTemplateBuilder();
    }

    root.AmmonlyTemplateBuilder = Object.freeze({
        initTemplateBuilder,
        getGrid: () => grid,
        getActiveBlocks: () => activeBlocks,
    });
})(globalThis);
