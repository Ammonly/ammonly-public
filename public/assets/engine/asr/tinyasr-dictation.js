/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file tinyasr-dictation.js
 * @description Universal contextual microphone decorator for single-line text inputs, multi-line textareas,
 *              Record 360° notes, rich HTML editors, Webmail composer, and CMS/Support inquiry threads.
 */
(function (root) {
    const EXCLUDED_INPUT_TYPES = new Set([
        "password", "hidden", "email", "url", "tel", "number", "range",
        "date", "datetime-local", "month", "week", "time", "color",
        "file", "checkbox", "radio", "submit", "reset", "button", "image",
    ]);
    const SENSITIVE_NAME_RX = new RegExp(
        "(?:^|[\\s_\\-.\\[\\]])"
        + "(?:password|passwd|secret|token|api_key|otp|mfa|totp|pin|cvv|iban|nip|pesel)"
        + "(?:$|[\\s_\\-.\\[\\]])",
        "i"
    );
    const SKIPPED_CLASSES = [
        "d-none", "ai-copilot-prompt-input", "js-editor-backing-input", "js-editor-source-surface",
        "js-am-smart-dt-display", "js-am-smart-num-display", "js-time-picker-input",
        "engine-color-hex-input", "js-omnibox-search-input", "treeselect-input__edit", "js-dt-year-jump",
    ];

    let activeSessionTarget = null;
    let activeSessionBtn = null;

    const tr = (key, fb) => {
        const d = globalThis.__AMMONLY_I18N__;
        if (d && (d[`ai_copilot.${key}`] || d[key])) return d[`ai_copilot.${key}`] || d[key];
        const v = globalThis.AmmonlyUtils?.t?.(`ai_copilot.${key}`);
        return v && v !== `ai_copilot.${key}` ? v : fb;
    };

    const getEngine = () => root.AmmonlyTinyAsrEngine || null;

    const isBlockedDomNode = (node) => {
        if (!node || node.nodeType !== 1 || node.dataset?.asrMounted === "1") return true;
        if (node.dataset?.asr === "off" || node.disabled || node.readOnly) return true;
        if (SKIPPED_CLASSES.some((cls) => node.classList.contains(cls))) return true;
        if (node.closest(
            ".ts-wrapper, .ts-control, .flatpickr-wrapper, .treeselect, .engine-tree-select-control, "
            + ".engine-relation-omnibox, .engine-color-picker-control, [data-asr='off']"
        )) return true;
        if (node.name === "address_latitude" || node.name === "address_longitude"
            || node.parentElement?.querySelector?.(".js-open-gps-picker")) return true;
        return SENSITIVE_NAME_RX.test(`${node.name || ""} ${node.id || ""} ${node.autocomplete || ""}`);
    };

    const isSurfaceAllowed = (node, surf, forced) => {
        if (forced) return true;
        if (node.getAttribute("contenteditable") === "true") {
            return surf.rich_editors_and_mail !== false;
        }
        const tag = node.tagName.toLowerCase();
        if (tag === "textarea") {
            const isChat = Boolean(node.closest("[data-inquiry-chat], .complaint-reply-form, .chat-composer"));
            return isChat ? surf.chat_and_inquiries !== false : surf.textareas_and_notes !== false;
        }
        if (tag !== "input") return false;
        const type = String(node.getAttribute("type") || "text").toLowerCase();
        const mode = String(node.getAttribute("inputmode") || "").toLowerCase();
        if (EXCLUDED_INPUT_TYPES.has(type) || mode === "numeric" || mode === "decimal") return false;
        return surf.form_inputs !== false;
    };

    const isEligibleElement = (node) => {
        if (isBlockedDomNode(node)) return false;
        const cfg = getEngine()?.getConfig();
        if (!cfg) return false;
        const forced = node.dataset?.asr === "force";
        if (!cfg.enabled && !forced) return false;
        return isSurfaceAllowed(node, cfg.surfaces || {}, forced);
    };

    const dispatchInputEvents = (target) => {
        target.dispatchEvent(new Event("input", { bubbles: true }));
        target.dispatchEvent(new Event("change", { bubbles: true }));
    };

    const syncRichEditorBacking = (editableEl) => {
        const wrapper = editableEl.closest(".js-editor-fullscreen-component");
        const backing = wrapper?.querySelector(".js-editor-backing-input");
        if (backing) {
            backing.value = editableEl.innerHTML;
            dispatchInputEvents(backing);
        }
        dispatchInputEvents(editableEl);
    };

    const captureContentEditableAnchor = (target) => {
        const baseText = String(target.textContent || "");
        const sep = baseText && !/\s$/.test(baseText) ? " " : "";
        const liveSpan = document.createElement("span");
        liveSpan.className = "tinyasr-live-span";
        target.appendChild(document.createTextNode(sep));
        target.appendChild(liveSpan);
        return {
            apply(text) {
                liveSpan.textContent = text;
                syncRichEditorBacking(target);
            },
        };
    };

    const setCaretSafely = (target, pos) => {
        try {
            target.setSelectionRange(pos, pos);
        } catch (err) {
            if (err) target.focus();
        }
    };

    const captureInsertAnchor = (target) => {
        if (target.getAttribute("contenteditable") === "true") {
            return captureContentEditableAnchor(target);
        }
        const val = String(target.value || "");
        const start = typeof target.selectionStart === "number" ? target.selectionStart : val.length;
        const end = typeof target.selectionEnd === "number" ? target.selectionEnd : val.length;
        const before = val.slice(0, start);
        const after = val.slice(end);
        const sepBefore = before && !/\s$/.test(before) ? " " : "";
        const sepAfter = after && !/^\s/.test(after) ? " " : "";
        const maxLen = target.maxLength > 0 ? target.maxLength : 0;

        return {
            apply(text) {
                const clean = String(text || "").trim();
                if (!clean) {
                    target.value = before + after;
                    return;
                }
                const joined = `${before}${sepBefore}${clean}${sepAfter}${after}`;
                const next = maxLen > 0 ? joined.slice(0, maxLen) : joined;
                target.value = next;
                setCaretSafely(target, Math.min(next.length, (before + sepBefore + clean).length));
                dispatchInputEvents(target);
            },
        };
    };

    const resolveMicTooltip = (isLoad, isRec, pct) => {
        if (isLoad) {
            const suffix = pct ? ` ${pct}%` : "";
            return `${tr("tinyasr_model_loading", "Loading local voice model...")}${suffix}`;
        }
        if (isRec) {
            return tr("tinyasr_mic_stop", "Stop voice dictation (Esc)");
        }
        return tr("tinyasr_mic_tooltip", "Dictate by voice (local TinyASR)");
    };

    const setMicButtonState = (btn, pill, mode, pct = 0) => {
        if (!btn) return;
        const icon = btn.querySelector("i");
        const isRec = mode === "listening";
        const isLoad = mode === "loading";
        btn.classList.toggle("is-recording", isRec);
        btn.classList.toggle("is-loading", isLoad);
        btn.setAttribute("aria-pressed", isRec ? "true" : "false");
        if (icon) {
            if (isLoad) {
                icon.className = "bi bi-arrow-repeat tinyasr-spin";
            } else {
                icon.className = isRec ? "bi bi-stop-circle-fill" : "bi bi-mic";
            }
        }
        const tip = resolveMicTooltip(isLoad, isRec, pct).trim();
        btn.title = tip;
        btn.setAttribute("aria-label", tip);
        if (pill) pill.classList.toggle("d-none", !isRec && !isLoad);
    };

    const cycleLanguage = (pill) => {
        const engine = getEngine();
        const langs = engine?.getConfig()?.enabledLanguages || [];
        if (langs.length < 2) return;
        const current = engine.getActiveLanguage();
        const next = langs[(langs.indexOf(current) + 1) % langs.length];
        engine.setPreferredLanguage(next);
        if (pill) pill.textContent = next.toUpperCase();
        if (engine.isRecording() && activeSessionTarget && activeSessionBtn) {
            const target = activeSessionTarget;
            const btn = activeSessionBtn;
            engine.stopSession();
            setTimeout(() => toggleForElement(target, btn, pill, next), 80);
        }
    };

    const toggleForElement = async (target, btn, pill = null, explicitLang = null) => {
        const engine = getEngine();
        if (!engine) return;
        if (engine.isRecording()) {
            const sameTarget = activeSessionTarget === target;
            engine.stopSession();
            if (sameTarget) return;
        }

        const anchor = captureInsertAnchor(target);
        activeSessionTarget = target;
        activeSessionBtn = btn;
        if (pill) pill.textContent = engine.getActiveLanguage(explicitLang).toUpperCase();

        try {
            await engine.startSession({
                lang: explicitLang,
                onStatus: (state, pct, code) => {
                    if (pill && code) pill.textContent = String(code).toUpperCase();
                    setMicButtonState(btn, pill, state, pct);
                },
                onTranscript: (text) => anchor.apply(text),
                onError: (errMsg) => {
                    setMicButtonState(btn, pill, "idle");
                    globalThis.AmmonlyToast?.warning?.(errMsg || tr("voice_failed", "Voice transcription failed."));
                },
                onStopped: () => {
                    setMicButtonState(btn, pill, "idle");
                    if (activeSessionTarget === target) {
                        activeSessionTarget = null;
                        activeSessionBtn = null;
                    }
                },
            });
        } catch (err) {
            setMicButtonState(btn, pill, "idle");
            activeSessionTarget = null;
            activeSessionBtn = null;
            const isDenied = /denied|notallowed/i.test(String(err?.name || err?.message || ""));
            const msg = isDenied
                ? tr("voice_mic_denied", "Microphone access was denied.")
                : String(err?.message || tr("voice_failed", "Voice transcription failed."));
            globalThis.AmmonlyToast?.warning?.(msg);
        }
    };

    const bindScopedEscapeStop = (node) => {
        node.addEventListener("keydown", (ev) => {
            if (ev.key === "Escape" && getEngine()?.isRecording()) {
                ev.stopPropagation();
                getEngine().stopSession();
            }
        });
    };

    const buildControlCluster = (target, kind) => {
        const cluster = document.createElement("span");
        cluster.className = `tinyasr-mic-cluster tinyasr-mic-cluster--${kind}`;

        const engine = getEngine();
        const langs = engine?.getConfig()?.enabledLanguages || [];
        let pill = null;
        if (langs.length > 1) {
            pill = document.createElement("button");
            pill.type = "button";
            pill.className = "tinyasr-lang-pill d-none";
            pill.textContent = engine.getActiveLanguage().toUpperCase();
            pill.title = tr("tinyasr_switch_lang", "Switch dictation language");
            pill.addEventListener("mousedown", (e) => e.preventDefault());
            pill.addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();
                cycleLanguage(pill);
            });
            cluster.appendChild(pill);
        }

        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = `tinyasr-mic-btn tinyasr-mic-btn--${kind}`;
        btn.setAttribute("aria-pressed", "false");
        const icon = document.createElement("i");
        icon.className = "bi bi-mic";
        icon.setAttribute("aria-hidden", "true");
        btn.appendChild(icon);
        setMicButtonState(btn, pill, "idle");

        btn.addEventListener("mousedown", (e) => e.preventDefault());
        btn.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            toggleForElement(target, btn, pill);
        });
        cluster.appendChild(btn);
        bindScopedEscapeStop(cluster);
        return cluster;
    };

    const mountOnContentEditable = (elNode) => {
        const editorCard = elNode.closest(".js-editor-fullscreen-component, .webmail-compose-editor, .card");
        const toolbar = editorCard?.querySelector(".editor-toolbar-group, .webmail-editor-toolbar");
        if (toolbar) {
            toolbar.appendChild(buildControlCluster(elNode, "toolbar"));
            return;
        }
        const host = elNode.parentElement;
        if (host) {
            host.classList.add("tinyasr-field-host", "position-relative");
            host.appendChild(buildControlCluster(elNode, "textarea"));
        }
    };

    const mountOnInputOrTextarea = (elNode) => {
        const parent = elNode.parentElement;
        if (!parent) return;
        const isArea = elNode.tagName.toLowerCase() === "textarea";
        const kind = isArea ? "textarea" : "input";
        const hostMod = isArea ? "tinyasr-host--area" : "tinyasr-host--input";
        const fieldMod = isArea ? "tinyasr-has-mic-area" : "tinyasr-has-mic-input";

        if (!isArea && parent.classList.contains("engine-form-field-group")) {
            parent.classList.add("tinyasr-field-host", hostMod);
            elNode.classList.add(fieldMod);
            const cluster = buildControlCluster(elNode, "input");
            const hasRightAddon = Boolean(parent.querySelector(
                ".engine-detail-quick-edit-btn, .btn-relation-actions-dropdown, .js-trigger-dt-picker"
            ));
            if (hasRightAddon) cluster.style.right = "2.25rem";
            parent.insertBefore(cluster, elNode.nextSibling);
            return;
        }
        if (parent.classList.contains("input-group")) {
            parent.insertBefore(buildControlCluster(elNode, "input-group"), elNode.nextSibling);
            return;
        }
        if (parent.classList.contains("tinyasr-field-host") || parent.classList.contains("position-relative")) {
            parent.classList.add("tinyasr-field-host", hostMod);
            elNode.classList.add(fieldMod);
            parent.appendChild(buildControlCluster(elNode, kind));
            return;
        }
        const inFlex = Boolean(elNode.closest(".engine-form-field-group, .d-flex, .hstack, .input-group"));
        const sizeCls = inFlex ? "flex-grow-1 min-w-0" : "w-100";
        const wrap = document.createElement("div");
        wrap.className = `tinyasr-field-host position-relative ${sizeCls} ${hostMod}`;
        parent.insertBefore(wrap, elNode);
        elNode.classList.add(fieldMod);
        wrap.append(elNode, buildControlCluster(elNode, kind));
    };

    const mountOnElement = (elNode) => {
        if (!isEligibleElement(elNode)) return;
        elNode.dataset.asrMounted = "1";
        bindScopedEscapeStop(elNode);
        if (elNode.getAttribute("contenteditable") === "true") {
            mountOnContentEditable(elNode);
        } else {
            mountOnInputOrTextarea(elNode);
        }
    };

    const scanContainer = (rootNode = document) => {
        const cfg = getEngine()?.getConfig();
        if (!cfg || (!cfg.enabled && !cfg.adminPreview)) return;
        const scope = rootNode && typeof rootNode.querySelectorAll === "function" ? rootNode : document;
        scope.querySelectorAll("textarea, input, [contenteditable='true']").forEach(mountOnElement);
    };

    document.addEventListener("focusin", (ev) => {
        if (ev.target && ev.target.nodeType === 1) mountOnElement(ev.target);
    });

    const boot = () => scanContainer(document);
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
    else boot();
    document.addEventListener("htmx:afterSettle", (ev) => scanContainer(ev.target || document));
    document.addEventListener("shown.bs.modal", (ev) => scanContainer(ev.target || document));
    document.addEventListener("shown.bs.offcanvas", (ev) => scanContainer(ev.target || document));

    root.AmmonlyTinyAsr = {
        scan: scanContainer,
        toggleForElement,
        refreshRuntimeConfig: (patch) => {
            getEngine()?.setConfig(patch);
            scanContainer(document);
        },
    };
})(globalThis);
