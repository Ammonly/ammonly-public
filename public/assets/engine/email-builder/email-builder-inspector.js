/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/email-builder/email-builder-inspector.js
 * @description Inspector panel rendering and property editing for selected email block.
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let activeState = null;
    let activeRenderCanvas = null;
    let activeSyncInputs = null;

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };

    function resolveState(passedState) {
        if (passedState && typeof passedState === "object") {
            activeState = passedState;
        }
        return activeState;
    }

    function renderPrimaryBlockFieldsHtml(blockType, props) {
        if (blockType === "email_heading") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Heading text")}</label>
                    <input type="text" class="form-control form-control-sm inspector-prop"
                           data-prop="text" value="${escapeHtml(props.text || "")}">
                </div>
                <div class="mb-2">
                    <label class="form-label">${__t("Text color")}</label>
                    <input type="color" class="form-control form-control-color inspector-prop"
                           data-prop="color" value="${escapeHtml(props.color || "#1e293b")}">
                </div>`;
        }
        if (blockType === "email_paragraph") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Message content (HTML / Variables)")}</label>
                    <textarea class="form-control form-control-sm font-monospace inspector-prop"
                              data-prop="content" rows="6">${escapeHtml(props.content || "")}</textarea>
                    <div class="form-text small">${__t("Click a tag below to insert a variable.")}</div>
                </div>`;
        }
        if (blockType === "email_cta_button") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Button label")}</label>
                    <input type="text" class="form-control form-control-sm inspector-prop"
                           data-prop="text" value="${escapeHtml(props.text || "")}">
                </div>
                <div class="mb-2">
                    <label class="form-label">${__t("Target URL (URL / Variable)")}</label>
                    <input type="text" class="form-control form-control-sm font-monospace inspector-prop"
                           data-prop="url" value="${escapeHtml(props.url || "")}">
                </div>
                <div class="mb-2">
                    <label class="form-label">${__t("Button background color")}</label>
                    <input type="color" class="form-control form-control-color inspector-prop"
                           data-prop="background_color" value="${escapeHtml(props.background_color || "#206bc4")}">
                </div>`;
        }
        return renderSecondaryBlockFieldsHtml(blockType, props);
    }

    function renderSecondaryBlockFieldsHtml(blockType, props) {
        if (blockType === "email_callout_box") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Callout title")}</label>
                    <input type="text" class="form-control form-control-sm inspector-prop"
                           data-prop="title" value="${escapeHtml(props.title || "")}">
                </div>
                <div class="mb-2">
                    <label class="form-label">${__t("Callout content")}</label>
                    <textarea class="form-control form-control-sm inspector-prop"
                              data-prop="content" rows="4">${escapeHtml(props.content || "")}</textarea>
                </div>`;
        }
        if (blockType === "email_preheader") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Preview text (Preheader)")}</label>
                    <textarea class="form-control form-control-sm inspector-prop"
                              data-prop="text" rows="3">${escapeHtml(props.text || "")}</textarea>
                </div>`;
        }
        if (blockType === "email_header_logo") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("App / Company name")}</label>
                    <input type="text" class="form-control form-control-sm inspector-prop"
                           data-prop="app_name" value="${escapeHtml(props.app_name || "Ammonly")}">
                </div>`;
        }
        if (blockType === "email_spacer") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Spacer height (px)")}</label>
                    <input type="number" class="form-control form-control-sm inspector-prop"
                           data-prop="height" min="8" max="100" value="${Number.parseInt(props.height || 24, 10)}">
                </div>`;
        }
        if (blockType === "email_footer_unsubscribe") {
            return `
                <div class="mb-2">
                    <label class="form-label">${__t("Company name / Footer")}</label>
                    <input type="text" class="form-control form-control-sm inspector-prop"
                           data-prop="company_name" value="${escapeHtml(props.company_name || "Ammonly")}">
                </div>
                <div class="mb-2">
                    <label class="form-label">${__t("Legal and informational notice")}</label>
                    <textarea class="form-control form-control-sm inspector-prop"
                              data-prop="notice_text" rows="4">${escapeHtml(props.notice_text || "")}</textarea>
                </div>`;
        }
        return "";
    }

    function buildVariablesFooterHtml() {
        return `
            <div class="mt-4 pt-3 border-top">
                <label class="form-label small text-muted text-uppercase fw-bold">
                    ${__t("Quick email variables")}
                </label>
                <div class="d-flex flex-wrap gap-1">
                    <span class="variable-chip" data-var="{{ app_name }}">app_name</span>
                    <span class="variable-chip" data-var="{{ user_name }}">user_name</span>
                    <span class="variable-chip" data-var="{{ reset_url }}">reset_url</span>
                    <span class="variable-chip" data-var="{{ token_lifetime_minutes }}">token_lifetime_minutes</span>
                    <span class="variable-chip" data-var="{{ expires_at }}">expires_at</span>
                    <span class="variable-chip" data-var="{{ ip_address }}">ip_address</span>
                </div>
            </div>`;
    }

    function renderInspector(stateArg, onRenderCanvas, onSyncInputs) {
        const state = resolveState(stateArg);
        if (typeof onRenderCanvas === "function") {
            activeRenderCanvas = onRenderCanvas;
        }
        if (typeof onSyncInputs === "function") {
            activeSyncInputs = onSyncInputs;
        }

        const headerEl = document.getElementById("email-inspector-title");
        const bodyEl = document.getElementById("email-inspector-body");
        if (!bodyEl || !state || !Array.isArray(state.blocks)) {
            return;
        }

        const dom = globalThis.AmmonlyDom;
        const block = state.blocks.find((b) => b.id === state.selectedBlockId);
        if (!block) {
            if (headerEl) {
                headerEl.textContent = __t("Block properties");
            }
            dom.setChildren(bodyEl, [
                dom.el("div", "email-inspector-empty", [
                    dom.icon("bi bi-sliders"),
                    dom.el("div", "fw-semibold mb-1", [__t("Select block")]),
                    dom.el("small", "text-secondary", [__t("Click an element on the canvas to edit parameters.")]),
                ]),
            ]);
            return;
        }

        const definitions = state.definitions || {};
        const def = definitions[block.type] || { label: block.type };
        if (headerEl) {
            headerEl.textContent = def.label;
        }

        dom.setSanitizedHtml(
            bodyEl,
            renderPrimaryBlockFieldsHtml(block.type, block.props || {}) + buildVariablesFooterHtml()
        );
    }

    function updateInspectorBlockProperty(ctx, propName, propValue) {
        const state = ctx?.state || activeState;
        const renderFn = ctx?.renderCanvasFn || activeRenderCanvas;
        const syncFn = ctx?.syncHiddenInputsFn || activeSyncInputs;
        if (!state || !Array.isArray(state.blocks)) {
            return;
        }
        const block = state.blocks.find((b) => b.id === state.selectedBlockId);
        if (!block) {
            return;
        }
        block.props = block.props || {};
        block.props[propName] = propValue;
        const blockEl = document.querySelector(`[data-block-id="${block.id}"] .email-canvas-block__content`);
        const previewFn = globalThis.AmmonlyEmailRenderers?.renderBlockPreviewHtml;
        if (blockEl && typeof previewFn === "function") {
            globalThis.AmmonlyDom.setSanitizedHtml(blockEl, previewFn(block));
        } else if (typeof renderFn === "function") {
            renderFn();
        }
        if (typeof syncFn === "function") {
            syncFn();
        }
    }

    function bindInspectorEvents(stateArg, renderCanvasFn, syncHiddenInputsFn) {
        const state = resolveState(stateArg);
        if (typeof renderCanvasFn === "function") {
            activeRenderCanvas = renderCanvasFn;
        }
        if (typeof syncHiddenInputsFn === "function") {
            activeSyncInputs = syncHiddenInputsFn;
        }

        const bodyEl = document.getElementById("email-inspector-body");
        if (!bodyEl) {
            return;
        }
        bodyEl._emailInspectorCtx = { state, renderCanvasFn, syncHiddenInputsFn };
        if (bodyEl.dataset?.inspectorBound === "1") {
            return;
        }
        if (bodyEl.dataset) {
            bodyEl.dataset.inspectorBound = "1";
        }

        bodyEl.addEventListener("input", (evt) => {
            const target = evt.target;
            const propName = target?.classList?.contains("inspector-prop") ? target.dataset?.prop : "";
            if (propName) {
                updateInspectorBlockProperty(bodyEl._emailInspectorCtx, propName, target.value);
            }
        });

        bodyEl.addEventListener("click", (evt) => {
            const chip = evt.target?.closest?.(".variable-chip");
            const varTag = chip ? chip.getAttribute?.("data-var") : "";
            const activeInput = varTag ? bodyEl.querySelector("textarea, input[type='text']") : null;
            if (activeInput) {
                const start = activeInput.selectionStart ?? activeInput.value.length;
                const end = activeInput.selectionEnd ?? activeInput.value.length;
                const val = activeInput.value;
                activeInput.value = val.substring(0, start) + varTag + val.substring(end);
                activeInput.dispatchEvent(new Event("input", { bubbles: true }));
                activeInput.focus?.();
            }
        });
    }

    globalThis.AmmonlyEmailInspector = {
        renderInspector,
        bindInspectorEvents,
    };
})();
