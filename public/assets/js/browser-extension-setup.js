/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/browser-extension-setup.js
 * @description Manages paired CRM browser extensions, one-time ZIP downloads, and pairing revocation.
 * Zero innerHTML usage on untrusted strings (OWASP ASVS 5.0.0 V1 / V3.2 & Trusted Types compliant).
 */
(function (root) {
    const __t = (key, fallback) => (root.AmmonlyUtils?.t || root.t)?.(key) ?? fallback ?? key;
    const notifyToast = (type, msg) => (root.AmmonlyUtils?.showToast || root.showToast)?.(type, msg);
    const apiUrl = (path) => (root.AmmonlyUtils?.prefixPath ? root.AmmonlyUtils.prefixPath(path) : path);
    const readCsrf = () => root.AmmonlyUtils?.getCsrfToken?.() || (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "");
    const askConfirm = (msg) => (typeof root.AmmonlyModal?.confirm === "function"
        ? root.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof root["confirm"] !== "function" || Boolean(root["confirm"](msg))));
    let liveHandshakeToken = "";

    function sanitizeDownloadPath(rawUrl) {
        const isTicket = /^\/api\/v1\/user\/browser-extension\/download\/[a-f\d]{32}$/.test(rawUrl);
        const isXpi = /^\/api\/v1\/user\/browser-extension\/xpi(?:\?download=1)?$/.test(rawUrl);
        const prefixed = (isTicket || isXpi) ? apiUrl(rawUrl) : rawUrl;
        if (typeof root.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return root.AmmonlySafeRedirector.sanitizeUrl(prefixed, "#");
        }
        const safeRe = new RegExp(
            "^(?:\\/[a-z][a-z0-9_-]{1,31})?\\/api\\/v1\\/user\\/browser-extension\\/"
            + "(?:download\\/[a-f\\d]{32}|xpi(?:\\?download=1)?)$"
        );
        return safeRe.test(prefixed) ? prefixed : "#";
    }

    function switchToTab(tabId) {
        const tabBtn = document.getElementById(tabId);
        if (tabBtn && root.bootstrap?.Tab) {
            new root.bootstrap.Tab(tabBtn).show();
        }
    }

    function buildEmptyStateNode() {
        const card = document.createElement("div");
        card.className = "card bg-body-tertiary border p-4 text-center";

        const icon = document.createElement("i");
        icon.className = "bi bi-puzzle text-secondary fs-1 mb-2";
        icon.setAttribute("aria-hidden", "true");

        const title = document.createElement("h4");
        title.className = "text-body mb-1";
        title.textContent = __t("bext_empty_pairings_title", "No paired browsers yet");

        const desc = document.createElement("p");
        desc.className = "text-secondary small mb-3";
        desc.textContent = __t(
            "bext_empty_pairings_desc",
            "Generate a preconfigured extension package to capture contacts offline."
        );

        const btnWrap = document.createElement("div");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-primary btn-sm";
        btn.textContent = __t("bext_btn_add_browser", "Pair new browser");
        btn.addEventListener("click", () => switchToTab("tab-bext-new-package"));
        btnWrap.appendChild(btn);

        card.append(icon, title, desc, btnWrap);
        return card;
    }

    function buildPairingCardNode(pairing, onRevoke) {
        const card = document.createElement("div");
        card.className = [
            "card border p-3 d-flex flex-row align-items-center",
            "justify-content-between rounded-3 shadow-sm",
        ].join(" ");
        card.dataset.pairingRowId = String(pairing.id || 0);

        const left = document.createElement("div");
        left.className = "d-flex align-items-center gap-3 min-w-0";

        const avatar = document.createElement("span");
        avatar.className = "avatar avatar-md rounded-circle bg-primary-lt text-primary";
        const icon = document.createElement("i");
        icon.className = "bi bi-browser-chrome fs-3";
        icon.setAttribute("aria-hidden", "true");
        avatar.appendChild(icon);

        const meta = document.createElement("div");
        meta.className = "min-w-0";

        const heading = document.createElement("h4");
        heading.className = "text-body mb-1 text-truncate";
        heading.textContent = String(pairing.device_label || "Browser");

        const details = document.createElement("div");
        details.className = "d-flex align-items-center flex-wrap gap-2 small text-secondary";

        const hintBadge = document.createElement("code");
        hintBadge.className = "badge bg-secondary-subtle text-secondary";
        hintBadge.textContent = String(pairing.key_hint || "-");

        const syncInfo = document.createElement("span");
        syncInfo.textContent = pairing.last_handshake_at
            ? `${__t("bext_last_handshake", "Last verified handshake:")} ${pairing.last_handshake_at}`
            : __t("bext_never_connected", "Waiting for first handshake");

        const importedTotal = Number(pairing.imported_contacts_count || 0);
        const countInfo = document.createElement("span");
        countInfo.textContent = `${__t("bext_imported_count", "Imported contacts:")} ${importedTotal}`;

        details.append(hintBadge, syncInfo, countInfo);
        meta.append(heading, details);
        left.append(avatar, meta);

        const revokeBtn = document.createElement("button");
        revokeBtn.type = "button";
        revokeBtn.className = "btn btn-sm btn-outline-danger flex-shrink-0";
        revokeBtn.textContent = __t("bext_disconnect_btn", "Disconnect");
        const rowId = Number(pairing.id || 0);
        const rowLabel = String(pairing.device_label || "");
        revokeBtn.addEventListener("click", () => onRevoke(rowId, rowLabel));

        card.append(left, revokeBtn);
        return card;
    }

    async function loadPairingsList() {
        const container = document.getElementById("bext-pairings-list-container");
        if (!container) {
            return;
        }
        try {
            const res = await root.AmmonlyApiClient.raw(apiUrl("/api/v1/user/browser-extension/status"));
            const json = await res.json();
            const pairings = Array.isArray(json?.data?.pairings) ? json.data.pairings : [];
            container.replaceChildren();
            if (!res.ok || pairings.length === 0) {
                container.appendChild(buildEmptyStateNode());
                return;
            }
            for (const item of pairings) {
                container.appendChild(buildPairingCardNode(item, handleRevokePairing));
            }
        } catch (err) {
            console.error("[BrowserExtensionSetup] Failed loading pairings:", err);
        }
    }

    async function handleRevokePairing(id, label) {
        const prompt = `${__t("bext_disconnect_confirm", "Revoke pairing for browser")} "${label}"?`;
        if (!id || !(await askConfirm(prompt))) {
            return;
        }
        try {
            const res = await root.AmmonlyApiClient.raw(apiUrl(`/api/v1/user/browser-extension/pairings/${id}`), {
                method: "DELETE",
                headers: { "X-CSRF-Token": readCsrf() },
            });
            if (res.ok) {
                await loadPairingsList();
            } else {
                notifyToast("danger", "Failed to revoke browser extension pairing.");
            }
        } catch {
            notifyToast("danger", "Network error while revoking pairing.");
        }
    }

    async function handleCreatePairing() {
        const input = document.getElementById("input-bext-device-label");
        const btn = document.getElementById("btn-bext-generate-package");
        const label = String(input?.value || "").trim() || "Chrome Workstation";
        if (btn) btn.disabled = true;

        try {
            const res = await root.AmmonlyApiClient.raw(apiUrl("/api/v1/user/browser-extension/pair"), {
                method: "POST",
                headers: { "X-CSRF-Token": readCsrf() },
                body: { device_label: label },
            });
            const json = await res.json();
            if (!res.ok || !json?.data?.download_url) {
                const errMsg = root.AmmonlyApiClient?.extractError?.(json, "Unable to generate pairing package.")
                    || "Unable to generate pairing package.";
                notifyToast("danger", errMsg);
                return;
            }
            document.getElementById("bext-create-form-section")?.classList.add("d-none");
            document.getElementById("bext-download-result-section")?.classList.remove("d-none");

            const hintEl = document.getElementById("bext-result-key-hint");
            if (hintEl) hintEl.textContent = String(json.data.pairing?.key_hint || "-");

            const dlLink = document.getElementById("btn-bext-download-zip");
            if (dlLink) {
                dlLink.setAttribute("href", sanitizeDownloadPath(String(json.data.download_url)));
            }
            const xpiBase = String(json.data.xpi_url || "/api/v1/user/browser-extension/xpi");
            document.getElementById("btn-bext-install-xpi")
                ?.setAttribute("href", sanitizeDownloadPath(xpiBase));
            document.getElementById("btn-bext-save-xpi")
                ?.setAttribute("href", sanitizeDownloadPath(`${xpiBase}?download=1`));
            const tokenInput = document.getElementById("input-bext-pairing-token");
            liveHandshakeToken = String(json.data.pairing_token || "");
            if (tokenInput) {
                tokenInput.value = liveHandshakeToken;
            }
            await loadPairingsList();
        } catch {
            notifyToast("danger", "Network error while generating extension package.");
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function bindZeroClipboardPairingResponder(modal) {
        root.addEventListener?.("message", (event) => {
            if (event.source !== root || event.origin !== root.location?.origin) return;
            const msg = event.data;
            if (!msg || msg.source !== "ammonly-bext-probe" || msg.type !== "AMMONLY_BEXT_PAIRING_HANDSHAKE_REQ") {
                return;
            }
            const port = event.ports?.[0];
            if (!port) return;
            const resultSec = document.getElementById("bext-download-result-section");
            const isReady = Boolean(
                liveHandshakeToken && modal && (!resultSec || !resultSec.classList.contains("d-none"))
            );
            if (!isReady) {
                port.postMessage({ type: "AMMONLY_CRM_PAIRING_UNAVAILABLE" });
                return;
            }
            port.postMessage({ type: "AMMONLY_CRM_PAIRING_OFFER", pairing_token: liveHandshakeToken });
            notifyToast(
                "success",
                __t("bext_one_click_paired_toast", "Browser paired automatically via 1-Click Web-Handshake.")
            );
            loadPairingsList();
        });
    }

    function initSetupModal() {
        const modal = document.getElementById("modal-browser-extension-setup");
        if (!modal) {
            return;
        }
        bindZeroClipboardPairingResponder(modal);
        modal.addEventListener("show.bs.modal", loadPairingsList);
        modal.addEventListener("hidden.bs.modal", () => {
            liveHandshakeToken = "";
            const tokenInput = document.getElementById("input-bext-pairing-token");
            if (tokenInput) tokenInput.value = "";
        });
        document.getElementById("btn-bext-switch-to-new")?.addEventListener("click", () => {
            switchToTab("tab-bext-new-package");
        });
        document.getElementById("btn-bext-generate-package")?.addEventListener("click", handleCreatePairing);
        document.getElementById("btn-bext-copy-token")?.addEventListener("click", () => {
            const tokenVal = document.getElementById("input-bext-pairing-token")?.value || "";
            if (!tokenVal) return;
            root.navigator?.clipboard?.writeText?.(tokenVal);
            notifyToast("success", __t("bext_token_copied_toast", "Pairing token copied to clipboard."));
        });
        document.getElementById("btn-bext-back-to-form")?.addEventListener("click", () => {
            liveHandshakeToken = "";
            const tokenInput = document.getElementById("input-bext-pairing-token");
            if (tokenInput) tokenInput.value = "";
            document.getElementById("bext-download-result-section")?.classList.add("d-none");
            document.getElementById("bext-create-form-section")?.classList.remove("d-none");
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initSetupModal);
    } else {
        initSetupModal();
    }
})(typeof globalThis !== "undefined" ? globalThis : window);
