/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file json-smart-editor.js
 * @description Interactive JSON Editor & Collapsible Tree Inspector for UIType 8002 (`json_display`):
 *              live syntax validation with line/column pinpointing, Format/Compact actions,
 *              bracket/quote auto-pairing, Escape-safe 2-space indentation, and XSS-safe DOM tree view.
 * @module EngineUiTypes/JsonSmartEditor
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const PAIRS = { "{": "}", "[": "]", '"': '"' };

    function computeLineCol(str, offset) {
        const safeOffset = Math.max(0, Math.min(str.length, offset));
        const head = str.slice(0, safeOffset);
        const lines = head.split("\n");
        return { line: lines.length, col: (lines.at(-1)?.length || 0) + 1 };
    }

    /** Validates JSON string and returns `{ valid, value, keyCount, error, line, col }`. */
    function validateJsonText(rawText) {
        const trimmed = String(rawText ?? "").trim();
        if (!trimmed) return { valid: true, value: null, keyCount: 0, error: "", line: 1, col: 1 };
        try {
            const parsed = JSON.parse(trimmed);
            let keyCount = 1;
            if (parsed && typeof parsed === "object") {
                keyCount = Array.isArray(parsed) ? parsed.length : Object.keys(parsed).length;
            }
            return { valid: true, value: parsed, keyCount, error: "", line: 1, col: 1 };
        } catch (err) {
            const msg = String(err?.message || "Invalid JSON");
            const posMatch = /position\s+(\d+)/i.exec(msg);
            const loc = posMatch ? computeLineCol(trimmed, Number(posMatch[1])) : { line: 1, col: 1 };
            return { valid: false, value: null, keyCount: 0, error: msg, line: loc.line, col: loc.col };
        }
    }

    function formatJsonText(rawText, indent = 2) {
        if (!String(rawText ?? "").trim()) return null;
        const res = validateJsonText(rawText);
        if (!res.valid) return null;
        return JSON.stringify(res.value, null, indent);
    }

    function createScalarBadge(val) {
        const span = document.createElement("span");
        if (val === null) {
            span.className = "text-secondary fst-italic font-monospace";
            span.textContent = "null";
        } else if (typeof val === "boolean") {
            span.className = "text-warning-emphasis fw-semibold font-monospace";
            span.textContent = String(val);
        } else if (typeof val === "number") {
            span.className = "text-info-emphasis font-monospace";
            span.textContent = String(val);
        } else {
            span.className = "text-success-emphasis font-monospace";
            span.textContent = `"${String(val)}"`;
        }
        return span;
    }

    /** Builds a collapsible XSS-safe DOM tree representing any parsed JSON structure. */
    function buildJsonTreeDom(value, keyLabel = null, depth = 0) {
        if (value === null || typeof value !== "object" || depth > 8) {
            const row = document.createElement("div");
            row.className = "py-0.5 ps-2 d-flex align-items-baseline gap-1 flex-wrap extra-small";
            if (keyLabel !== null) {
                const k = document.createElement("span");
                k.className = "text-primary-emphasis fw-semibold font-monospace";
                k.textContent = `${keyLabel}:`;
                row.appendChild(k);
            }
            row.appendChild(createScalarBadge(value));
            return row;
        }

        const isArr = Array.isArray(value);
        const entries = isArr ? value.map((v, idx) => [String(idx), v]) : Object.entries(value);
        const details = document.createElement("details");
        details.className = "ps-2 border-start border-secondary-subtle my-0.5";
        if (depth < 2) details.open = true;

        const summary = document.createElement("summary");
        summary.className = "cursor-pointer user-select-none extra-small font-monospace py-0.5";
        const title = keyLabel !== null ? `${keyLabel}: ` : "";
        const containerTag = isArr ? `[Array(${entries.length})]` : `{Object(${entries.length})}`;
        summary.textContent = `${title}${containerTag}`;
        details.appendChild(summary);

        entries.slice(0, 150).forEach(([k, v]) => {
            details.appendChild(buildJsonTreeDom(v, k, depth + 1));
        });
        return details;
    }

    function handleEditorKeydown(e, ta) {
        if (e.key === "Escape") {
            ta.dataset.tabArmed = "0";
            return;
        }
        if (e.key === "Tab" && ta.dataset.tabArmed !== "0") {
            e.preventDefault();
            const start = ta.selectionStart ?? 0;
            const end = ta.selectionEnd ?? start;
            ta.value = `${ta.value.slice(0, start)}  ${ta.value.slice(end)}`;
            ta.setSelectionRange?.(start + 2, start + 2);
            ta.dispatchEvent(new Event("input", { bubbles: true }));
            return;
        }
        if (PAIRS[e.key] && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const start = ta.selectionStart ?? 0;
            const end = ta.selectionEnd ?? start;
            if (e.key === '"' && ta.value[start] === '"') {
                e.preventDefault();
                ta.setSelectionRange?.(start + 1, start + 1);
                return;
            }
            const selected = ta.value.slice(start, end);
            e.preventDefault();
            ta.value = `${ta.value.slice(0, start)}${e.key}${selected}${PAIRS[e.key]}${ta.value.slice(end)}`;
            const nextPos = selected ? end + 2 : start + 1;
            ta.setSelectionRange?.(nextPos, nextPos);
            ta.dispatchEvent(new Event("input", { bubbles: true }));
        }
    }

    function setupJsonEditorComponent(wrapper) {
        if (!wrapper || wrapper.dataset?.amJsonReady === "1") return;
        wrapper.dataset.amJsonReady = "1";

        const ta = wrapper.querySelector?.(".engine-json-editor");
        const statusBadge = wrapper.querySelector?.(".js-json-status-badge");
        const treePane = wrapper.querySelector?.(".js-json-tree-pane");
        const btnFormat = wrapper.querySelector?.(".js-json-btn-format");
        const btnCompact = wrapper.querySelector?.(".js-json-btn-compact");
        const btnTree = wrapper.querySelector?.(".js-json-btn-tree");
        const btnCopy = wrapper.querySelector?.(".js-json-btn-copy");

        if (!ta && treePane) {
            const rawPre = wrapper.querySelector?.(".engine-json-viewer");
            const res = validateJsonText(rawPre?.textContent || "");
            if (res.valid && res.value !== null) {
                treePane.textContent = "";
                treePane.appendChild(buildJsonTreeDom(res.value));
                btnTree?.addEventListener("click", () => {
                    const showTree = treePane.classList.toggle("d-none") === false;
                    rawPre?.classList.toggle("d-none", showTree);
                });
            }
            return;
        }
        if (!ta) return;

        if (statusBadge) {
            statusBadge.setAttribute("role", "status");
            statusBadge.setAttribute("aria-live", "polite");
        }
        const refreshStatus = () => {
            const res = validateJsonText(ta.value);
            ta.classList.toggle("is-invalid", !res.valid);
            if (!statusBadge) return res;
            if (!ta.value.trim()) {
                statusBadge.className = "badge bg-secondary-subtle text-body-secondary border extra-small "
                    + "font-monospace js-json-status-badge";
                statusBadge.textContent = "JSON";
            } else if (res.valid) {
                statusBadge.className = "badge bg-success-subtle text-success-emphasis border border-success-subtle "
                    + "extra-small font-monospace js-json-status-badge";
                statusBadge.textContent = `✓ JSON (${res.keyCount})`;
            } else {
                statusBadge.className = "badge bg-danger-subtle text-danger-emphasis border border-danger-subtle "
                    + "extra-small font-monospace js-json-status-badge";
                statusBadge.textContent = `✕ ${__t("Line")} ${res.line}:${res.col}`;
            }
            if (treePane && !treePane.classList.contains("d-none") && res.valid && res.value !== null) {
                treePane.textContent = "";
                treePane.appendChild(buildJsonTreeDom(res.value));
            }
            return res;
        };

        ta.addEventListener("focus", () => { ta.dataset.tabArmed = "1"; });
        ta.addEventListener("keydown", (e) => handleEditorKeydown(e, ta));
        ta.addEventListener("input", refreshStatus);
        btnFormat?.addEventListener("click", () => {
            const pretty = formatJsonText(ta.value, 2);
            if (pretty !== null) { ta.value = pretty; ta.dispatchEvent(new Event("input", { bubbles: true })); }
        });
        btnCompact?.addEventListener("click", () => {
            const compact = formatJsonText(ta.value, 0);
            if (compact !== null) { ta.value = compact; ta.dispatchEvent(new Event("input", { bubbles: true })); }
        });
        btnTree?.addEventListener("click", () => {
            if (!treePane) return;
            const res = refreshStatus();
            if (!res.valid || !ta.value.trim()) return;
            const showTree = treePane.classList.toggle("d-none") === false;
            ta.classList.toggle("d-none", showTree);
            btnTree.classList.toggle("active", showTree);
            btnTree.setAttribute("aria-pressed", showTree ? "true" : "false");
            if (showTree) { treePane.textContent = ""; treePane.appendChild(buildJsonTreeDom(res.value)); }
        });
        btnCopy?.addEventListener("click", () => {
            globalThis.navigator?.clipboard?.writeText?.(ta.value);
        });
        refreshStatus();
    }

    function init(root = document) {
        (root || document).querySelectorAll?.(".js-am-json-component")?.forEach(setupJsonEditorComponent);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }

    globalThis.AmmonlyJsonSmartEditor = Object.freeze({
        init, validateJsonText, formatJsonText, buildJsonTreeDom,
    });
})();
