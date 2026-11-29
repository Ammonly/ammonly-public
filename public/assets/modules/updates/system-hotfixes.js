/*! For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Frontend controller for List 2 (Manual Versionless Hotfixes via ZIP or HTTPS URL) on `/system/updates`.
 */
(function () {
    function tr(key, fallback) {
        const resolved = globalThis.AmmonlyUtils?.t?.(key);
        return resolved && resolved !== key ? resolved : fallback || key;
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

    function resolveCsrfToken(doc) {
        if (typeof globalThis.AmmonlySystemUpdates?.resolveCsrfToken === "function") {
            return globalThis.AmmonlySystemUpdates.resolveCsrfToken(doc);
        }
        const meta = doc?.querySelector?.('meta[name="csrf-token"]');
        if (meta && typeof meta.getAttribute === "function") {
            return String(meta.getAttribute("content") || "").trim();
        }
        const input = doc?.querySelector?.('input[name="_csrf"]');
        return input?.value ? String(input.value).trim() : "";
    }

    function showBanner(bannerEl, variant, message) {
        if (!bannerEl) return;
        bannerEl.className = `alert alert-${variant} mb-3`;
        bannerEl.textContent = String(message || "");
    }

    function extractApiError(payload, fallbackKey) {
        const msg = payload?.error?.message || payload?.error;
        return msg ? String(msg) : tr(fallbackKey, fallbackKey);
    }

    function renderHotfixPreviewHtml(preview) {
        const tier = escapeHtml(String(preview.active_tier || "panel").toUpperCase());
        const patchId = escapeHtml(preview.patch_id || "hotfix");
        const title = escapeHtml(preview.title || "");
        const curVer = escapeHtml(preview.current_system_version || "0.0.1");
        const keyId = escapeHtml(preview.signing_key_id || "—");
        const sha = escapeHtml(preview.package_sha256 || "");
        const updList = Array.isArray(preview.files_to_update) ? preview.files_to_update : [];
        const delList = Array.isArray(preview.files_to_delete) ? preview.files_to_delete : [];
        const filesHtml = updList
            .slice(0, 12)
            .map((f) => `<div class="text-success font-monospace">+ ${escapeHtml(f)}</div>`)
            .concat(delList.map((f) => `<div class="text-danger font-monospace">- ${escapeHtml(f)}</div>`))
            .join("");

        return (
            '<div class="border rounded p-2 bg-body-tertiary">' +
            `<div class="mb-1"><strong>${escapeHtml(tr("Target Tier", "Target Tier"))}:</strong> ` +
            `<span class="badge bg-indigo-lt text-indigo">${tier}</span></div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Patch ID", "Patch ID"))}:</strong> ` +
            `<code>${patchId}</code>${title ? " — " + title : ""}</div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Installed System Version", "System Version"))}:</strong> ` +
            `<code class="fw-bold">v${curVer}</code> ` +
            '<span class="badge bg-success-lt text-success">' +
            `${escapeHtml(tr("Version stays unchanged", "Version stays unchanged"))}</span></div>` +
            `<div class="mb-1"><strong>${escapeHtml(tr("Signing Key ID", "Signing Key ID"))}:</strong> ` +
            `<code>${keyId}</code></div>` +
            `<div class="mb-1"><strong>SHA-256:</strong> <code class="text-break">${sha}</code></div>` +
            `<div class="mt-2 pt-1 border-top">${filesHtml}</div>` +
            "</div>"
        );
    }

    function bindWorkspaceTabs(doc, workspace) {
        const btnRel = doc.getElementById("tab-btn-releases");
        const btnHf = doc.getElementById("tab-btn-hotfixes");
        const paneRel = doc.getElementById("tab-pane-releases");
        const paneHf = doc.getElementById("tab-pane-hotfixes");
        if (!btnRel || !btnHf || !paneRel || !paneHf) return;

        const activateTab = function (tabName) {
            const isHf = tabName === "hotfixes";
            workspace.dataset.activeTab = isHf ? "hotfixes" : "releases";
            btnRel.classList.toggle("active", !isHf);
            btnRel.classList.toggle("fw-semibold", !isHf);
            btnRel.setAttribute("aria-selected", isHf ? "false" : "true");
            btnHf.classList.toggle("active", isHf);
            btnHf.classList.toggle("fw-semibold", isHf);
            btnHf.setAttribute("aria-selected", isHf ? "true" : "false");
            paneRel.classList.toggle("d-none", isHf);
            paneHf.classList.toggle("d-none", !isHf);
        };

        btnRel.addEventListener("click", () => activateTab("releases"));
        btnHf.addEventListener("click", () => activateTab("hotfixes"));
    }

    function bindSourceModeSwitch(ctx) {
        if (!ctx.modeZipBtn || !ctx.modeUrlBtn || !ctx.zipForm || !ctx.urlForm) return;
        const setMode = function (mode) {
            const isUrl = mode === "url";
            ctx.modeZipBtn.classList.toggle("active", !isUrl);
            ctx.modeUrlBtn.classList.toggle("active", isUrl);
            ctx.zipForm.classList.toggle("d-none", isUrl);
            ctx.urlForm.classList.toggle("d-none", !isUrl);
            ctx.resetPreview();
        };
        ctx.modeZipBtn.addEventListener("click", () => setMode("zip"));
        ctx.modeUrlBtn.addEventListener("click", () => setMode("url"));
    }

    function presentPreview(ctx, data) {
        if (ctx.previewDetails) ctx.previewDetails.innerHTML = renderHotfixPreviewHtml(data);
        if (ctx.previewPanel) ctx.previewPanel.classList.remove("d-none");

        const writable = Boolean(data.writable_in_place);
        if (ctx.dockerBox) ctx.dockerBox.classList.toggle("d-none", writable);
        if (ctx.applyControls) ctx.applyControls.classList.toggle("d-none", !writable);
        if (!writable) {
            ctx.setToken("");
            if (ctx.dockerCliInput) ctx.dockerCliInput.value = String(data.docker_cli_hint || "");
            showBanner(
                ctx.bannerEl,
                "warning",
                tr("Hotfix verified. Container filesystem is read-only — copy the host CLI command below.")
            );
            return;
        }
        ctx.setToken(String(data.staging_token || ""));
        showBanner(ctx.bannerEl, "info", tr("Hotfix verified. Confirm backup to apply without changing version."));
    }

    async function submitInspectRequest(ctx, endpoint, fetchOptions, submitBtn, fallbackErrKey, netErrKey) {
        if (submitBtn) submitBtn.disabled = true;
        ctx.resetPreview();
        try {
            const res = await globalThis.fetch(`${ctx.basePath}${endpoint}`, fetchOptions);
            const payload = await res.json();
            if (!res.ok || !payload.success || !payload.data) {
                showBanner(ctx.bannerEl, "danger", extractApiError(payload, fallbackErrKey));
                return;
            }
            presentPreview(ctx, payload.data);
        } catch {
            showBanner(ctx.bannerEl, "danger", tr(netErrKey));
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    function bindZipInspectForm(ctx) {
        if (!ctx.zipForm) return;
        ctx.zipForm.addEventListener("submit", function (ev) {
            ev.preventDefault();
            const files = ctx.zipInput?.files;
            if (!files || files.length === 0) {
                showBanner(ctx.bannerEl, "warning", tr("Please select a .zip hotfix archive first."));
                return;
            }
            const fd = new FormData();
            fd.append("package", files[0]);
            fd.append("targetTier", ctx.selectedTier);
            const headers = { "X-CSRF-Token": resolveCsrfToken(ctx.doc), "Accept": "application/json" };
            return submitInspectRequest(
                ctx,
                "/api/v1/system/updates/hotfixes/inspect",
                { method: "POST", headers, body: fd, credentials: "same-origin" },
                ctx.zipSubmitBtn,
                "Hotfix verification failed.",
                "Network error while inspecting hotfix archive."
            );
        });
    }

    function bindUrlInspectForm(ctx) {
        if (!ctx.urlForm) return;
        ctx.urlForm.addEventListener("submit", function (ev) {
            ev.preventDefault();
            const urlVal = String(ctx.urlInput?.value || "").trim();
            const shaVal = String(ctx.shaInput?.value || "").trim();
            if (!urlVal) {
                showBanner(ctx.bannerEl, "warning", tr("Please enter a valid https:// hotfix link."));
                return;
            }
            const headers = {
                "Content-Type": "application/json",
                "X-CSRF-Token": resolveCsrfToken(ctx.doc),
                "Accept": "application/json",
            };
            const body = JSON.stringify({ url: urlVal, targetTier: ctx.selectedTier, expectedSha256: shaVal || null });
            return submitInspectRequest(
                ctx,
                "/api/v1/system/updates/hotfixes/inspect-url",
                { method: "POST", headers, body, credentials: "same-origin" },
                ctx.urlSubmitBtn,
                "Remote hotfix verification failed.",
                "Network error while downloading remote hotfix."
            );
        });
    }

    function redirectToHotfixTab(ctx) {
        const reloadUrl = `${ctx.basePath}/system/updates?tier=${encodeURIComponent(ctx.selectedTier)}&tab=hotfixes`;
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(reloadUrl, "/system/updates");
    }

    function bindApplyButton(ctx) {
        if (!ctx.applyBtn) return;
        ctx.applyBtn.addEventListener("click", async function () {
            const token = ctx.getToken();
            if (!token || !ctx.confirmCheckbox?.checked) return;
            ctx.applyBtn.disabled = true;
            try {
                const headers = {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": resolveCsrfToken(ctx.doc),
                    "Accept": "application/json",
                };
                const body = JSON.stringify({ stagingToken: token, targetTier: ctx.selectedTier, confirmBackup: true });
                const res = await globalThis.fetch(`${ctx.basePath}/api/v1/system/updates/hotfixes/apply`, {
                    method: "POST",
                    headers,
                    body,
                    credentials: "same-origin",
                });
                const payload = await res.json();
                if (!res.ok || !payload.success) {
                    showBanner(ctx.bannerEl, "danger", extractApiError(payload, "Hotfix installation failed."));
                    ctx.resetPreview();
                    return;
                }
                ctx.resetPreview();
                showBanner(ctx.bannerEl, "success", tr("Hotfix applied successfully. System version unchanged."));
                redirectToHotfixTab(ctx);
            } catch {
                showBanner(ctx.bannerEl, "danger", tr("Unexpected error while applying hotfix."));
            }
        });
    }

    function bindCancelButton(ctx) {
        if (!ctx.cancelBtn) return;
        ctx.cancelBtn.addEventListener("click", async function () {
            const tok = ctx.getToken();
            ctx.resetPreview();
            if (!tok) return;
            const url =
                `${ctx.basePath}/api/v1/system/updates/staged/${encodeURIComponent(tok)}` +
                `?tier=${encodeURIComponent(ctx.selectedTier)}`;
            try {
                await globalThis.fetch(url, {
                    method: "DELETE",
                    headers: { "X-CSRF-Token": resolveCsrfToken(ctx.doc), "Accept": "application/json" },
                    credentials: "same-origin",
                });
            } catch (err) {
                if (globalThis.console && typeof globalThis.console.warn === "function") {
                    globalThis.console.warn("[SystemHotfixes] Discard staged token notice:", err);
                }
            }
            showBanner(ctx.bannerEl, "secondary", tr("Staged hotfix package discarded."));
        });
    }

    function initHotfixesWorkspace(rootDoc) {
        const doc = rootDoc || globalThis.document;
        const workspace = doc?.getElementById?.("system-updates-workspace");
        if (!workspace) return null;

        bindWorkspaceTabs(doc, workspace);
        let stagingToken = "";
        const ctx = {
            doc,
            selectedTier: String(workspace.dataset.selectedTier || "panel"),
            basePath: String(workspace.dataset.basePath || ""),
            bannerEl: doc.getElementById("hotfix-feedback-banner"),
            modeZipBtn: doc.getElementById("btn-hotfix-mode-zip"),
            modeUrlBtn: doc.getElementById("btn-hotfix-mode-url"),
            zipForm: doc.getElementById("hotfix-inspect-zip-form"),
            zipInput: doc.getElementById("hotfix-zip-input"),
            zipSubmitBtn: doc.getElementById("btn-inspect-hotfix-zip"),
            urlForm: doc.getElementById("hotfix-inspect-url-form"),
            urlInput: doc.getElementById("hotfix-url-input"),
            shaInput: doc.getElementById("hotfix-sha256-input"),
            urlSubmitBtn: doc.getElementById("btn-inspect-hotfix-url"),
            previewPanel: doc.getElementById("hotfix-preview-panel"),
            previewDetails: doc.getElementById("hotfix-preview-details"),
            dockerBox: doc.getElementById("hotfix-docker-readonly-box"),
            dockerCliInput: doc.getElementById("hotfix-docker-cli-input"),
            applyControls: doc.getElementById("hotfix-writable-apply-controls"),
            confirmCheckbox: doc.getElementById("confirm-hotfix-backup-checkbox"),
            applyBtn: doc.getElementById("btn-apply-staged-hotfix"),
            cancelBtn: doc.getElementById("btn-cancel-staged-hotfix"),
            getToken: () => stagingToken,
            setToken: (tok) => {
                stagingToken = tok;
            },
            resetPreview: () => {
                stagingToken = "";
                if (ctx.previewPanel) ctx.previewPanel.classList.add("d-none");
                if (ctx.previewDetails) ctx.previewDetails.innerHTML = "";
                if (ctx.confirmCheckbox) ctx.confirmCheckbox.checked = false;
                if (ctx.applyBtn) ctx.applyBtn.disabled = true;
            },
        };

        const copyCliBtn = doc.getElementById("btn-copy-hotfix-cli");
        if (copyCliBtn && ctx.dockerCliInput) {
            copyCliBtn.addEventListener("click", function () {
                const cmd = String(ctx.dockerCliInput.value || "");
                const writer = globalThis.navigator?.clipboard?.writeText;
                if (cmd && typeof writer === "function") {
                    writer.call(globalThis.navigator.clipboard, cmd).then(function () {
                        showBanner(ctx.bannerEl, "success", tr("Docker host command copied to clipboard."));
                    });
                }
            });
        }
        if (ctx.confirmCheckbox && ctx.applyBtn) {
            ctx.confirmCheckbox.addEventListener("change", function () {
                ctx.applyBtn.disabled = !(ctx.confirmCheckbox.checked && stagingToken !== "");
            });
        }

        bindSourceModeSwitch(ctx);
        bindZipInspectForm(ctx);
        bindUrlInspectForm(ctx);
        bindApplyButton(ctx);
        bindCancelButton(ctx);

        return { renderHotfixPreviewHtml, resetPreview: ctx.resetPreview };
    }

    globalThis.AmmonlySystemHotfixes = {
        init: initHotfixesWorkspace,
        renderHotfixPreviewHtml: renderHotfixPreviewHtml,
    };

    if (globalThis.document && globalThis.document.readyState !== "loading") {
        initHotfixesWorkspace(globalThis.document);
    } else if (globalThis.document && typeof globalThis.document.addEventListener === "function") {
        globalThis.document.addEventListener("DOMContentLoaded", function () {
            initHotfixesWorkspace(globalThis.document);
        });
    }
})();
