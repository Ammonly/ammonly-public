/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Proxmox-style Cluster Join Token preview, pairing, ping, and unpairing controller
 * for `/panel/server/instances`.
 */
(function initServerInstancesCluster(globalScope) {
    const doc = globalScope.document;
    if (!doc) {
        return;
    }

    function readCsrfToken() {
        const meta = doc.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute("content") || "") : "";
    }

    function resolveApiBase(root) {
        let configured = String(root.getAttribute("data-api-base") || "/api/v1/panel/server/instances");
        while (configured.endsWith("/")) configured = configured.slice(0, -1);
        return configured;
    }

    async function sendJsonRequest(url, method, bodyObj) {
        const headers = {
            "Accept": "application/json",
            "X-Requested-With": "XMLHttpRequest",
        };
        const csrf = readCsrfToken();
        if (csrf !== "") {
            headers["X-CSRF-Token"] = csrf;
        }
        const options = { method, headers, credentials: "same-origin" };
        if (bodyObj !== null && bodyObj !== undefined) {
            headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(bodyObj);
        }
        const response = await globalScope.fetch(url, options);
        let parsed = {};
        try {
            parsed = await response.json();
        } catch (_err) {
            parsed = {};
        }
        return { ok: response.ok, status: response.status, payload: parsed };
    }

    function showBanner(el, message, variant) {
        if (!el) {
            return;
        }
        el.className = "alert alert-" + variant + " mb-3";
        el.textContent = message;
    }

    function updateRowStatusBadge(root, tierId, reachable) {
        const row = root.querySelector('[data-tier-row="' + String(tierId) + '"]');
        const badge = row ? row.querySelector("[data-tier-status-badge]") : null;
        if (!badge) {
            return;
        }
        badge.className = reachable
            ? "badge bg-success-subtle text-success-emphasis"
            : "badge bg-warning-subtle text-warning-emphasis";
        badge.textContent = reachable ? "Active" : "Unreachable";
    }

    function extractErrorMessage(payload, fallback) {
        if (!payload || typeof payload !== "object") {
            return fallback;
        }
        if (typeof payload.error === "string" && payload.error !== "") {
            return payload.error;
        }
        if (payload.error && typeof payload.error.message === "string") {
            return payload.error.message;
        }
        return fallback;
    }

    function bindCopyCommandButton() {
        const copyBtn = doc.getElementById("btn-copy-join-cmd");
        const cmdCode = doc.getElementById("code-join-token-cmd");
        if (!copyBtn || !cmdCode) {
            return;
        }
        copyBtn.addEventListener("click", async () => {
            const text = (cmdCode.textContent || "").trim();
            if (text === "" || !globalScope.navigator || !globalScope.navigator.clipboard) {
                return;
            }
            try {
                await globalScope.navigator.clipboard.writeText(text);
                const labelSpan = copyBtn.querySelector("[data-copy-label]");
                const original = labelSpan ? labelSpan.textContent : "";
                if (labelSpan) {
                    labelSpan.textContent = copyBtn.getAttribute("data-copied-text") || "Copied!";
                    globalScope.setTimeout(() => {
                        labelSpan.textContent = original;
                    }, 1800);
                }
            } catch (_err) {
                showBanner(doc.getElementById("cluster-action-feedback"), "Clipboard access unavailable.", "warning");
            }
        });
    }

    function setNodeTextById(id, value) {
        const node = doc.getElementById(id);
        if (node) {
            node.textContent = value || "-";
        }
    }

    function setModalErrorState(modalError, msg) {
        if (!modalError) {
            return;
        }
        if (!msg) {
            modalError.classList.add("d-none");
            modalError.textContent = "";
            return;
        }
        modalError.classList.remove("d-none");
        modalError.textContent = msg;
    }

    function renderPreviewNodeFields(d, verifiedFingerprint) {
        const tierSummary = String(d.tier_name || d.tier_label || d.tier || "-")
            + " (#" + String(d.tier_id || "") + ")";
        setNodeTextById("preview-node-tier", tierSummary);
        setNodeTextById("preview-node-uuid", String(d.node_uuid || "-"));
        setNodeTextById("preview-node-web", String(d.web_url || "-"));
        setNodeTextById("preview-node-api", String(d.api_base_url || "-"));
        setNodeTextById("preview-node-fp", verifiedFingerprint);
        setNodeTextById("preview-node-tls", String(d.tls_cert_fingerprint || "System CA trust store"));
        setNodeTextById("preview-node-exp", String(d.expires_at || d.expires_at_iso || "-"));
    }

    async function handlePreviewTokenClick(ctx) {
        const rawToken = ctx.tokenInput.value.trim();
        if (rawToken === "") {
            setModalErrorState(ctx.modalError, "Please paste an AMMONLY-JOIN-v1 token first.");
            return;
        }
        ctx.previewBtn.disabled = true;
        setModalErrorState(ctx.modalError, "");
        try {
            const res = await sendJsonRequest(ctx.apiBase + "/preview-token", "POST", { join_token: rawToken });
            if (!res.ok || !res.payload?.data) {
                setModalErrorState(ctx.modalError, extractErrorMessage(res.payload, "Failed to decode Join Token."));
                return;
            }
            const d = res.payload.data;
            ctx.verifiedFingerprint = String(d.fingerprint || "");
            renderPreviewNodeFields(d, ctx.verifiedFingerprint);
            ctx.previewCard?.classList.remove("d-none");
            if (d.is_expired) {
                setModalErrorState(
                    ctx.modalError,
                    "This Join Token has already expired. Generate a fresh token on the remote node."
                );
                ctx.verifiedFingerprint = "";
            }
        } catch (_err) {
            setModalErrorState(ctx.modalError, "Network error while verifying Join Token.");
        } finally {
            ctx.previewBtn.disabled = false;
        }
    }

    async function handleConfirmPairClick(ctx) {
        const rawToken = ctx.tokenInput.value.trim();
        if (rawToken === "" || ctx.verifiedFingerprint === "") {
            return;
        }
        ctx.confirmBtn.disabled = true;
        setModalErrorState(ctx.modalError, "");
        try {
            const res = await sendJsonRequest(ctx.apiBase + "/pair", "POST", {
                join_token: rawToken,
                expected_fingerprint: ctx.verifiedFingerprint,
            });
            if (!res.ok) {
                setModalErrorState(ctx.modalError, extractErrorMessage(res.payload, "Remote tier handshake failed."));
                ctx.confirmBtn.disabled = false;
                return;
            }
            globalScope.location.reload();
        } catch (_err) {
            setModalErrorState(ctx.modalError, "Network error while pairing remote tier.");
            ctx.confirmBtn.disabled = false;
        }
    }

    async function handleClusterPingClick(btn, root, apiBase, feedbackBanner) {
        const tierId = btn.getAttribute("data-cluster-ping");
        if (!tierId) {
            return;
        }
        btn.disabled = true;
        try {
            const res = await sendJsonRequest(apiBase + "/" + encodeURIComponent(tierId) + "/ping", "POST", {});
            if (res.ok && res.payload?.data) {
                const info = res.payload.data;
                const reachable = Boolean(info.reachable);
                const stateLabel = reachable ? "Reachable" : "Unreachable";
                const variant = reachable ? "success" : "warning";
                updateRowStatusBadge(root, tierId, reachable);
                showBanner(
                    feedbackBanner,
                    "Tier #" + tierId + " (" + String(info.tier || "") + "): "
                        + stateLabel + " (" + String(info.latency_ms ?? 0) + " ms)",
                    variant
                );
            } else {
                showBanner(feedbackBanner, extractErrorMessage(res.payload, "Health check failed."), "danger");
            }
        } catch (_err) {
            showBanner(feedbackBanner, "Network error while probing tier health.", "danger");
        } finally {
            btn.disabled = false;
        }
    }

    async function handleClusterUnpairClick(btn, apiBase, feedbackBanner) {
        const tierId = btn.getAttribute("data-cluster-unpair");
        const label = btn.getAttribute("data-tier-label") || ("Tier #" + tierId);
        const confirmMsg = "Unpair remote node '" + label + "' and revoke its cluster keys?";
        if (!tierId || !globalScope.confirm(confirmMsg)) {
            return;
        }
        btn.disabled = true;
        try {
            const unpairUrl = apiBase + "/" + encodeURIComponent(tierId) + "/pair";
            const res = await sendJsonRequest(unpairUrl, "DELETE", null);
            if (res.ok) {
                globalScope.location.reload();
                return;
            }
            showBanner(feedbackBanner, extractErrorMessage(res.payload, "Failed to unpair node."), "danger");
        } catch (_err) {
            showBanner(feedbackBanner, "Network error while unpairing node.", "danger");
        } finally {
            btn.disabled = false;
        }
    }

    function bindClusterControls() {
        const root = doc.getElementById("server-instances-root");
        if (!root) {
            return;
        }

        bindCopyCommandButton();
        const apiBase = resolveApiBase(root);
        const feedbackBanner = doc.getElementById("cluster-action-feedback");
        const ctx = {
            apiBase,
            tokenInput: doc.getElementById("input-cluster-join-token"),
            previewBtn: doc.getElementById("btn-preview-join-token"),
            previewCard: doc.getElementById("cluster-preview-card"),
            modalError: doc.getElementById("cluster-modal-error"),
            trustCheck: doc.getElementById("chk-trust-fingerprint"),
            confirmBtn: doc.getElementById("btn-confirm-pair-node"),
            verifiedFingerprint: "",
        };

        if (ctx.trustCheck && ctx.confirmBtn) {
            ctx.trustCheck.addEventListener("change", () => {
                ctx.confirmBtn.disabled = !(ctx.trustCheck.checked && ctx.verifiedFingerprint !== "");
            });
        }

        ctx.tokenInput?.addEventListener("input", () => {
            ctx.verifiedFingerprint = "";
            ctx.previewCard?.classList.add("d-none");
            if (ctx.trustCheck) {
                ctx.trustCheck.checked = false;
            }
            if (ctx.confirmBtn) {
                ctx.confirmBtn.disabled = true;
            }
            setModalErrorState(ctx.modalError, "");
        });

        if (ctx.previewBtn && ctx.tokenInput) {
            ctx.previewBtn.addEventListener("click", () => handlePreviewTokenClick(ctx));
        }
        if (ctx.confirmBtn && ctx.tokenInput) {
            ctx.confirmBtn.addEventListener("click", () => handleConfirmPairClick(ctx));
        }
        root.querySelectorAll("[data-cluster-ping]").forEach((btn) => {
            btn.addEventListener("click", () => handleClusterPingClick(btn, root, apiBase, feedbackBanner));
        });
        root.querySelectorAll("[data-cluster-unpair]").forEach((btn) => {
            btn.addEventListener("click", () => handleClusterUnpairClick(btn, apiBase, feedbackBanner));
        });
        root.querySelectorAll("[data-cluster-indexing-toggle]").forEach((chk) => {
            chk.addEventListener("change", () => handleIndexingToggleChange(chk, root, apiBase, feedbackBanner));
        });
    }

    async function handleIndexingToggleChange(chk, root, apiBase, feedbackBanner) {
        const tierId = chk.getAttribute("data-cluster-indexing-toggle");
        const tierName = chk.getAttribute("data-tier-name") || ("Tier #" + tierId);
        if (!tierId) {
            return;
        }
        const desired = Boolean(chk.checked);
        chk.disabled = true;
        try {
            const url = apiBase + "/" + encodeURIComponent(tierId) + "/indexing";
            const res = await sendJsonRequest(url, "PATCH", { is_search_indexable: desired });
            if (!res.ok) {
                chk.checked = !desired;
                showBanner(feedbackBanner, extractErrorMessage(res.payload, "Failed to update indexing."), "danger");
                return;
            }
            const badge = root.querySelector('[data-tier-indexing-badge="' + String(tierId) + '"]');
            if (badge) {
                badge.className = desired
                    ? "badge bg-success-subtle text-success-emphasis"
                    : "badge bg-secondary-subtle text-secondary-emphasis";
                badge.textContent = desired ? "Indexable" : "Blocked (noindex)";
            }
            showBanner(
                feedbackBanner,
                tierName + ": " + (desired ? "Google search indexing enabled." : "Blocked via X-Robots-Tag: noindex."),
                desired ? "success" : "info"
            );
        } catch (_err) {
            chk.checked = !desired;
            showBanner(feedbackBanner, "Network error while updating tier indexing policy.", "danger");
        } finally {
            chk.disabled = false;
        }
    }

    if (doc.readyState === "loading") {
        doc.addEventListener("DOMContentLoaded", bindClusterControls);
    } else {
        bindClusterControls();
    }
})(globalThis);
