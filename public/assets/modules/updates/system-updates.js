/*! For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Frontend controller for Panel System Updates (`/system/updates`).
 *
 * Handles serial copy, Joomla-style chunked `.zip` upload & Ed25519 inspection,
 * two-phase backup/file swap + isolated HTTP schema finalization, cancellation, and modal close.
 */
(function () {
    const CHUNK_SIZE_BYTES = 4 * 1024 * 1024;

    function tr(key, fallback) {
        const resolved = globalThis.AmmonlyUtils?.t?.(key);
        return resolved && resolved !== key ? resolved : (fallback || key);
    }

    function escapeHtml(raw) {
        if (typeof globalThis.AmmonlyUtils?.escapeHtml === "function") {
            return globalThis.AmmonlyUtils.escapeHtml(String(raw ?? ""));
        }
        return String(raw ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#39;");
    }

    function resolveCsrfToken(rootDoc) {
        const doc = rootDoc || globalThis.document;
        if (!doc || typeof doc.querySelector !== "function") return "";
        const meta = doc.querySelector('meta[name="csrf-token"]');
        if (meta && typeof meta.getAttribute === "function") {
            return String(meta.getAttribute("content") || "").trim();
        }
        return String(doc.querySelector('input[name="_csrf"]')?.value || "").trim();
    }

    function generateHexId() {
        if (typeof globalThis.crypto?.getRandomValues === "function") {
            const bytes = new Uint8Array(16);
            globalThis.crypto.getRandomValues(bytes);
            return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
        }
        let out = "";
        while (out.length < 32) out += Math.floor(Math.random() * 16).toString(16);
        return out.slice(0, 32);
    }

    function formatBytes(bytes) {
        const num = Number(bytes) || 0;
        if (num < 1024) return `${num} B`;
        return num < 1048576 ? `${(num / 1024).toFixed(1)} KB` : `${(num / 1048576).toFixed(2)} MB`;
    }

    function showBanner(bannerEl, variant, message) {
        if (!bannerEl) return;
        bannerEl.className = `alert alert-${variant} mb-3`;
        bannerEl.textContent = String(message || "");
    }

    function updateProgress(ctx, percent, labelText) {
        if (!ctx.progressWrap) return;
        const clamped = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)));
        ctx.progressWrap.classList.remove("d-none");
        if (ctx.progressLabel) ctx.progressLabel.textContent = String(labelText || "");
        if (ctx.progressPct) ctx.progressPct.textContent = `${clamped}%`;
        if (ctx.progressBar?.style) ctx.progressBar.style.width = `${clamped}%`;
        if (typeof ctx.progressBar?.setAttribute === "function") {
            ctx.progressBar.setAttribute("aria-valuenow", String(clamped));
        }
    }

    function hideProgress(ctx) {
        if (ctx.progressWrap) ctx.progressWrap.classList.add("d-none");
    }

    function renderStagedPreviewHtml(preview) {
        const curVer = escapeHtml(preview.current_version || "0.0.1");
        const targetVer = escapeHtml(preview.target_version || "");
        const tier = escapeHtml(String(preview.active_tier || "panel").toUpperCase());
        const fileName = escapeHtml(preview.package_filename || "package.zip");
        const sizeStr = escapeHtml(formatBytes(preview.package_size_bytes));
        const sha = escapeHtml(preview.package_sha256 || "");
        const keyId = escapeHtml(preview.signing_key_id || "—");
        const addCnt = Number(preview.files_to_update_count) || 0;
        const delCnt = Number(preview.files_to_delete_count) || 0;
        const sqlCnt = Number(preview.schema_changes_count) || 0;

        return (
            '<div class="border rounded p-2 bg-body-tertiary">' +
            `<div class="mb-1"><strong>${escapeHtml(tr("Target Tier", "Target Tier"))}:</strong> ` +
            `<span class="badge bg-indigo-lt text-indigo">${tier}</span></div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Version Upgrade", "Version Upgrade"))}:</strong> ` +
            `<code class="fw-bold">v${curVer} &rarr; v${targetVer}</code></div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Archive", "Archive"))}:</strong> ` +
            `${fileName} (${sizeStr})</div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Signing Key ID", "Signing Key ID"))}:</strong> ` +
            `<code>${keyId}</code></div>` +
            `<div class="mb-1"><strong>SHA-256:</strong> <code class="text-break">${sha}</code></div>` +
            `<div><strong>${escapeHtml(tr("Planned Changes", "Planned Changes"))}:</strong> ` +
            `<span class="text-success">+${addCnt}</span> / ` +
            `<span class="text-danger">-${delCnt}</span> / SQL: ${sqlCnt}</div></div>`
        );
    }

    function extractApiError(payload, fallbackKey) {
        const msg = payload?.error?.message || payload?.error;
        return msg ? String(msg) : tr(fallbackKey, fallbackKey);
    }

    function bindCopySerialButton(copyBtn, bannerEl) {
        if (!copyBtn) return;
        copyBtn.addEventListener("click", function () {
            const serial = String(copyBtn.dataset.serial || "");
            const writer = globalThis.navigator?.clipboard?.writeText;
            if (!serial || typeof writer !== "function") return;
            writer.call(globalThis.navigator.clipboard, serial).then(function () {
                showBanner(bannerEl, "success", tr("System serial number copied to clipboard."));
            });
        });
    }

    async function uploadPackageInChunks(ctx, file) {
        const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE_BYTES));
        const uploadId = generateHexId();
        const safeName = String(file.name || "update-package.zip");
        let lastPayload = null;

        for (let idx = 0; idx < totalChunks; idx++) {
            const slice = file.slice(idx * CHUNK_SIZE_BYTES, Math.min(file.size, (idx + 1) * CHUNK_SIZE_BYTES));
            const label = `${tr("Uploading update archive...", "Uploading...")} (${idx + 1}/${totalChunks})`;
            updateProgress(ctx, Math.round(((idx + 1) / totalChunks) * 90), label);

            const fd = new FormData();
            fd.append("uploadId", uploadId);
            fd.append("chunkIndex", String(idx));
            fd.append("totalChunks", String(totalChunks));
            fd.append("fileName", safeName);
            fd.append("targetTier", ctx.selectedTier);
            fd.append("chunk", slice, safeName);

            const res = await globalThis.fetch(`${ctx.basePath}/api/v1/system/updates/upload-chunk`, {
                method: "POST",
                headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), "Accept": "application/json" },
                body: fd,
                credentials: "same-origin",
            });
            lastPayload = await res.json();
            if (!res.ok || !lastPayload.success) return { ok: false, payload: lastPayload };
        }
        return { ok: true, payload: lastPayload };
    }

    async function uploadSingleInspect(ctx, file) {
        updateProgress(ctx, 50, tr("Verifying signature & inspecting archive...", "Inspecting archive..."));
        const formData = new FormData();
        formData.append("package", file);
        formData.append("targetTier", ctx.selectedTier);

        const res = await globalThis.fetch(`${ctx.basePath}/api/v1/system/updates/inspect`, {
            method: "POST",
            headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), "Accept": "application/json" },
            body: formData,
            credentials: "same-origin",
        });
        const payload = await res.json();
        return { ok: res.ok && Boolean(payload.success), payload };
    }

    function bindInspectSubmit(ctx) {
        if (!ctx.inspectForm) return;
        ctx.inspectForm.addEventListener("submit", async function (ev) {
            ev.preventDefault();
            const file = ctx.zipInput?.files?.[0];
            if (!file) {
                showBanner(ctx.bannerEl, "warning", tr("Please select a .zip update package first."));
                return;
            }
            if (ctx.inspectBtn) ctx.inspectBtn.disabled = true;
            ctx.resetPreviewState();

            try {
                const useChunks = typeof file.slice === "function" && Number(file.size) > CHUNK_SIZE_BYTES;
                const { ok, payload } = useChunks
                    ? await uploadPackageInChunks(ctx, file)
                    : await uploadSingleInspect(ctx, file);
                if (!ok || !payload?.data?.ready_to_install) {
                    showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Package verification failed."));
                    return;
                }
                updateProgress(ctx, 100, tr("Package verified.", "Package verified."));
                ctx.setStagingToken(String(payload.data.staging_token || ""));
                if (ctx.previewDetails) ctx.previewDetails.innerHTML = renderStagedPreviewHtml(payload.data);
                if (ctx.previewPanel) ctx.previewPanel.classList.remove("d-none");
                showBanner(ctx.bannerEl, "info", tr("Update package verified. Confirm backup to install."));
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Network error while inspecting update archive."));
            } finally {
                hideProgress(ctx);
                if (ctx.inspectBtn) ctx.inspectBtn.disabled = false;
            }
        });
    }

    function handleSuccessfulApply(ctx, newVer) {
        const verEl = ctx.doc.getElementById("current-tier-version");
        if (verEl && newVer !== "") verEl.textContent = `v${newVer}`;
        ctx.resetPreviewState();
        if (ctx.zipInput) ctx.zipInput.value = "";
        showBanner(
            ctx.bannerEl,
            "success",
            `${tr("System successfully updated to version", "Updated to version")} v${newVer}.`
        );
        const reloadUrl = `${ctx.basePath}/system/updates?tier=${encodeURIComponent(ctx.selectedTier)}`;
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(reloadUrl, "/system/updates");
    }

    async function requestPhaseTwoFinalize(ctx, finalizeToken) {
        updateProgress(ctx, 75, tr("Synchronizing database schema & caches...", "Synchronizing schema..."));
        const res = await globalThis.fetch(`${ctx.basePath}/api/v1/system/updates/finalize`, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-Token": resolveCsrfToken(ctx.doc),
                "Accept": "application/json",
            },
            body: JSON.stringify({ finalizeToken, targetTier: ctx.selectedTier }),
            credentials: "same-origin",
        });
        const payload = await res.json();
        return { ok: res.ok && Boolean(payload.success), payload };
    }

    function bindApplyClick(ctx) {
        if (!ctx.applyBtn) return;
        ctx.applyBtn.addEventListener("click", async function () {
            const token = ctx.getStagingToken();
            if (!token || !ctx.confirmCheckbox?.checked) return;
            ctx.applyBtn.disabled = true;
            updateProgress(ctx, 35, tr("Creating safety backup & swapping system files...", "Swapping files..."));

            try {
                const res = await globalThis.fetch(`${ctx.basePath}/api/v1/system/updates/apply`, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-Token": resolveCsrfToken(ctx.doc),
                        "Accept": "application/json",
                    },
                    body: JSON.stringify({
                        stagingToken: token,
                        targetTier: ctx.selectedTier,
                        confirmBackup: true,
                        deferFinalize: true,
                    }),
                    credentials: "same-origin",
                });
                let payload = await res.json();
                if (!res.ok || !payload.success) {
                    showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Update installation failed."));
                    ctx.resetPreviewState();
                    return;
                }
                if (payload.data?.status === "pending_finalize" && payload.data?.finalize_token) {
                    const fin = await requestPhaseTwoFinalize(ctx, String(payload.data.finalize_token));
                    if (!fin.ok) {
                        showBanner(ctx.bannerEl, "danger", extractApiError(fin.payload, "Update installation failed."));
                        ctx.resetPreviewState();
                        return;
                    }
                    payload = fin.payload;
                }
                updateProgress(ctx, 100, tr("Update complete.", "Update complete."));
                handleSuccessfulApply(ctx, String(payload.data?.to_version || ""));
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Unexpected error while applying update."));
            } finally {
                hideProgress(ctx);
            }
        });
    }

    function bindCancelClick(ctx) {
        if (!ctx.cancelBtn) return;
        ctx.cancelBtn.addEventListener("click", async function () {
            const tokenToDiscard = ctx.getStagingToken();
            ctx.resetPreviewState();
            if (!tokenToDiscard) return;
            const url =
                `${ctx.basePath}/api/v1/system/updates/staged/${encodeURIComponent(tokenToDiscard)}` +
                `?tier=${encodeURIComponent(ctx.selectedTier)}`;
            try {
                await globalThis.fetch(url, {
                    method: "DELETE",
                    headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), "Accept": "application/json" },
                    credentials: "same-origin",
                });
            } catch (err) {
                globalThis.console?.warn?.("[SystemUpdates] Discard staged token notice:", err);
            }
            showBanner(ctx.bannerEl, "secondary", tr("Staged update package discarded."));
        });
    }

    function bindModalDismiss(doc, modalSlot) {
        const closeLogModal = () => {
            if (modalSlot) modalSlot.innerHTML = "";
        };
        doc.addEventListener("click", function (ev) {
            if (ev.target?.closest?.("[data-close-update-modal]")) closeLogModal();
        });
        doc.addEventListener("keydown", function (ev) {
            if (ev.key === "Escape") closeLogModal();
        });
    }

    function initSystemUpdatesWorkspace(rootDoc) {
        const doc = rootDoc || globalThis.document;
        const workspace = doc?.getElementById?.("system-updates-workspace");
        if (!workspace) return null;

        let activeStagingToken = "";
        const ctx = {
            doc,
            selectedTier: String(workspace.dataset.selectedTier || "panel"),
            basePath: String(workspace.dataset.basePath || ""),
            bannerEl: doc.getElementById("update-feedback-banner"),
            progressWrap: doc.getElementById("update-progress-wrap"),
            progressLabel: doc.getElementById("update-progress-label"),
            progressPct: doc.getElementById("update-progress-pct"),
            progressBar: doc.getElementById("update-progress-bar"),
            inspectForm: doc.getElementById("update-inspect-form"),
            zipInput: doc.getElementById("update-zip-input"),
            inspectBtn: doc.getElementById("btn-inspect-package"),
            previewPanel: doc.getElementById("staged-preview-panel"),
            previewDetails: doc.getElementById("staged-preview-details"),
            confirmCheckbox: doc.getElementById("confirm-backup-checkbox"),
            applyBtn: doc.getElementById("btn-apply-staged-update"),
            cancelBtn: doc.getElementById("btn-cancel-staged-update"),
            getStagingToken: () => activeStagingToken,
            setStagingToken: (tok) => {
                activeStagingToken = tok;
            },
            resetPreviewState: () => {
                activeStagingToken = "";
                if (ctx.previewPanel) ctx.previewPanel.classList.add("d-none");
                if (ctx.previewDetails) ctx.previewDetails.innerHTML = "";
                if (ctx.confirmCheckbox) ctx.confirmCheckbox.checked = false;
                if (ctx.applyBtn) ctx.applyBtn.disabled = true;
            },
        };

        bindCopySerialButton(doc.getElementById("btn-copy-serial"), ctx.bannerEl);
        if (ctx.confirmCheckbox && ctx.applyBtn) {
            ctx.confirmCheckbox.addEventListener("change", function () {
                ctx.applyBtn.disabled = !(ctx.confirmCheckbox.checked && activeStagingToken !== "");
            });
        }
        bindInspectSubmit(ctx);
        bindApplyClick(ctx);
        bindCancelClick(ctx);
        bindModalDismiss(doc, doc.getElementById("update-log-modal-slot"));

        return { resetPreviewState: ctx.resetPreviewState, renderStagedPreviewHtml, resolveCsrfToken };
    }

    globalThis.AmmonlySystemUpdates = {
        init: initSystemUpdatesWorkspace,
        renderStagedPreviewHtml,
        resolveCsrfToken,
        CHUNK_SIZE_BYTES,
    };

    if (globalThis.document && globalThis.document.readyState !== "loading") {
        initSystemUpdatesWorkspace(globalThis.document);
    } else if (typeof globalThis.document?.addEventListener === "function") {
        globalThis.document.addEventListener("DOMContentLoaded", function () {
            initSystemUpdatesWorkspace(globalThis.document);
        });
    }
})();
