/** @license For full copyright and license information, please see the LICENSE.md file. */

/* Ammonly Tier 4 Storefront — Delegated B2B Lead & Partner Modal Trigger (`#lead-modal[:<form_key>]`). */
"use strict";

(() => {
    function sanitizeFormKey(raw) {
        const clean = String(raw || "").trim().toLowerCase().replace(/[^a-z0-9_-]/g, "_").replace(/^[_-]+|[_-]+$/g, "");
        return clean.slice(0, 64);
    }

    function parseTriggerTarget(triggerEl) {
        if (!triggerEl || typeof triggerEl.getAttribute !== "function") return null;
        if (triggerEl.hasAttribute("data-lead-modal")) {
            return { matched: true, formKey: sanitizeFormKey(triggerEl.getAttribute("data-lead-modal") || "") };
        }

        const rawHref = String(triggerEl.getAttribute("href") || "").trim();
        if (rawHref === "" || !rawHref.includes("#lead-modal")) return null;

        const hashIdx = rawHref.indexOf("#");
        const beforeHash = rawHref.slice(0, hashIdx).trim();
        if (beforeHash !== "") {
            const curPath = String(globalThis.location?.pathname || "");
            if (beforeHash !== curPath && beforeHash !== `${curPath}${globalThis.location?.search || ""}`) {
                return null;
            }
        }

        const hashPart = rawHref.slice(hashIdx);
        const match = /^#lead-modal(?::([a-z0-9_-]{1,64}))?$/i.exec(hashPart);
        if (!match) return null;

        return { matched: true, formKey: sanitizeFormKey(match[1] || "") };
    }

    function resolveModalElement(formKey, root = globalThis.document) {
        if (!root || typeof root.querySelectorAll !== "function") return null;
        const modals = Array.from(root.querySelectorAll("[data-shop-lead-modal]"));
        if (modals.length === 0) return null;
        if (formKey) {
            const exact = modals.find(
                (el) => sanitizeFormKey(el.getAttribute?.("data-shop-lead-modal") || "") === formKey
            );
            if (exact) return exact;
        }
        return modals[0] || null;
    }

    function closeLeadModal(modalEl) {
        if (!modalEl) return;
        const bsModal = globalThis.bootstrap?.Modal;
        if (bsModal && typeof bsModal.getInstance === "function") {
            const inst = bsModal.getInstance(modalEl);
            if (inst && typeof inst.hide === "function") {
                inst.hide();
                return;
            }
        }
        modalEl.classList?.remove?.("show");
        modalEl.setAttribute?.("aria-hidden", "true");
        modalEl.removeAttribute?.("aria-modal");
        if (modalEl.style) modalEl.style.display = "none";
        globalThis.document?.body?.classList?.remove?.("modal-open");
    }

    function openLeadModal(formKey = "", root = globalThis.document) {
        const modalEl = resolveModalElement(sanitizeFormKey(formKey), root);
        if (!modalEl) return false;

        const srcInput = modalEl.querySelector?.('input[name="source_url"]');
        if (srcInput && globalThis.location?.pathname) {
            srcInput.value = String(globalThis.location.pathname) + String(globalThis.location.search || "");
        }

        const formEl = modalEl.querySelector?.("form[data-pow-challenge]");
        if (formEl && typeof globalThis.AmmonlyPowSolver?.hydrateFormPow === "function") {
            globalThis.AmmonlyPowSolver.hydrateFormPow(formEl);
        }

        const bsModal = globalThis.bootstrap?.Modal;
        if (bsModal && typeof bsModal.getOrCreateInstance === "function") {
            bsModal.getOrCreateInstance(modalEl).show();
        } else {
            modalEl.classList?.add?.("show");
            modalEl.setAttribute?.("aria-hidden", "false");
            modalEl.setAttribute?.("aria-modal", "true");
            if (modalEl.style) modalEl.style.display = "block";
            globalThis.document?.body?.classList?.add?.("modal-open");
        }

        const firstInput = modalEl.querySelector?.('input[name="company_name"], input:not([type="hidden"])');
        firstInput?.focus?.();
        return true;
    }

    function handleDelegatedClick(evt) {
        const target = evt?.target && typeof evt.target.closest === "function" ? evt.target : null;
        if (!target) return;

        const dismissBtn = target.closest('[data-shop-lead-modal] [data-bs-dismiss="modal"]');
        if (dismissBtn && !globalThis.bootstrap?.Modal) {
            const hostModal = dismissBtn.closest("[data-shop-lead-modal]");
            if (hostModal) {
                evt.preventDefault?.();
                closeLeadModal(hostModal);
                return;
            }
        }

        const trigger = target.closest('a[href*="#lead-modal"], [data-lead-modal]');
        const parsed = parseTriggerTarget(trigger);
        if (!parsed || !parsed.matched) return;

        if (openLeadModal(parsed.formKey)) {
            evt.preventDefault?.();
        }
    }

    function handleEscapeClose(evt) {
        if (evt?.key !== "Escape" || globalThis.bootstrap?.Modal) return;
        const openModal = globalThis.document?.querySelector?.('[data-shop-lead-modal].show');
        if (openModal) closeLeadModal(openModal);
    }

    function bindLeadModalTriggers(doc = globalThis.document) {
        if (!doc || typeof doc.addEventListener !== "function" || doc.__ammonlyLeadModalBound) return;
        doc.__ammonlyLeadModalBound = true;
        doc.addEventListener("click", handleDelegatedClick);
        doc.addEventListener("keydown", handleEscapeClose);
    }

    globalThis.AmmonlyShopLeadModal = {
        sanitizeFormKey,
        parseTriggerTarget,
        resolveModalElement,
        openLeadModal,
        closeLeadModal,
        bindLeadModalTriggers,
    };

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => bindLeadModalTriggers(document));
        } else {
            bindLeadModalTriggers(document);
        }
    }
})();
