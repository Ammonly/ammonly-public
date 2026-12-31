/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * TreeSelect UiType Interactive Component.
 * Integrates TreeselectJS with Ammonly form engine and HTMX dynamic swaps.
 *
 * @package Ammonly
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    /**
     * Resolves hierarchy options tree from dataset, returning an empty array when unconfigured.
     *
     * @param {HTMLElement} wrapper Wrapper element.
     * @returns {Array<Object>} Hierarchy options.
     */
    function resolveTreeOptions(wrapper) {
        const rawOptions = wrapper?.dataset?.treeOptions;
        if (!rawOptions || rawOptions.trim() === "" || rawOptions.trim() === "[]") {
            return [];
        }
        try {
            const parsed = JSON.parse(rawOptions);
            return Array.isArray(parsed) ? parsed : [];
        } catch (err) {
            console.warn("Invalid tree options JSON:", err);
            return [];
        }
    }

    /**
     * Resolves initial selected keys array from backing hidden input.
     *
     * @param {HTMLInputElement} hiddenInput Backing input element.
     * @returns {Array<string>} Array of string identifiers.
     */
    function resolveInitialValues(hiddenInput) {
        const rawValue = hiddenInput.value?.trim();
        if (!rawValue) {
            return [];
        }
        try {
            const parsed = JSON.parse(rawValue);
            if (Array.isArray(parsed)) {
                return parsed.map(String);
            }
            if (parsed !== null && parsed !== undefined) {
                return [String(parsed)];
            }
        } catch (err) {
            console.warn("Invalid initial value JSON:", err);
            return [rawValue];
        }
        return [];
    }

    /**
     * Initializes a single TreeSelect wrapper element.
     *
     * @param {HTMLElement} wrapper The container element.
     */
    function initTreeSelectWrapper(wrapper) {
        if (!wrapper || wrapper.dataset.treeselectInitialized === "true") {
            return;
        }

        const TreeSelectClass = globalThis.Treeselect;
        if (typeof TreeSelectClass !== "function") {
            return;
        }

        const hiddenInput = wrapper.querySelector(".js-tree-select-input");
        const mountContainer = wrapper.querySelector(".js-tree-select-mount");
        if (!hiddenInput || !mountContainer) {
            return;
        }

        const options = resolveTreeOptions(wrapper);
        const initialValues = resolveInitialValues(hiddenInput);
        const isReadOnly = wrapper.dataset.readonly === "1";
        const placeholder = wrapper.dataset.placeholder || __t("Select categories...");

        try {
            const shouldAppendToBody = Boolean(wrapper.closest(".modal, .offcanvas, .grid-stack-item"));
            const treeselectInstance = new TreeSelectClass({
                parentHtmlContainer: mountContainer,
                value: initialValues,
                options: options,
                openLevel: 0,
                alwaysOpen: false,
                appendToBody: shouldAppendToBody,
                showTags: true,
                tagsCountText: __t("selected category"),
                clearable: !isReadOnly,
                searchable: !isReadOnly,
                placeholder: placeholder,
                grouped: true,
                isGroupedValue: false,
                disabled: isReadOnly,
                emptyText: __t("No matching categories..."),
                isSingleSelect: false,
                showCount: true,
                direction: "auto",
                expandSelected: true,
                isIndependentNodes: false,
                inputCallback: function (selectedValues) {
                    let valArr = [];
                    if (Array.isArray(selectedValues)) {
                        valArr = selectedValues;
                    } else if (selectedValues && Array.isArray(selectedValues.nodes)) {
                        valArr = selectedValues.nodes.map(function (node) {
                            return node.id || node.value;
                        });
                    }
                    hiddenInput.value = valArr.length > 0 ? JSON.stringify(valArr) : "";
                    hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
                }
            });

            wrapper._treeselectInstance = treeselectInstance;
            wrapper.dataset.treeselectInitialized = "true";
            const hasNested = !isReadOnly && options.some((o) => Array.isArray(o?.children) && o.children.length > 0);
            if (hasNested && !wrapper.querySelector(".js-tree-select-actions")) {
                mountTreeExpandCollapseBar(wrapper, mountContainer);
            }
        } catch (err) {
            console.error("TreeSelect initialization error:", err);
        }
    }

    function toggleAllTreeNodes(wrapper, mountContainer, shouldExpand) {
        const inst = wrapper._treeselectInstance;
        const listEl = inst?.srcElement?.querySelector?.(".treeselect-list")
            || mountContainer.querySelector(".treeselect-list")
            || document.querySelector(".treeselect-list");
        if (!listEl) return;
        const groups = listEl.querySelectorAll(".treeselect-list__item--group");
        groups.forEach((grp) => {
            const isClosed = grp.classList.contains("treeselect-list__item--closed");
            if ((shouldExpand && isClosed) || (!shouldExpand && !isClosed)) {
                grp.querySelector(".treeselect-list__item-icon")?.dispatchEvent(
                    new MouseEvent("mousedown", { bubbles: true })
                );
            }
        });
    }

    function mountTreeExpandCollapseBar(wrapper, mountContainer) {
        const bar = document.createElement("div");
        bar.className = "d-flex justify-content-end gap-2 mb-1 extra-small js-tree-select-actions";
        const mkBtn = (label, expand) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn btn-link btn-sm p-0 text-decoration-none extra-small";
            btn.textContent = label;
            btn.addEventListener("click", () => toggleAllTreeNodes(wrapper, mountContainer, expand));
            return btn;
        };
        bar.append(mkBtn(__t("Expand all"), true), mkBtn(__t("Collapse all"), false));
        wrapper.insertBefore(bar, mountContainer);
    }

    /**
     * Scans and initializes all TreeSelect components inside a given root.
     *
     * @param {HTMLElement|Document} root Container element or document.
     */
    function initializeAllTreeSelects(root) {
        const container = root || document;
        const elements = container.querySelectorAll(".js-tree-select-wrapper");
        elements.forEach(function (el) {
            initTreeSelectWrapper(el);
        });
    }

    /**
     * Disposes all active TreeSelect instances inside a container before HTMX removal.
     *
     * @param {Element|Document|null} root Container element being cleaned up.
     */
    function cleanupTreeSelects(root) {
        if (!root || typeof root.querySelectorAll !== "function") {
            return;
        }
        const wrappers = root.querySelectorAll(".js-tree-select-wrapper");
        wrappers.forEach(function (el) {
            try {
                if (el._treeselectInstance && typeof el._treeselectInstance.destroy === "function") {
                    el._treeselectInstance.destroy();
                }
                el._treeselectInstance = null;
                delete el.dataset.treeselectInitialized;
            } catch (err) {
                console.warn("TreeSelect cleanup warning:", err);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", function () {
            initializeAllTreeSelects(document);
        });
    } else {
        initializeAllTreeSelects(document);
    }

    document.addEventListener("htmx:beforeCleanupElement", function (event) {
        const target = event.detail?.elt || event.target;
        if (target) {
            cleanupTreeSelects(target);
        }
    });

    document.body.addEventListener("htmx:afterSwap", function (event) {
        if (event.detail?.target) {
            initializeAllTreeSelects(event.detail.target);
        }
    });

    document.body.addEventListener("htmx:afterOnLoad", function (event) {
        if (event.detail?.target) {
            initializeAllTreeSelects(event.detail.target);
        }
    });
})();
