/**
 * Modular Email Template Visual Builder Client Script
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const STATE = {
        blocks: [],
        selectedBlockId: null,
        isMobileView: false,
        definitions: {},
    };

    function generateId() {
        const arr = new Uint8Array(4);
        globalThis.crypto.getRandomValues(arr);
        const hex = Array.from(arr, (b) => b.toString(16).padStart(2, "0")).join("");
        return "eml_" + hex;
    }

    function init() {
        const appEl = document.getElementById("email-builder-app");
        if (!appEl) {
            return;
        }

        loadInitialData();
        bindToolbarEvents();
        bindPaletteEvents();
        bindInspectorEvents();
        renderCanvas();
        if (typeof renderInspector === "function") {
            renderInspector();
        }
    }

    function loadInitialData() {
        const dataScript = document.getElementById("email-initial-blocks-data");
        if (dataScript?.textContent) {
            try {
                const parsed = JSON.parse(dataScript.textContent.trim());
                if (Array.isArray(parsed)) {
                    STATE.blocks = parsed;
                } else if (parsed && Array.isArray(parsed.blocks)) {
                    STATE.blocks = parsed.blocks;
                }
            } catch (err) {
                console.error("Failed to parse initial email blocks:", err);
            }
        }

        const defScript = document.getElementById("email-block-definitions");
        if (defScript?.textContent) {
            try {
                STATE.definitions = JSON.parse(defScript.textContent.trim()) || {};
            } catch (err) {
                console.error("Failed to parse email block definitions:", err);
            }
        }

        if (STATE.blocks.length > 0) {
            STATE.selectedBlockId = STATE.blocks[0].id;
        }
    }

    function bindViewportButtons() {
        const btnDesktop = document.getElementById("btn-view-desktop");
        const btnMobile = document.getElementById("btn-view-mobile");
        const frame = document.getElementById("email-canvas-frame");
        if (!btnDesktop || !btnMobile || !frame) {
            return;
        }

        btnDesktop.addEventListener("click", () => {
            STATE.isMobileView = false;
            btnDesktop.classList.add("active");
            btnMobile.classList.remove("active");
            frame.classList.remove("is-mobile");
        });

        btnMobile.addEventListener("click", () => {
            STATE.isMobileView = true;
            btnMobile.classList.add("active");
            btnDesktop.classList.remove("active");
            frame.classList.add("is-mobile");
        });
    }

    function exportEmailBlocksJson() {
        syncHiddenInputs();
        const jsonStr = JSON.stringify({ blocks: STATE.blocks }, null, 2);
        const blob = new Blob([jsonStr], { type: "application/json" });
        const url = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = url;
        a.download = "email_template_blocks.json";
        a.click();
        URL.revokeObjectURL(url);
    }

    async function importEmailBlocksJson(evt) {
        const file = evt.target.files?.[0];
        if (!file) {
            return;
        }
        try {
            const text = await file.text();
            const parsed = JSON.parse(text);
            const list = Array.isArray(parsed) ? parsed : (parsed.blocks || []);
            if (Array.isArray(list) && list.length > 0) {
                STATE.blocks = list;
                STATE.selectedBlockId = list[0].id;
                renderCanvas();
                renderInspector();
                syncHiddenInputs();
            }
        } catch (err) {
            const msg = `${__t("Error reading JSON file:")} ${err.message}`;
            if (globalThis.AmmonlyUtils?.showToast) {
                globalThis.AmmonlyUtils.showToast("danger", msg);
            } else if (typeof globalThis.showToast === "function") {
                globalThis.showToast("danger", msg);
            }
        }
    }

    function bindToolbarEvents() {
        bindViewportButtons();

        document.getElementById("btn-clear-canvas")?.addEventListener("click", async () => {
            if (await askConfirm(__t("Are you sure you want to remove all blocks from the template?"))) {
                STATE.blocks = [];
                STATE.selectedBlockId = null;
                renderCanvas();
                renderInspector();
                syncHiddenInputs();
            }
        });

        const btnSave = document.getElementById("btn-save-email-template");
        const form = document.getElementById("email-builder-form");
        if (btnSave && form) {
            btnSave.addEventListener("click", (evt) => {
                evt.preventDefault();
                syncHiddenInputs();
                form.submit();
            });
        }

        document.getElementById("btn-export-json")?.addEventListener("click", exportEmailBlocksJson);
        document.getElementById("input-import-json")?.addEventListener("change", importEmailBlocksJson);
    }

    function bindPaletteEvents() {
        document.querySelectorAll(".email-block-item").forEach((btn) => {
            btn.addEventListener("click", () => {
                const type = btn.dataset.blockType;
                if (!type) {
                    return;
                }
                addBlockFromPalette(type);
            });
        });
    }

    function addBlockFromPalette(type) {
        const def = STATE.definitions[type] || {};
        const defaultProps = def.defaultProps ? structuredClone(def.defaultProps) : {};

        const newBlock = {
            id: generateId(),
            type: type,
            sort: (STATE.blocks.length + 1) * 10,
            props: defaultProps,
            children: [],
            styles: {},
        };

        STATE.blocks.push(newBlock);
        STATE.selectedBlockId = newBlock.id;
        renderCanvas();
        renderInspector();
        syncHiddenInputs();

        const newEl = document.querySelector(`[data-block-id="${newBlock.id}"]`);
        newEl?.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }

    function renderCanvas() {
        const container = document.getElementById("email-blocks-canvas");
        if (!container) {
            return;
        }

        clearDomNode(container);

        if (STATE.blocks.length === 0) {
            container.innerHTML = `
                <div class="email-canvas-empty">
                    <i class="bi bi-inbox"></i>
                    <p class="mb-1 fw-bold">${__t("Template is empty")}</p>
                    <small>${__t("Click blocks in the left panel to add email content.")}</small>
                </div>
            `;
            return;
        }

        STATE.blocks.forEach((block, idx) => {
            const blockEl = document.createElement("div");
            blockEl.className = "email-canvas-block" + (block.id === STATE.selectedBlockId ? " is-selected" : "");
            blockEl.dataset.blockId = block.id;

            const controlsEl = document.createElement("div");
            controlsEl.className = "email-canvas-block__controls";

            const btnUp = document.createElement("button");
            btnUp.type = "button";
            btnUp.className = "email-canvas-block__btn";
            btnUp.title = __t("Move up");
            btnUp.innerHTML = '<i class="bi bi-arrow-up"></i>';
            btnUp.disabled = idx === 0;
            btnUp.addEventListener("click", (e) => {
                e.stopPropagation();
                moveBlock(idx, idx - 1);
            });

            const btnDown = document.createElement("button");
            btnDown.type = "button";
            btnDown.className = "email-canvas-block__btn";
            btnDown.title = __t("Move down");
            btnDown.innerHTML = '<i class="bi bi-arrow-down"></i>';
            btnDown.disabled = idx === STATE.blocks.length - 1;
            btnDown.addEventListener("click", (e) => {
                e.stopPropagation();
                moveBlock(idx, idx + 1);
            });

            const btnDel = document.createElement("button");
            btnDel.type = "button";
            btnDel.className = "email-canvas-block__btn btn-del";
            btnDel.title = __t("Delete block");
            btnDel.innerHTML = '<i class="bi bi-trash"></i>';
            btnDel.addEventListener("click", (e) => {
                e.stopPropagation();
                deleteBlock(block.id);
            });

            controlsEl.appendChild(btnUp);
            controlsEl.appendChild(btnDown);
            controlsEl.appendChild(btnDel);

            const contentEl = document.createElement("div");
            contentEl.className = "email-canvas-block__content";
            contentEl.innerHTML = renderBlockPreviewHtml(block);

            blockEl.appendChild(controlsEl);
            blockEl.appendChild(contentEl);

            blockEl.addEventListener("click", () => {
                selectBlock(block.id, blockEl);
            });

            container.appendChild(blockEl);
        });
    }

    function selectBlock(blockId, blockEl) {
        STATE.selectedBlockId = blockId;
        const allBlocks = document.querySelectorAll(".email-canvas-block");
        for (const el of allBlocks) {
            el.classList.remove("is-selected");
        }
        blockEl?.classList.add("is-selected");
        renderInspector();
    }

    function moveBlock(fromIdx, toIdx) {
        if (toIdx < 0 || toIdx >= STATE.blocks.length) {
            return;
        }
        const item = STATE.blocks.splice(fromIdx, 1)[0];
        STATE.blocks.splice(toIdx, 0, item);
        STATE.blocks.forEach((b, idx) => {
            b.sort = (idx + 1) * 10;
        });
        renderCanvas();
        syncHiddenInputs();
    }

    function deleteBlock(id) {
        STATE.blocks = STATE.blocks.filter((b) => b.id !== id);
        if (STATE.selectedBlockId === id) {
            STATE.selectedBlockId = STATE.blocks.length > 0 ? STATE.blocks[0].id : null;
        }
        renderCanvas();
        renderInspector();
        syncHiddenInputs();
    }

    function renderBlockPreviewHtml(block) {
        if (globalThis.AmmonlyEmailRenderers) {
            return globalThis.AmmonlyEmailRenderers.renderBlockPreviewHtml(block);
        }
        return "";
    }

    function renderInspector() {
        globalThis.AmmonlyEmailInspector?.renderInspector(STATE, renderCanvas, syncHiddenInputs);
    }

    function bindInspectorEvents() {
        globalThis.AmmonlyEmailInspector?.bindInspectorEvents(STATE, renderCanvas, syncHiddenInputs);
    }
    function syncHiddenInputs() {
        const jsonInput = document.getElementById("email-blocks-json-input");
        if (jsonInput) {
            jsonInput.value = JSON.stringify({ blocks: STATE.blocks });
        }
    }

    globalThis.AmmonlyEmailBuilder = {
        init,
        getState: () => STATE,
        renderCanvas,
        renderInspector,
        syncHiddenInputs,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
