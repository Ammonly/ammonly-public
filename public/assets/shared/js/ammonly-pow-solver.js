/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-pow-solver.js
 * @description Accessible, invisible WebCrypto SHA-256 Proof-of-Work solver (ALTCHA & Hashcash)
 *              for forms carrying `data-pow-challenge`, with first-class HTMX `htmx:confirm` gating.
 */

(() => {
    function countLeadingZeroBits(bytes) {
        let zeros = 0;
        for (const byte of bytes) {
            if (byte === 0) {
                zeros += 8;
                continue;
            }
            for (let bit = 7; bit >= 0; bit -= 1) {
                if ((byte & (1 << bit)) === 0) zeros += 1;
                else return zeros;
            }
        }
        return zeros;
    }

    function bytesToHex(bytes) {
        let hex = "";
        for (let i = 0; i < bytes.length; i += 1) {
            hex += bytes[i].toString(16).padStart(2, "0");
        }
        return hex;
    }

    function encodeBase64Json(payloadObj) {
        const json = JSON.stringify(payloadObj);
        if (typeof globalThis.btoa === "function") {
            return globalThis.btoa(json);
        }
        if (typeof globalThis.Buffer?.from === "function") {
            return globalThis.Buffer.from(json, "utf8").toString("base64");
        }
        return json;
    }

    async function solveAltchaChallenge(challengeObj, maxIterations) {
        const challenge = String(challengeObj?.challenge || "").trim().toLowerCase();
        const salt = String(challengeObj?.salt || "").trim();
        const signature = String(challengeObj?.signature || "").trim().toLowerCase();
        const algorithm = String(challengeObj?.algorithm || "SHA-256").trim().toUpperCase();
        const rawMax = Number(challengeObj?.maxnumber ?? maxIterations);
        const upperBound = Math.min(maxIterations, Number.isFinite(rawMax) && rawMax >= 0 ? rawMax : maxIterations);
        if (algorithm !== "SHA-256" || !challenge || !salt || !signature || upperBound < 0) {
            return "";
        }

        const encoder = new TextEncoder();
        for (let num = 0; num <= upperBound; num += 1) {
            const digest = await globalThis.crypto.subtle.digest("SHA-256", encoder.encode(`${salt}${num}`));
            if (bytesToHex(new Uint8Array(digest)) === challenge) {
                return encodeBase64Json({ algorithm, challenge, number: num, salt, signature });
            }
        }
        return "";
    }

    async function solveChallenge(challengeObj, maxIterations = 500000) {
        if (!globalThis.crypto?.subtle || maxIterations <= 0) {
            return "";
        }
        if (typeof challengeObj?.challenge === "string" && typeof challengeObj?.salt === "string") {
            return solveAltchaChallenge(challengeObj, maxIterations);
        }

        const prefix = String(challengeObj?.prefix || "");
        const timestamp = Number(challengeObj?.timestamp || 0);
        const difficulty = Number(challengeObj?.difficulty || 0);
        const signature = String(challengeObj?.signature || "");
        if (!prefix || !signature || difficulty <= 0) {
            return "";
        }

        const encoder = new TextEncoder();
        for (let nonce = 0; nonce < maxIterations; nonce += 1) {
            const digest = await globalThis.crypto.subtle.digest("SHA-256", encoder.encode(`${prefix}:${nonce}`));
            if (countLeadingZeroBits(new Uint8Array(digest)) >= difficulty) {
                return `${prefix}:${timestamp}:${difficulty}:${signature}:${nonce}`;
            }
        }
        return "";
    }

    const pendingSolves = new WeakMap();

    async function hydrateFormPow(form) {
        if (!(form instanceof HTMLFormElement)) return;
        const input = form.querySelector('input[name="pow_payload"]');
        if (!(input instanceof HTMLInputElement)) return;
        if (form.dataset.powSolved === "1" && input.value !== "") return;
        if (pendingSolves.has(form)) return pendingSolves.get(form);

        const raw = form.dataset.powChallenge || "";
        if (!raw) return;

        const solvePromise = (async () => {
            try {
                const parsed = JSON.parse(raw);
                const solution = await solveChallenge(parsed);
                if (solution !== "") {
                    input.value = solution;
                    form.dataset.powSolved = "1";
                }
            } catch (err) {
                globalThis.console?.warn?.("Unable to solve PoW challenge", err);
            } finally {
                pendingSolves.delete(form);
            }
        })();
        pendingSolves.set(form, solvePromise);
        return solvePromise;
    }

    function isHtmxManagedForm(form) {
        return Boolean(globalThis.htmx)
            && Boolean(form.hasAttribute?.("hx-post") || form.hasAttribute?.("data-hx-post"));
    }

    function hydrateCmsUtmInputs(root = document) {
        if (!root?.querySelectorAll || !globalThis.location?.search) return;
        const params = new URLSearchParams(globalThis.location.search);
        root.querySelectorAll("input[data-cms-utm-param]").forEach((el) => {
            const key = el.dataset?.cmsUtmParam || "";
            if (key && !el.value && params.has(key)) {
                el.value = String(params.get(key) || "").slice(0, 191);
            }
        });
    }

    function bindCmsFormModalLinks() {
        if (typeof document === "undefined" || document.body?.dataset?.cmsFormModalBound === "1") return;
        if (document.body) document.body.dataset.cmsFormModalBound = "1";
        document.addEventListener("click", (ev) => {
            const trigger = ev.target?.closest?.('a[href^="#form-modal:"], [data-cms-form-trigger]');
            if (!trigger) return;
            const href = trigger.getAttribute?.("href") || "";
            const slug = trigger.dataset?.cmsFormTrigger || (href.startsWith("#form-modal:") ? href.slice(12) : "");
            if (!slug) return;
            const modalEl = document.querySelector(`[data-cms-form-modal="${CSS.escape(slug)}"]`);
            if (!modalEl || !globalThis.bootstrap?.Modal) return;
            ev.preventDefault();
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        });
    }

    function bindForms(root = document) {
        if (!root?.querySelectorAll) return;
        hydrateCmsUtmInputs(root);
        bindCmsFormModalLinks();
        root.querySelectorAll("form[data-pow-challenge]").forEach((form) => {
            if (form.dataset.powBound === "1") return;
            form.dataset.powBound = "1";
            form.addEventListener("focusin", () => { hydrateFormPow(form); }, { once: true });
            form.addEventListener("htmx:confirm", async (ev) => {
                const input = form.querySelector?.('input[name="pow_payload"]');
                if (form.dataset.powSolved === "1" && input?.value) return;
                ev.preventDefault?.();
                await hydrateFormPow(form);
                if (form.dataset.powSolved === "1" && typeof ev.detail?.issueRequest === "function") {
                    ev.detail.issueRequest(true);
                }
            });
            form.addEventListener("submit", async (ev) => {
                if (isHtmxManagedForm(form)) return;
                const input = form.querySelector?.('input[name="pow_payload"]');
                if (form.dataset.powSolved === "1" && input?.value) return;
                ev.preventDefault();
                await hydrateFormPow(form);
                if (form.dataset.powSolved === "1") {
                    if (typeof form.requestSubmit === "function") form.requestSubmit();
                    else if (typeof form.submit === "function") form.submit();
                }
            });
        });
    }

    globalThis.AmmonlyPowSolver = {
        countLeadingZeroBits, solveChallenge, hydrateFormPow, hydrateCmsUtmInputs, bindForms,
    };
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => bindForms(document));
        } else {
            bindForms(document);
        }
        document.addEventListener("htmx:afterSwap", (ev) => bindForms(ev.target || document));
    }
})();
