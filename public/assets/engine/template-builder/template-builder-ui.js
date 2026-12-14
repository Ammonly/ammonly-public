/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Template Builder - UI Interactivity & Tooling.
 *
 * Handles A4 sheet portrait/landscape orientation, fullscreen canvas toggle,
 * palette accordion groups, palette block live filtering, variables modal, and JSON import/export.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function generateBlockId() {
        const randomArr = new Uint32Array(2);
        crypto.getRandomValues(randomArr);
        return "blk_" + randomArr[0].toString(36) + randomArr[1].toString(36);
    }

    function applySheetOrientation(val, a4Sheet, previewFrame, grid) {
        if (!a4Sheet) {
            return;
        }
        if (val === "landscape") {
            a4Sheet.classList.add("is-landscape");
            if (previewFrame) {
                previewFrame.classList.add("template-builder__preview-frame--landscape");
            }
        } else {
            a4Sheet.classList.remove("is-landscape");
            if (previewFrame) {
                previewFrame.classList.remove("template-builder__preview-frame--landscape");
            }
        }
        setTimeout(() => grid?.cellHeight?.("auto"), 50);
    }

    function setupOrientationHandlers(orientationInput, formOrientationField, a4Sheet, previewFrame, grid) {
        function apply(val) {
            applySheetOrientation(val, a4Sheet, previewFrame, grid);
        }

        const initialVal = orientationInput?.value || formOrientationField?.value || "portrait";
        apply(initialVal);

        document.querySelectorAll('input[name="page_orientation_radio"]').forEach((radio) => {
            radio.addEventListener("change", (e) => {
                const val = e.target.value;
                if (orientationInput) {
                    orientationInput.value = val;
                }
                if (formOrientationField) {
                    formOrientationField.value = val;
                }
                apply(val);
            });
        });

        return apply;
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function setupFullscreenHandlers(rootEl, btnToggleFs, grid) {
        if (!btnToggleFs) {
            return;
        }

        function toggleFullscreen(forceState) {
            const isFs = typeof forceState === "boolean"
                ? forceState
                : !rootEl.classList.contains("is-fullscreen");
            rootEl.classList.toggle("is-fullscreen", isFs);
            btnToggleFs.classList.toggle("active", isFs);

            const icon = btnToggleFs.querySelector("i");
            if (icon) {
                icon.className = isFs ? "bi bi-fullscreen-exit" : "bi bi-arrows-fullscreen";
            }
            setTimeout(() => grid?.cellHeight?.("auto"), 150);
        }

        btnToggleFs.addEventListener("click", () => toggleFullscreen());
        const scopeId = rootEl?.id ? `template_builder_fs_${rootEl.id}` : "template_builder_fullscreen";
        registerScopedKeydown(scopeId, (e) => {
            if (e.key === "Escape" && rootEl.classList.contains("is-fullscreen")) {
                toggleFullscreen(false);
                return true;
            }
            return false;
        });
    }

    function setupJsonExportImport(cfg) {
        if (cfg.btnExportJson) {
            cfg.btnExportJson.addEventListener("click", () => {
                const payload = {
                    version: "2.0",
                    layout: "a4_grid_12",
                    scope: cfg.activeScope,
                    blocks: cfg.getActiveBlocks(),
                };
                const blob = new Blob([JSON.stringify(payload, null, 2)], { type: "application/json" });
                const url = URL.createObjectURL(blob);
                const a = document.createElement("a");
                a.href = url;
                a.download = `template_layout_${cfg.activeScope}_${Date.now()}.json`;
                a.click();
                URL.revokeObjectURL(url);
            });
        }

        if (cfg.inputImportJson) {
            cfg.inputImportJson.addEventListener("change", async (e) => {
                const file = e.target?.files?.[0];
                if (!file) {
                    return;
                }
                try {
                    const text = await file.text();
                    const parsed = JSON.parse(text);
                    if (Array.isArray(parsed.blocks)) {
                        cfg.onImportSuccess(parsed.blocks, parsed.scope);
                    }
                } catch (err) {
                    (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                        "danger",
                        `${__t("Failed to import JSON file:")} ${err.message}`
                    );
                } finally {
                    e.target.value = "";
                }
            });
        }
    }

    function checkPaletteItemMatches(item, query) {
        if (!query) {
            return true;
        }
        const blockName = item.querySelector(".template-builder__block-name");
        const nameText = blockName?.textContent?.toLowerCase() ?? "";
        const searchTerms = (item.dataset.searchTerms || "").toLowerCase();
        const blockType = (item.dataset.blockType || "").toLowerCase();
        return nameText.includes(query) || searchTerms.includes(query) || blockType.includes(query);
    }

    function filterPaletteGroup(group, scope, query) {
        const groupScope = group.dataset.paletteScope;
        if (groupScope && groupScope !== "all" && groupScope !== scope) {
            group.style.display = "none";
            return 0;
        }

        const items = group.querySelectorAll(".template-builder__block-item");
        let visibleCount = 0;
        items.forEach((item) => {
            const matches = checkPaletteItemMatches(item, query);
            item.style.display = matches ? "" : "none";
            if (matches) {
                visibleCount++;
            }
        });

        group.style.display = visibleCount > 0 ? "" : "none";
        return visibleCount;
    }

    function setupPaletteAccordion(rootEl) {
        const groupHeaders = rootEl.querySelectorAll(".template-builder__palette-group-header");
        groupHeaders.forEach((hdr) => {
            hdr.addEventListener("click", () => {
                const group = hdr.closest(".template-builder__palette-group");
                if (group) {
                    group.classList.toggle("is-collapsed");
                }
            });
        });
    }

    function setupVariableClipboard() {
        document.addEventListener("click", (evt) => {
            const codeEl = evt.target.closest(".template-builder__variable-code");
            if (!codeEl) {
                return;
            }
            const token = codeEl.textContent?.trim();
            if (token && navigator.clipboard) {
                navigator.clipboard.writeText(token).then(() => {
                    const origBg = codeEl.style.backgroundColor;
                    codeEl.style.backgroundColor = "#2fb344";
                    codeEl.style.color = "#ffffff";
                    setTimeout(() => {
                        codeEl.style.backgroundColor = origBg;
                        codeEl.style.color = "";
                    }, 800);
                });
            }
        });
    }

    root.AmmonlyTemplateBuilderUi = Object.freeze({
        generateBlockId,
        setupOrientationHandlers,
        setupFullscreenHandlers,
        setupJsonExportImport,
        filterPaletteGroup,
        setupPaletteAccordion,
        setupVariableClipboard,
    });
})(globalThis);
