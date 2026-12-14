/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/AmmonlyModal.js
 * @description Central WCAG 2.2 AA & Bootstrap 5.3.9 modal manager (`ADR-0037`):
 *   - Non-blocking `AmmonlyModal.confirm()` replacing `window.confirm()` and native `hx-confirm`.
 *   - Safe `show()` / `hide()` wrappers and `cleanupOrphanBackdrops()` preventing nested-modal scroll locks.
 */

(function (root) {
    const __t = (key) => (root.AmmonlyUtils?.t || root.t)?.(key) ?? key;
    const DIALOG_BACKDROP_ID = "ammonly-central-confirm-backdrop";

    function resolveElement(target) {
        if (!target) return null;
        if (typeof target === "string") {
            return root.document?.querySelector?.(target) || null;
        }
        return target;
    }

    function hasInjectedConfirmStub() {
        if (typeof root.confirm !== "function") return false;
        try {
            const src = Function.prototype.toString.call(root.confirm);
            return !src.includes("[native code]");
        } catch {
            return false;
        }
    }

    function normalizeConfirmOptions(input, fallbackVariant = "danger") {
        if (typeof input === "string") {
            return {
                title: __t("Confirm action"),
                message: input,
                confirmText: __t("Confirm"),
                cancelText: __t("Cancel"),
                variant: fallbackVariant,
            };
        }
        const opts = input && typeof input === "object" ? input : {};
        return {
            title: String(opts.title || __t("Confirm action")),
            message: String(opts.message || ""),
            confirmText: String(opts.confirmText || __t("Confirm")),
            cancelText: String(opts.cancelText || __t("Cancel")),
            variant: String(opts.variant || fallbackVariant),
        };
    }

    function trapFocusInDialog(container, ev) {
        if (ev.key !== "Tab" || typeof container.querySelectorAll !== "function") return;
        const focusables = Array.from(
            container.querySelectorAll('button:not([disabled]), [tabindex]:not([tabindex="-1"])')
        );
        if (!focusables.length) return;
        const active = root.document?.activeElement;
        const first = focusables[0];
        const last = focusables.at(-1);
        if (ev.shiftKey && active === first) {
            ev.preventDefault();
            last.focus?.();
        } else if (!ev.shiftKey && active === last) {
            ev.preventDefault();
            first.focus?.();
        }
    }

    /**
     * Renders an accessible focus-trapped Bootstrap/Tabler confirmation modal in `document.body`.
     *
     * @param {string|Record<string, any>} input
     * @returns {Promise<boolean>}
     */
    function openConfirmDialog(input) {
        const doc = root.document;
        const opts = normalizeConfirmOptions(input);
        if (!doc?.body || typeof doc.createElement !== "function") {
            return Promise.resolve(true);
        }
        const existing = doc.getElementById?.(DIALOG_BACKDROP_ID);
        if (existing) existing.remove?.();
        const prevFocus = doc.activeElement;
        const makeEl = root.AmmonlyDom?.el || ((tag, props = {}, kids = []) => {
            const n = doc.createElement(tag);
            for (const [k, v] of Object.entries(props)) {
                if (k === "className") n.className = v;
                else if (k === "textContent") n.textContent = v;
                else n.setAttribute(k, String(v));
            }
            for (const c of kids) { if (c) n.appendChild(c); }
            return n;
        });

        return new Promise((resolve) => {
            let settled = false;
            const toneMap = { primary: "primary", warning: "warning" };
            const tone = toneMap[opts.variant] || "danger";
            const cancelBtn = makeEl("button", {
                type: "button",
                className: "btn btn-outline-secondary btn-sm",
                textContent: opts.cancelText,
                "data-ammonly-confirm-cancel": "1",
            });
            const confirmBtn = makeEl("button", {
                type: "button",
                className: `btn btn-${tone} btn-sm px-3`,
                textContent: opts.confirmText,
                "data-ammonly-confirm-accept": "1",
            });
            const card = makeEl("div", {
                className: `card shadow-lg border-${tone}-subtle`,
                style: "max-width:440px;width:100%;",
            }, [
                makeEl("div", {
                    className: `card-header bg-${tone}-subtle text-${tone}-emphasis fw-semibold py-2 px-3`,
                }, [
                    makeEl("i", { className: "bi bi-exclamation-triangle me-2", "aria-hidden": "true" }),
                    makeEl("span", { textContent: opts.title }),
                ]),
                makeEl("div", { className: "card-body p-3" }, [
                    makeEl("p", { className: "mb-3 text-body small", textContent: opts.message }),
                    makeEl("div", { className: "d-flex justify-content-end gap-2" }, [cancelBtn, confirmBtn]),
                ]),
            ]);
            const backdrop = makeEl("div", {
                id: DIALOG_BACKDROP_ID,
                role: "alertdialog",
                tabindex: "-1",
                "aria-modal": "true",
                "aria-label": opts.title,
                className: "position-fixed top-0 start-0 w-100 h-100 "
                    + "d-flex align-items-center justify-content-center p-3",
                style: "z-index:2085;background:rgba(15,23,42,0.55);",
            }, [card]);

            const finish = (accepted) => {
                if (settled) return;
                settled = true;
                root.AmmonlyKeyboardManager?.unregisterScoped?.("ammonly_confirm_dialog");
                backdrop.remove?.();
                if (prevFocus && typeof prevFocus.focus === "function") prevFocus.focus();
                resolve(accepted);
            };
            const onKey = (ev) => {
                if (ev.key === "Escape") {
                    ev.preventDefault?.();
                    ev.stopPropagation?.();
                    finish(false);
                    return true;
                }
                trapFocusInDialog(backdrop, ev);
                return false;
            };
            root.AmmonlyKeyboardManager?.registerScoped?.("ammonly_confirm_dialog", onKey);
            backdrop.addEventListener("keydown", onKey);
            backdrop.addEventListener("click", (ev) => {
                if (ev.target === backdrop) finish(false);
            });
            cancelBtn.addEventListener("click", () => finish(false));
            confirmBtn.addEventListener("click", () => finish(true));
            doc.body.appendChild(backdrop);
            confirmBtn.focus?.();
        });
    }

    /**
     * Asynchronously requests user confirmation via accessible modal (or unit-test confirm stub when present).
     *
     * @param {string|Record<string, any>} input
     * @returns {Promise<boolean>}
     */
    function confirm(input) {
        const opts = normalizeConfirmOptions(input);
        if (hasInjectedConfirmStub()) {
            const fn = root["confirm"];
            return Promise.resolve(Boolean(fn(opts.message)));
        }
        return openConfirmDialog(opts);
    }

    function show(target, options = undefined) {
        const el = resolveElement(target);
        if (!el || !root.bootstrap?.Modal) return null;
        const inst = root.bootstrap.Modal.getOrCreateInstance(el, options);
        inst.show();
        return inst;
    }

    function hide(target) {
        const el = resolveElement(target);
        if (!el) return;
        const inst = root.bootstrap?.Modal?.getInstance?.(el);
        if (inst) {
            inst.hide();
        } else {
            el.classList?.remove("show");
        }
        cleanupOrphanBackdrops();
    }

    /**
     * Removes stray `.modal-backdrop` nodes and `body.modal-open` ONLY when zero `.modal.show` remain open.
     */
    function cleanupOrphanBackdrops() {
        const doc = root.document;
        if (!doc?.querySelectorAll) return;
        const openModals = doc.querySelectorAll(".modal.show");
        if (openModals && openModals.length > 0) return;
        doc.querySelectorAll(".modal-backdrop").forEach((node) => node.remove?.());
        if (doc.body) {
            doc.body.classList?.remove("modal-open");
            if (doc.body.style) {
                doc.body.style.overflow = "";
                doc.body.style.paddingRight = "";
            }
        }
    }

    function bindHtmxConfirmBridge() {
        const doc = root.document;
        if (!doc?.addEventListener || doc.__ammonlyHtmxConfirmBound) return;
        doc.__ammonlyHtmxConfirmBound = true;
        doc.addEventListener("htmx:confirm", (event) => {
            const detail = event?.detail;
            const question = typeof detail?.question === "string" ? detail.question.trim() : "";
            if (!question || typeof detail?.issueRequest !== "function") return;
            event.preventDefault();
            confirm(question).then((accepted) => {
                if (accepted) detail.issueRequest(true);
            });
        });
    }

    bindHtmxConfirmBridge();

    root.AmmonlyModal = Object.freeze({
        confirm,
        openConfirmDialog,
        show,
        hide,
        cleanupOrphanBackdrops,
    });
})(globalThis);
