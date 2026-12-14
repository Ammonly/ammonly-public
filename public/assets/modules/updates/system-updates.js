/*! For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** Frontend controller for Panel System Updates (`/system/updates`). */
(function () {
    const CHUNK_SIZE_BYTES = 4 * 1024 * 1024;
    const tr = (key, fb) => {
        const res = globalThis.AmmonlyUtils?.t?.(key);
        return res && res !== key ? res : (fb || key);
    };
    const escapeHtml = (raw) => typeof globalThis.AmmonlyUtils?.escapeHtml === "function"
        ? globalThis.AmmonlyUtils.escapeHtml(String(raw ?? ""))
        : String(raw ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#39;");
    const resolveCsrfToken = (rootDoc) => {
        const doc = rootDoc || globalThis.document;
        if (!doc || typeof doc.querySelector !== "function") return "";
        const meta = doc.querySelector('meta[name="csrf-token"]');
        if (meta && typeof meta.getAttribute === "function") return String(meta.getAttribute("content") || "").trim();
        return String(doc.querySelector('input[name="_csrf"]')?.value || "").trim();
    };
    const generateHexId = () => {
        if (typeof globalThis.crypto?.getRandomValues === "function") {
            const bytes = new Uint8Array(16);
            globalThis.crypto.getRandomValues(bytes);
            return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
        }
        let out = "";
        while (out.length < 32) out += Math.floor(Math.random() * 16).toString(16);
        return out.slice(0, 32);
    };
    const formatBytes = (bytes) => {
        const num = Number(bytes) || 0;
        if (num < 1024) return `${num} B`;
        return num < 1048576 ? `${(num / 1024).toFixed(1)} KB` : `${(num / 1048576).toFixed(2)} MB`;
    };
    const showBanner = (bannerEl, variant, message) => {
        if (!bannerEl) return;
        bannerEl.className = `alert alert-${variant} mb-3`;
        bannerEl.textContent = String(message || "");
    };

    const updateProgress = (ctx, percent, labelText) => {
        if (!ctx.progressWrap) return;
        const clamped = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)));
        ctx.progressWrap.classList.remove("d-none");
        if (ctx.progressLabel) ctx.progressLabel.textContent = String(labelText || "");
        if (ctx.progressPct) ctx.progressPct.textContent = `${clamped}%`;
        if (ctx.progressBar?.style) ctx.progressBar.style.width = `${clamped}%`;
        ctx.progressBar?.setAttribute?.("aria-valuenow", String(clamped));
    };

    const hideProgress = (ctx) => ctx.progressWrap?.classList.add("d-none");
    const extractApiError = (payload, fb) => String(payload?.error?.message || payload?.error || tr(fb, fb));
    const jsonPostHeaders = (doc) => ({
        "Content-Type": "application/json", "X-CSRF-Token": resolveCsrfToken(doc), Accept: "application/json",
    });

    function renderOverlayNoticesHtml(preview) {
        const preserved = Array.isArray(preview.preserved_modified_files) ? preview.preserved_modified_files : [];
        const relFiles = Array.isArray(preview.release_overlay_files_to_clean)
            ? preview.release_overlay_files_to_clean : [];
        let html = "";
        if (preserved.length > 0) {
            const sample = preserved.slice(0, 5).map((p) => `<code>${escapeHtml(p)}</code>`).join(", ");
            const msg = escapeHtml(tr("Locally modified core files preserved untouched", "Preserved custom edits"));
            html += `<div class="alert alert-info py-1 px-2 mt-2 mb-0 small"><strong>${msg} (${preserved.length}):` +
                `</strong> ${sample}</div>`;
        }
        if (relFiles.length > 0) {
            const sample = relFiles.slice(0, 5).map((p) => `<code>${escapeHtml(p)}</code>`).join(", ");
            const msg = escapeHtml(tr("Temporary extensions/release files to clean", "extensions/release cleanup"));
            html += `<div class="alert alert-warning py-1 px-2 mt-2 mb-0 small"><strong>${msg} (${relFiles.length}):` +
                `</strong> ${sample}</div>`;
        }
        return html;
    }

    function renderStagedPreviewHtml(preview) {
        const curVer = escapeHtml(preview.current_version || "—");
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
            `<span class="text-success">+${addCnt}</span> / <span class="text-danger">-${delCnt}</span> ` +
            `/ SQL: ${sqlCnt}</div>${renderOverlayNoticesHtml(preview)}</div>`
        );
    }

    function bindHeaderControls(ctx) {
        const copyBtn = ctx.doc.getElementById("btn-copy-serial");
        copyBtn?.addEventListener("click", () => {
            const serial = String(copyBtn.dataset.serial || "");
            const writer = globalThis.navigator?.clipboard?.writeText;
            if (!serial || typeof writer !== "function") return;
            writer.call(globalThis.navigator.clipboard, serial).then(() => {
                showBanner(ctx.bannerEl, "success", tr("System serial number copied to clipboard."));
            });
        });

        const verityBtn = ctx.doc.getElementById("btn-verify-integrity");
        const reportBanner = ctx.doc.getElementById("integrity-report-banner") || ctx.bannerEl;
        verityBtn?.addEventListener("click", async () => {
            verityBtn.disabled = true;
            try {
                const res = await globalThis.AmmonlyApiClient.raw(
                    `${ctx.basePath}/api/v1/system/updates/verify-integrity`, {
                    method: "POST",
                    headers: jsonPostHeaders(ctx.doc),
                    body: JSON.stringify({ targetTier: ctx.selectedTier }),
                    credentials: "same-origin",
                });
                const payload = await res.json();
                if (!res.ok || !payload.success || !payload.data) {
                    return showBanner(reportBanner, "danger", extractApiError(payload, "Integrity check failed."));
                }
                const rpt = payload.data;
                if (!rpt.baseline_available) {
                    const msg = tr("No installed release manifest baseline found yet for this tier.");
                    return showBanner(reportBanner, "info", msg);
                }
                if (rpt.healthy) {
                    const okMsg = tr("File integrity verified: all tracked files match SHA-256 baseline.");
                    return showBanner(reportBanner, "success", `${okMsg} (${Number(rpt.verified_files) || 0})`);
                }
                const drift = [...(rpt.modified_files || []), ...(rpt.missing_files || [])].slice(0, 5).join(", ");
                showBanner(reportBanner, "warning", `${tr("File integrity drift detected on disk")}: ${drift}`);
            } catch {
                showBanner(reportBanner, "danger", tr("File integrity verification failed."));
            } finally {
                verityBtn.disabled = false;
            }
        });

        const zipBtn = ctx.doc.getElementById("btn-release-mode-zip");
        const urlBtn = ctx.doc.getElementById("btn-release-mode-url");
        if (!zipBtn || !urlBtn || !ctx.inspectForm || !ctx.urlForm) return;
        const switchMode = (isUrl) => {
            isUrl ? zipBtn.classList.remove("active") : zipBtn.classList.add("active");
            isUrl ? urlBtn.classList.add("active") : urlBtn.classList.remove("active");
            isUrl ? ctx.inspectForm.classList.add("d-none") : ctx.inspectForm.classList.remove("d-none");
            isUrl ? ctx.urlForm.classList.remove("d-none") : ctx.urlForm.classList.add("d-none");
            ctx.resetPreviewState();
        };
        zipBtn.addEventListener("click", () => switchMode(false));
        urlBtn.addEventListener("click", () => switchMode(true));
    }

    function activatePreviewFromPayload(ctx, payload, fallbackErrKey) {
        if (!payload?.success || !payload.data?.ready_to_install) {
            return showBanner(ctx.bannerEl, "danger", extractApiError(payload, fallbackErrKey));
        }
        ctx.setStagingToken(String(payload.data.staging_token || ""));
        if (ctx.previewDetails) ctx.previewDetails.innerHTML = renderStagedPreviewHtml(payload.data);
        ctx.previewPanel?.classList.remove("d-none");
        showBanner(ctx.bannerEl, "info", tr("Update package verified. Confirm backup to install."));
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
            const res = await globalThis.AmmonlyApiClient.raw(`${ctx.basePath}/api/v1/system/updates/upload-chunk`, {
                method: "POST",
                headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), Accept: "application/json" },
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
        const fd = new FormData();
        fd.append("package", file);
        fd.append("targetTier", ctx.selectedTier);
        const res = await globalThis.AmmonlyApiClient.raw(`${ctx.basePath}/api/v1/system/updates/inspect`, {
            method: "POST",
            headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), Accept: "application/json" },
            body: fd,
            credentials: "same-origin",
        });
        const payload = await res.json();
        return { ok: res.ok && Boolean(payload.success), payload };
    }

    function bindInspectSubmits(ctx) {
        ctx.inspectForm?.addEventListener("submit", async (ev) => {
            ev.preventDefault();
            const file = ctx.zipInput?.files?.[0];
            if (!file) return showBanner(ctx.bannerEl, "warning", tr("Please select a .zip update package first."));
            if (ctx.inspectBtn) ctx.inspectBtn.disabled = true;
            ctx.resetPreviewState();
            try {
                const useChunks = typeof file.slice === "function" && Number(file.size) > CHUNK_SIZE_BYTES;
                const { ok, payload } = useChunks
                    ? await uploadPackageInChunks(ctx, file)
                    : await uploadSingleInspect(ctx, file);
                if (!ok) return showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Verification failed."));
                updateProgress(ctx, 100, tr("Package verified.", "Package verified."));
                activatePreviewFromPayload(ctx, payload, "Package verification failed.");
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Network error while inspecting update archive."));
            } finally {
                hideProgress(ctx);
                if (ctx.inspectBtn) ctx.inspectBtn.disabled = false;
            }
        });

        ctx.urlForm?.addEventListener("submit", async (ev) => {
            ev.preventDefault();
            const urlVal = String(ctx.urlInput?.value || "").trim();
            if (!urlVal.toLowerCase().startsWith("https://")) {
                return showBanner(ctx.bannerEl, "warning", tr("Please enter a valid https:// release link."));
            }
            const shaVal = String(ctx.shaInput?.value || "").trim();
            const reqBody = { url: urlVal, targetTier: ctx.selectedTier };
            if (shaVal !== "") reqBody.expectedSha256 = shaVal;
            if (ctx.inspectUrlBtn) ctx.inspectUrlBtn.disabled = true;
            ctx.resetPreviewState();
            try {
                const res = await globalThis.AmmonlyApiClient.raw(`${ctx.basePath}/api/v1/system/updates/inspect-url`, {
                    method: "POST",
                    headers: jsonPostHeaders(ctx.doc),
                    body: JSON.stringify(reqBody),
                    credentials: "same-origin",
                });
                const payload = await res.json();
                if (!res.ok) return showBanner(ctx.bannerEl, "danger", extractApiError(payload, "URL check failed."));
                activatePreviewFromPayload(ctx, payload, "Remote release verification failed.");
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Network error while downloading remote release."));
            } finally {
                if (ctx.inspectUrlBtn) ctx.inspectUrlBtn.disabled = false;
            }
        });
    }

    function bindApplyAndCancel(ctx) {
        ctx.applyBtn?.addEventListener("click", async () => {
            const token = ctx.getStagingToken();
            if (!token || !ctx.confirmCheckbox?.checked) return;
            ctx.applyBtn.disabled = true;
            updateProgress(ctx, 35, tr("Creating safety backup & swapping system files...", "Swapping files..."));
            try {
                const res = await globalThis.AmmonlyApiClient.raw(`${ctx.basePath}/api/v1/system/updates/apply`, {
                    method: "POST",
                    headers: jsonPostHeaders(ctx.doc),
                    body: JSON.stringify({
                        stagingToken: token, targetTier: ctx.selectedTier, confirmBackup: true, deferFinalize: true,
                    }),
                    credentials: "same-origin",
                });
                let payload = await res.json();
                if (!res.ok || !payload.success) {
                    showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Update installation failed."));
                    return ctx.resetPreviewState();
                }
                if (payload.data?.status === "pending_finalize" && payload.data?.finalize_token) {
                    updateProgress(ctx, 75, tr("Synchronizing database schema & caches...", "Synchronizing schema..."));
                    const fRes = await globalThis.AmmonlyApiClient.raw(
                        `${ctx.basePath}/api/v1/system/updates/finalize`, {
                        method: "POST",
                        headers: jsonPostHeaders(ctx.doc),
                        body: JSON.stringify({
                            finalizeToken: String(payload.data.finalize_token), targetTier: ctx.selectedTier,
                        }),
                        credentials: "same-origin",
                    });
                    payload = await fRes.json();
                    if (!fRes.ok || !payload.success) {
                        showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Update installation failed."));
                        return ctx.resetPreviewState();
                    }
                }
                updateProgress(ctx, 100, tr("Update complete.", "Update complete."));
                const newVer = String(payload.data?.to_version || "");
                const verEl = ctx.doc.getElementById("current-tier-version");
                if (verEl && newVer !== "") verEl.textContent = `v${newVer}`;
                ctx.resetPreviewState();
                if (ctx.zipInput) ctx.zipInput.value = "";
                const okLabel = tr("System successfully updated to version", "Updated to version");
                showBanner(ctx.bannerEl, "success", `${okLabel} v${newVer}.`);
                const reloadUrl = `${ctx.basePath}/system/updates`;
                globalThis.AmmonlySafeRedirector?.safeRedirect?.(reloadUrl, "/system/updates");
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Unexpected error while applying update."));
            } finally {
                hideProgress(ctx);
            }
        });

        ctx.cancelBtn?.addEventListener("click", async () => {
            const tokenToDiscard = ctx.getStagingToken();
            ctx.resetPreviewState();
            if (!tokenToDiscard) return;
            const url = `${ctx.basePath}/api/v1/system/updates/staged/${encodeURIComponent(tokenToDiscard)}`;
            try {
                await globalThis.AmmonlyApiClient.raw(url, {
                    method: "DELETE",
                    headers: {
                        "X-CSRF-Token": resolveCsrfToken(ctx.doc),
                        Accept: "application/json",
                        ...(ctx.selectedTier ? { "X-Admin-Tier": ctx.selectedTier } : {}),
                    },
                    credentials: "same-origin",
                });
            } catch (err) {
                globalThis.console?.warn?.("[SystemUpdates] Discard staged token notice:", err);
            }
            showBanner(ctx.bannerEl, "secondary", tr("Staged update package discarded."));
        });
        const modalSlot = ctx.doc.getElementById("update-log-modal-slot");
        const closeLogModal = () => { if (modalSlot) modalSlot.innerHTML = ""; };
        ctx.doc.addEventListener("click", (ev) => {
            if (ev.target?.closest?.("[data-close-update-modal]")) closeLogModal();
        });
        ctx.doc.addEventListener("keydown", (ev) => { if (ev.key === "Escape") closeLogModal(); });
    }
    function initSystemUpdatesWorkspace(rootDoc) {
        const doc = rootDoc || globalThis.document;
        const workspace = doc?.getElementById?.("system-updates-workspace") || null;
        if (!workspace) return null;
        const getId = (id) => doc.getElementById(id);
        let activeStagingToken = "";
        const ctx = {
            doc, selectedTier: String(workspace.dataset.selectedTier || "panel"),
            basePath: String(workspace.dataset.basePath || ""), bannerEl: getId("update-feedback-banner"),
            progressWrap: getId("update-progress-wrap"), progressLabel: getId("update-progress-label"),
            progressPct: getId("update-progress-pct"), progressBar: getId("update-progress-bar"),
            inspectForm: getId("update-inspect-form"), zipInput: getId("update-zip-input"),
            inspectBtn: getId("btn-inspect-package"), urlForm: getId("update-inspect-url-form"),
            urlInput: getId("update-url-input"), shaInput: getId("update-sha256-input"),
            inspectUrlBtn: getId("btn-inspect-release-url"), previewPanel: getId("staged-preview-panel"),
            previewDetails: getId("staged-preview-details"), confirmCheckbox: getId("confirm-backup-checkbox"),
            applyBtn: getId("btn-apply-staged-update"), cancelBtn: getId("btn-cancel-staged-update"),
            getStagingToken: () => activeStagingToken,
            setStagingToken: (tok) => { activeStagingToken = tok; },
            resetPreviewState: () => {
                activeStagingToken = "";
                ctx.previewPanel?.classList.add("d-none");
                if (ctx.previewDetails) ctx.previewDetails.innerHTML = "";
                if (ctx.confirmCheckbox) ctx.confirmCheckbox.checked = false;
                if (ctx.applyBtn) ctx.applyBtn.disabled = true;
            },
        };
        bindHeaderControls(ctx);
        ctx.confirmCheckbox?.addEventListener("change", () => {
            if (ctx.applyBtn) ctx.applyBtn.disabled = !(ctx.confirmCheckbox.checked && activeStagingToken !== "");
        });
        bindInspectSubmits(ctx);
        bindApplyAndCancel(ctx);
        return { resetPreviewState: ctx.resetPreviewState, renderStagedPreviewHtml, resolveCsrfToken };
    }
    globalThis.AmmonlySystemUpdates = {
        init: initSystemUpdatesWorkspace, renderStagedPreviewHtml, resolveCsrfToken, CHUNK_SIZE_BYTES,
    };
    if (globalThis.document && globalThis.document.readyState !== "loading") {
        initSystemUpdatesWorkspace(globalThis.document);
    } else if (typeof globalThis.document?.addEventListener === "function") {
        globalThis.document.addEventListener("DOMContentLoaded", () => initSystemUpdatesWorkspace(globalThis.document));
    }
})();
