/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-pow-solver.js
 * @description Accessible, invisible WebCrypto SHA-256 Proof-of-Work solver for forms carrying `data-pow-challenge`.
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
                if ((byte & (1 << bit)) === 0) {
                    zeros += 1;
                } else {
                    return zeros;
                }
            }
        }
        return zeros;
    }

    async function solveChallenge(challengeObj, maxIterations = 250000) {
        const prefix = String(challengeObj?.prefix || "");
        const timestamp = Number(challengeObj?.timestamp || 0);
        const difficulty = Number(challengeObj?.difficulty || 0);
        const signature = String(challengeObj?.signature || "");
        if (!prefix || !signature || difficulty <= 0 || !globalThis.crypto?.subtle) {
            return "";
        }

        const encoder = new TextEncoder();
        for (let nonce = 0; nonce < maxIterations; nonce += 1) {
            const candidate = `${prefix}:${nonce}`;
            const digest = await globalThis.crypto.subtle.digest("SHA-256", encoder.encode(candidate));
            if (countLeadingZeroBits(new Uint8Array(digest)) >= difficulty) {
                return `${prefix}:${timestamp}:${difficulty}:${signature}:${nonce}`;
            }
        }
        return "";
    }

    const pendingSolves = new WeakMap();

    async function hydrateFormPow(form) {
        if (!(form instanceof HTMLFormElement) || form.dataset.powSolved === "1") {
            return;
        }
        if (pendingSolves.has(form)) {
            return pendingSolves.get(form);
        }
        const raw = form.dataset.powChallenge || "";
        const input = form.querySelector('input[name="pow_payload"]');
        if (!raw || !(input instanceof HTMLInputElement)) {
            return;
        }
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

    function bindForms(root = document) {
        if (!root?.querySelectorAll) {
            return;
        }
        root.querySelectorAll("form[data-pow-challenge]").forEach((form) => {
            if (form.dataset.powBound === "1") {
                return;
            }
            form.dataset.powBound = "1";
            form.addEventListener("focusin", () => { hydrateFormPow(form); }, { once: true });
            form.addEventListener("submit", async (ev) => {
                if (form.dataset.powSolved === "1") {
                    return;
                }
                ev.preventDefault();
                await hydrateFormPow(form);
                if (form.dataset.powSolved === "1") {
                    form.submit();
                }
            });
        });
    }

    globalThis.AmmonlyPowSolver = { countLeadingZeroBits, solveChallenge, hydrateFormPow, bindForms };
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => bindForms(document));
        } else {
            bindForms(document);
        }
        document.addEventListener("htmx:afterSwap", (ev) => bindForms(ev.target || document));
    }
})();
