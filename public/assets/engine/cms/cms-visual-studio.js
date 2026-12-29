/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-visual-studio.js
 * @description 8/12 Visual HTML Studio controller for Plugins (`layout_widgets`), CMS Pages (`cms_pages`),
 *   and Categories (`categories` / `cms_categories`). Handles WYSIWYG formatting, safe HTML sanitization,
 *   snippet & token insertion, responsive live preview, form sync (create/edit), and direct API save (detail).
 */
(function () {
    const SAFE_URL_PROTOCOLS = ["http:", "https:", "mailto:", "tel:"];
    const VIEWPORT_CLASSES = ["cms-viewport--desktop", "cms-viewport--tablet", "cms-viewport--mobile"];

    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    function isSafeUrl(raw) {
        const val = String(raw || "").trim();
        if (val === "" || val.startsWith("//") || val.startsWith("\\")) return false;
        if (val.startsWith("/") || val.startsWith("#")) return true;
        try { return SAFE_URL_PROTOCOLS.includes(new URL(val, "https://localhost").protocol); } catch { return false; }
    }
    function setSafeHtml(target, rawHtml) {
        if (!target) return;
        const fn = globalThis.AmmonlyEditorSync?.setSanitizedHtml || globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml;
        if (fn) fn(target, rawHtml); else target.textContent = String(rawHtml || "");
    }
    function sanitizeHtml(rawHtml) {
        const fn = globalThis.AmmonlyEditorSync?.sanitizeRichHtml || globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml;
        return fn ? fn(rawHtml) : String(rawHtml || "");
    }

    function buildApiUrl(root) {
        const mod = root.dataset.module || "";
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        const rawPath = `/api/v1/engine/${encodeURIComponent(mod)}/${id}`;
        let b = String(root.dataset.basePath || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        if (b) return rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    }

    function mergeParamsJsonWithHtml(rawJson, html) {
        let obj = {};
        try {
            const parsed = JSON.parse(String(rawJson || "{}"));
            if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) obj = parsed;
        } catch {
            obj = {};
        }
        obj.html = html;
        return JSON.stringify(obj);
    }

    function insertHtmlAtCaret(surface, snippetHtml) {
        if (!surface) return;
        surface.focus();
        const clean = sanitizeHtml(snippetHtml);
        if (typeof document.execCommand === "function") {
            try {
                document.execCommand("insertHTML", false, clean);
                return;
            } catch (err) {
                globalThis.console?.debug?.("insertHTML fallback:", err);
            }
        }
        const wrapper = document.createElement("div");
        setSafeHtml(wrapper, clean);
        while (wrapper.firstChild) {
            surface.appendChild(wrapper.firstChild);
        }
    }

    function syncBackingFormInputs(root, html) {
        const fieldKey = root.dataset.fieldKey || "content";
        const form = document.getElementById("record-form");
        if (!form) return;
        const backing = form.querySelector(`#field-${fieldKey}, [name="${fieldKey}"]`);
        if (backing && "value" in backing) {
            backing.value = html;
            backing.dispatchEvent(new Event("input", { bubbles: true }));
            backing.dispatchEvent(new Event("change", { bubbles: true }));
        }
        if (root.dataset.syncParamsHtml !== "1") return;
        const paramsField = form.querySelector('#field-params_json, [name="params_json"]');
        if (paramsField && "value" in paramsField) {
            paramsField.value = mergeParamsJsonWithHtml(paramsField.value, html);
            paramsField.dispatchEvent(new Event("change", { bubbles: true }));
        }
    }

    function updateMetrics(root, surface) {
        const el = root.querySelector(".js-studio-metrics");
        if (!el || !surface) return;
        const text = (surface.innerText || surface.textContent || "").trim();
        const words = text === "" ? 0 : text.split(/\s+/).length;
        const mins = Math.max(1, Math.ceil(words / 200));
        el.textContent = words > 0
            ? `${words} ${t("words", "words")} · ~${mins} min`
            : `0 ${t("words", "words")}`;
    }

    function insertDialogLink(surface, onMutate) {
        globalThis.AmmonlyEditorMediaDialogs?.openUrlDialog?.(
            { title: t("Insert Link", "Insert Link"), label: t("Target URL", "Target URL") },
            (url, showError) => {
                if (!isSafeUrl(url)) {
                    showError(t("Invalid URL. Use https:// or a relative /path...", "Invalid URL."));
                    return false;
                }
                if (typeof document.execCommand === "function") {
                    surface.focus();
                    document.execCommand("createLink", false, url.trim());
                    onMutate();
                }
                return true;
            }
        );
    }

    function insertDialogImage(surface, onMutate) {
        globalThis.AmmonlyEditorMediaDialogs?.openUrlDialog?.(
            { title: t("Insert Image", "Insert Image"), label: t("Image URL", "Image URL"), initialValue: "/assets/" },
            (src, showError) => {
                if (!isSafeUrl(src)) {
                    showError(t("Invalid image URL.", "Invalid image URL."));
                    return false;
                }
                const cleanSrc = src.trim();
                const safeSrc = globalThis.AmmonlyUtils?.escapeHtml
                    ? globalThis.AmmonlyUtils.escapeHtml(cleanSrc)
                    : encodeURI(cleanSrc);
                insertHtmlAtCaret(surface, `<img src="${safeSrc}" alt="" class="img-fluid rounded my-2">`);
                onMutate();
                return true;
            }
        );
    }

    function insertTableGrid(surface, btn, onMutate) {
        const rows = Math.max(1, Math.min(8, Number.parseInt(btn.dataset.rows || "2", 10)));
        const cols = Math.max(1, Math.min(8, Number.parseInt(btn.dataset.cols || "2", 10)));
        const body = `<tr>${"<td>&nbsp;</td>".repeat(cols)}</tr>`.repeat(rows);
        insertHtmlAtCaret(surface, `<table class="table table-bordered my-2"><tbody>${body}</tbody></table>`);
        onMutate();
    }

    function runToolbarAction(root, surface, btn, onMutate) {
        const action = btn.dataset.action || "";
        if (action === "insert-link") {
            insertDialogLink(surface, onMutate);
        } else if (action === "insert-image") {
            insertDialogImage(surface, onMutate);
        } else if (action === "insert-code-block") {
            globalThis.AmmonlyEditorMediaDialogs?.openCodeBlockDialog?.((html) => {
                insertHtmlAtCaret(surface, html);
                onMutate();
            });
        } else if (action === "insert-youtube-video") {
            globalThis.AmmonlyEditorMediaDialogs?.openYoutubeDialog?.((html) => {
                insertHtmlAtCaret(surface, html);
                onMutate();
            });
        } else if (action === "insert-table") {
            insertTableGrid(surface, btn, onMutate);
        } else if (action === "insert-emoji" && btn.dataset.emoji) {
            insertHtmlAtCaret(surface, btn.dataset.emoji);
            onMutate();
        } else if (action === "toggle-source") {
            root.querySelector('.js-studio-mode-btn[data-studio-mode="source"]')?.click();
        }
    }

    function bindToolbarCommands(root, surface, onMutate) {
        const bar = root.querySelector(".js-studio-format-bar");
        if (!bar) return;

        bar.addEventListener("click", (evt) => {
            const btn = evt.target instanceof Element ? evt.target.closest("button") : null;
            if (!btn) return;
            const cmd = btn.dataset.command;
            if (cmd && typeof document.execCommand === "function") {
                evt.preventDefault();
                surface.focus();
                document.execCommand(cmd, false, btn.dataset.value || null);
                onMutate();
                return;
            }
            if (btn.dataset.action) {
                evt.preventDefault();
                runToolbarAction(root, surface, btn, onMutate);
            }
        });

        bar.addEventListener("change", (evt) => {
            const target = evt.target;
            if (!(target instanceof HTMLElement) || typeof document.execCommand !== "function") return;
            const selCmd = target.dataset.selectCommand || target.dataset.colorCommand;
            if (!selCmd || !("value" in target)) return;
            surface.focus();
            document.execCommand(selCmd, false, String(target.value || ""));
            onMutate();
        });
    }

    function buildDirectSavePayload(root, html) {
        const fieldKey = root.dataset.fieldKey || "content";
        const payload = { [fieldKey]: html };
        if (root.dataset.syncParamsHtml === "1") {
            const paramsEl = root.querySelector(".js-studio-initial-params");
            const updatedJson = mergeParamsJsonWithHtml(paramsEl ? paramsEl.value : "{}", html);
            payload.params_json = updatedJson;
            if (paramsEl) paramsEl.value = updatedJson;
        }
        return payload;
    }

    async function executeDirectSave(root, html, saveBtn, setStatus) {
        if (root.dataset.canEdit !== "1" || root.dataset.viewMode !== "detail") return;
        if (Number.parseInt(root.dataset.recordId || "0", 10) <= 0) return;

        if (saveBtn) saveBtn.disabled = true;
        setStatus(t("Saving content...", "Saving content..."), "primary");
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(buildApiUrl(root), {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify(buildDirectSavePayload(root, html)),
            });
            if (!resp.ok) {
                const errBody = await resp.json().catch(() => ({}));
                throw new Error(errBody.error || errBody.message || `HTTP ${resp.status}`);
            }
            setStatus(t("Content saved successfully.", "Content saved successfully."), "success");
            globalThis.AmmonlyUtils?.showToast?.("success", t("Content saved.", "Content saved."));
        } catch (err) {
            const msg = `${t("Save failed", "Save failed")}: ${err.message}`;
            setStatus(msg, "danger");
            globalThis.AmmonlyUtils?.showToast?.("danger", msg);
        } finally {
            if (saveBtn) saveBtn.disabled = false;
        }
    }

    function updatePreviewPane(root, currentHtml) {
        const previewBox = root.querySelector(".js-studio-preview-box");
        const previewIframe = root.querySelector(".js-studio-preview-iframe");
        if (!previewBox) return;
        setSafeHtml(previewBox, currentHtml);
        const pUrl = (root.dataset.previewUrl || "").trim();
        const pTok = (root.dataset.previewToken || "").trim();
        if (!previewIframe || pUrl === "" || root.dataset.viewMode !== "detail") return;
        const sep = pUrl.includes("?") ? "&" : "?";
        previewIframe.src = pTok !== "" ? `${pUrl}${sep}pv_token=${encodeURIComponent(pTok)}` : pUrl;
        previewIframe.classList.remove("d-none");
    }

    function bindViewportSwitchers(root) {
        const previewStage = root.querySelector(".js-studio-preview-stage");
        root.querySelectorAll(".js-studio-viewport-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                const vp = btn.dataset.viewport || "desktop";
                root.querySelectorAll(".js-studio-viewport-btn").forEach((b) => {
                    b.classList.toggle("active", b === btn);
                });
                if (!previewStage) return;
                previewStage.classList.remove(...VIEWPORT_CLASSES);
                previewStage.classList.add(`cms-viewport--${vp}`);
            });
        });
    }

    function initStudio(root) {
        if (!root || root.dataset.cmsStudioBound === "1") return;
        root.dataset.cmsStudioBound = "1";

        const surface = root.querySelector(".js-studio-surface");
        const source = root.querySelector(".js-studio-source");
        if (!surface || !source) return;

        const initialEl = root.querySelector(".js-studio-initial-html");
        const statusEl = root.querySelector(".js-studio-status");
        const saveBtn = root.querySelector(".js-studio-save-btn");

        let activeMode = "visual";
        const initialHtml = initialEl ? initialEl.value : source.value;
        setSafeHtml(surface, initialHtml);
        source.value = initialHtml;
        updateMetrics(root, surface);

        const getCurrentHtml = () => (activeMode === "source" ? source.value : surface.innerHTML);
        const setStatus = (msg, tone = "secondary") => {
            if (!statusEl) return;
            statusEl.textContent = msg;
            statusEl.className = `js-studio-status text-${tone}`;
        };

        const handleMutate = () => {
            const html = getCurrentHtml();
            if (activeMode === "visual") source.value = html;
            else if (activeMode === "source") setSafeHtml(surface, html);
            updateMetrics(root, surface);
            syncBackingFormInputs(root, html);
            setStatus(t("Unsaved changes (Ctrl+S to save)", "Unsaved changes (Ctrl+S to save)"), "warning");
        };

        surface.addEventListener("input", handleMutate);
        source.addEventListener("input", handleMutate);

        if (root.dataset.canEdit === "1") {
            bindToolbarCommands(root, surface, handleMutate);
            const insertText = (val, prefix) => {
                if (activeMode === "source") source.value += `${prefix}${val}`;
                else insertHtmlAtCaret(surface, val);
                handleMutate();
            };
            globalThis.AmmonlyCmsStudioSnippets?.populateMenus?.(
                root,
                (snippetHtml) => insertText(snippetHtml, "\n"),
                (tokenText) => insertText(tokenText, " ")
            );
        }

        const switchMode = (mode) => {
            const currentHtml = getCurrentHtml();
            activeMode = mode;
            if (mode === "visual") setSafeHtml(surface, currentHtml);
            else if (mode === "source") source.value = currentHtml;
            else if (mode === "preview") updatePreviewPane(root, currentHtml);
            root.querySelectorAll(".js-studio-pane").forEach((p) => {
                p.classList.toggle("d-none", p.dataset.pane !== mode);
            });
            root.querySelectorAll(".js-studio-mode-btn").forEach((b) => {
                b.classList.toggle("active", b.dataset.studioMode === mode);
            });
            root.querySelector(".js-studio-viewport-group")?.classList.toggle("d-none", mode !== "preview");
            root.querySelector(".js-studio-format-bar")?.classList.toggle("d-none", mode !== "visual");
        };

        root.querySelectorAll(".js-studio-mode-btn").forEach((btn) => {
            btn.addEventListener("click", () => switchMode(btn.dataset.studioMode || "visual"));
        });
        bindViewportSwitchers(root);

        saveBtn?.addEventListener("click", () => executeDirectSave(root, getCurrentHtml(), saveBtn, setStatus));
        root.addEventListener("keydown", (evt) => {
            if (!(evt.ctrlKey || evt.metaKey) || evt.key.toLowerCase() !== "s") return;
            evt.preventDefault();
            if (root.dataset.viewMode === "detail") executeDirectSave(root, getCurrentHtml(), saveBtn, setStatus);
            else document.getElementById("record-form")?.requestSubmit?.();
        });
    }

    function initAll(scope) {
        const container = scope instanceof Element || scope instanceof Document ? scope : document;
        container.querySelectorAll(".js-cms-visual-studio").forEach(initStudio);
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));

    globalThis.AmmonlyCmsVisualStudio = { initAll, initStudio, isSafeUrl, mergeParamsJsonWithHtml };
})();
