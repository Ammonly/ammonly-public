/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file tinyasr-integration-admin.js
 * @description 1-Click Voice Packs, Language Activation, Surface Scope, Offline Upload, and Live Test panel
 *              for `#80 Integrations` (`driver = tinyasr_local`).
 */
(function () {
    const POPULAR_LANGS = new Set(["pl", "en", "de", "fr", "es", "it", "uk", "cs", "sk", "nl"]);
    const CHUNK_BYTES = 1048576;

    const tr = (key, fb) => {
        const d = globalThis.__AMMONLY_I18N__;
        if (d && (d[`ai_copilot.${key}`] || d[key])) return d[`ai_copilot.${key}`] || d[key];
        const v = globalThis.AmmonlyUtils?.t?.(`ai_copilot.${key}`);
        return v && v !== `ai_copilot.${key}` ? v : fb;
    };

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    };

    const parseRecordId = () => {
        const parts = String(globalThis.location?.pathname || "").split("/").filter(Boolean);
        for (let i = parts.length - 1; i >= 0; i--) {
            if (/^\d+$/.test(parts[i])) return Number.parseInt(parts[i], 10);
        }
        return 0;
    };

    const isTinyAsrRecordPage = () => {
        if (!String(globalThis.location?.pathname || "").includes("integrations")) return false;
        const driverInput = document.querySelector('[name="driver"], #field-driver, [data-field-name="driver"]');
        const rawText = driverInput
            ? `${driverInput.value || ""} ${driverInput.textContent || ""}`
            : String(document.body?.textContent || "");
        return rawText.includes("tinyasr_local") || rawText.includes("TinyASR");
    };

    const apiCall = async (subPath, method = "GET", body = null) => {
        const rawEndpoint = `/api/v1${subPath}`;
        const url = globalThis.AmmonlyUtils?.prefixPath
            ? globalThis.AmmonlyUtils.prefixPath(rawEndpoint)
            : `${(document.body?.dataset?.basePath || "").replace(/\/$/, "")}${rawEndpoint}`;
        const appTier = globalThis.AmmonlyUtils?.resolveActiveTierSlug?.()
            || document.body?.dataset?.appTier || "panel";
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method,
            headers: { "X-App-Tier": appTier, "X-Target-Tier": appTier },
            body,
        });
        const json = await res.json().catch(() => ({ success: false }));
        return { ok: res.ok && json.success !== false, json };
    };

    const arrayBufferToBase64 = (buffer) => {
        const bytes = new Uint8Array(buffer);
        let binary = "";
        for (let i = 0; i < bytes.length; i += 0x8000) {
            binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
        }
        return btoa(binary);
    };

    const syncStandardFormFields = (state) => {
        const setVal = (n, v) => {
            const inp = document.querySelector(`[name="${n}"], #field-${n}`);
            if (inp && "value" in inp) inp.value = v;
        };
        setVal("status", state.status || "inactive");
        setVal("setup_status", state.setup_status || "requires_configuration");
        setVal("target_tiers", state.target_tiers || "panel,workspace,cms");
        setVal("config_parameters", JSON.stringify({
            packs_ready: Boolean(state.packs_ready), default_language: state.default_language || "en",
            enabled_languages: state.enabled_languages || [], installed_packs: state.installed_packs || [],
            cms_guest_forms: Boolean(state.cms_guest_forms), surfaces: state.surfaces || {},
        }, null, 2));
        globalThis.AmmonlyTinyAsr?.refreshRuntimeConfig?.({
            enabled: state.status === "active" && Boolean(state.packs_ready), adminPreview: true,
            defaultLanguage: state.default_language || "pl", enabledLanguages: state.enabled_languages || [],
            languages: (state.languages || []).filter((l) => l.enabled || l.installed),
            surfaces: state.surfaces || {},
        });
    };

    async function uploadFileInChunks(recordId, file, setAlert, applyState) {
        const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_BYTES));
        for (let idx = 0; idx < totalChunks; idx++) {
            const pct = Math.round(((idx + 1) / totalChunks) * 100);
            setAlert(`${tr("tinyasr_offline_uploading", "Uploading & verifying pack...")} ${pct}%`, "info");
            const slice = await file.slice(idx * CHUNK_BYTES, (idx + 1) * CHUNK_BYTES).arrayBuffer();
            const res = await apiCall(`/integrations/${recordId}/asr-packs/upload-chunk`, "POST", {
                fileName: file.name,
                chunkIndex: idx,
                totalChunks,
                chunkBase64: arrayBufferToBase64(slice),
                autoActivate: true,
                syncTiers: true,
            });
            if (!res.ok) {
                setAlert(globalThis.AmmonlyApiClient.extractError(res.json, "Upload failed."), "danger");
                return;
            }
            if (idx === totalChunks - 1 && res.json?.data) {
                setAlert(tr("tinyasr_pack_ready_ok", "Voice pack verified (SHA-256) and distributed."), "success");
                applyState(res.json.data);
            }
        }
    }

    function buildLanguageCard(lang, recordId, installLangs, applyState, setAlert) {
        const col = el("div", "col-12 col-md-6 col-xl-4");
        const box = el("div", "border rounded p-2 d-flex align-items-center justify-content-between gap-2");
        const left = el("label", "d-flex align-items-center gap-2 mb-0 flex-grow-1 cursor-pointer");
        const chk = el("input", "form-check-input m-0 js-tinyasr-lang-chk");
        chk.type = "checkbox";
        chk.value = lang.code;
        chk.checked = Boolean(lang.enabled);
        chk.disabled = !lang.installed;

        const meta = el("div", "lh-sm");
        const title = `${lang.code.toUpperCase()} — ${lang.native} (${lang.name})`;
        meta.append(
            el("div", "fw-semibold small", title),
            el("div", "text-body-secondary extra-small", `${lang.packFile} · ${lang.mb} MB`)
        );
        left.append(chk, meta);

        const right = el("div", "d-flex align-items-center gap-1 flex-shrink-0");
        if (lang.installed) {
            const bCls = lang.enabled ? "badge bg-success-lt" : "badge bg-azure-lt";
            const bTxt = lang.enabled
                ? tr("tinyasr_badge_active", "Enabled")
                : tr("tinyasr_badge_installed", "Installed");
            const btnDel = el("button", "btn btn-icon btn-sm btn-ghost-danger", "");
            btnDel.type = "button";
            btnDel.title = tr("tinyasr_btn_remove_pack", "Remove pack from disk");
            btnDel.appendChild(el("i", "bi bi-trash"));
            btnDel.addEventListener("click", async () => {
                btnDel.disabled = true;
                const url = `/integrations/${recordId}/asr-packs/${encodeURIComponent(lang.packFile)}`;
                const delRes = await apiCall(url, "DELETE");
                btnDel.disabled = false;
                if (delRes.ok) applyState(delRes.json.data);
                else setAlert(globalThis.AmmonlyApiClient.extractError(delRes.json, "Delete failed."), "danger");
            });
            right.append(el("span", bCls, bTxt), btnDel);
        } else {
            const btnDl = el("button", "btn btn-sm btn-outline-primary py-1 px-2",
                tr("tinyasr_btn_download_on", "Download & Enable"));
            btnDl.type = "button";
            btnDl.addEventListener("click", () => installLangs([lang.code], btnDl));
            right.appendChild(btnDl);
        }

        box.append(left, right);
        col.appendChild(box);
        return col;
    }

    function buildManagerPanel(recordId) {
        let currentState = null;
        let showAllLanguages = false;

        const card = el("div", "card border-primary-subtle shadow-sm my-3");
        card.id = "tinyasr-integration-manager";
        const header = el("div", "card-header d-flex flex-wrap align-items-center justify-content-between gap-2");
        const titleWrap = el("div");
        const titleRow = el("div", "d-flex align-items-center gap-2 fw-bold");
        titleRow.append(el("i", "bi bi-mic-fill text-primary"), el("span", "", tr("tinyasr_panel_title",
            "TinyASR Voice Packs & Dictation Manager (On-Device CPU / WASM)")));
        titleWrap.append(titleRow, el("div", "small text-body-secondary", tr("tinyasr_panel_subtitle",
            "Zero GPU and zero cloud calls: speech recognition runs locally in the browser.")));

        const headerActions = el("div", "d-flex flex-wrap align-items-center gap-2");
        const statusBadge = el("span", "badge bg-secondary-lt", "...");
        const btnQuickPlEn = el("button", "btn btn-sm btn-primary", tr("tinyasr_quick_pl_en",
            "1-Click Setup: Download PL + EN & Activate"));
        btnQuickPlEn.type = "button";
        headerActions.append(statusBadge, btnQuickPlEn);
        header.append(titleWrap, headerActions);

        const body = el("div", "card-body");
        const alertBox = el("div", "alert d-none py-2 px-3 small mb-3");
        const langSection = el("div", "mb-3");
        const configSection = el("div", "border-top pt-3 mb-3");
        const offlineSection = el("div", "border-top pt-3 mb-3");
        const testSection = el("div", "border-top pt-3");
        body.append(alertBox, langSection, configSection, offlineSection, testSection);
        card.append(header, body);

        const setAlert = (msg, kind = "info") => {
            alertBox.className = msg ? `alert alert-${kind} py-2 px-3 small mb-3` : "alert d-none";
            alertBox.textContent = msg || "";
        };

        const installLangs = async (codes, btn) => {
            if (btn) btn.disabled = true;
            setAlert(tr("tinyasr_btn_downloading", "Downloading & verifying SHA-256..."), "info");
            const res = await apiCall(`/integrations/${recordId}/asr-packs/install`, "POST", {
                languages: codes,
                autoActivate: true,
                syncTiers: true,
            });
            if (btn) btn.disabled = false;
            if (!res.ok) {
                setAlert(globalThis.AmmonlyApiClient.extractError(res.json, "Download failed."), "danger");
                return;
            }
            setAlert(tr("tinyasr_pack_ready_ok", "Voice pack verified (SHA-256) and distributed."), "success");
            applyState(res.json.data);
        };

        btnQuickPlEn.addEventListener("click", () => installLangs(["pl", "en"], btnQuickPlEn));

        const renderLanguages = (state) => {
            langSection.replaceChildren();
            const list = (state.languages || []).filter((l) =>
                showAllLanguages || POPULAR_LANGS.has(l.code) || l.installed || l.enabled
            );
            const grid = el("div", "row g-2");
            list.forEach((lang) => {
                grid.appendChild(buildLanguageCard(lang, recordId, installLangs, applyState, setAlert));
            });

            const toggleBtn = el("button", "btn btn-sm btn-ghost-secondary mt-2", showAllLanguages
                ? tr("tinyasr_hide_extra_langs", "Show popular languages only")
                : tr("tinyasr_show_all_langs", "Show all supported languages"));
            toggleBtn.type = "button";
            toggleBtn.addEventListener("click", () => {
                showAllLanguages = !showAllLanguages;
                renderLanguages(currentState);
            });
            langSection.append(grid, toggleBtn);
        };

        const renderConfigControls = (state) => {
            configSection.replaceChildren();
            const row = el("div", "row g-3");
            const colLeft = el("div", "col-12 col-lg-4");
            colLeft.appendChild(el("label", "form-label small fw-semibold mb-1",
                tr("tinyasr_default_lang", "Default fallback language")));

            const defSelect = el("select", "form-select form-select-sm mb-2");
            const installed = (state.languages || []).filter((l) => l.installed);
            const options = installed.length
                ? installed
                : [{ code: "pl", native: "Polski" }, { code: "en", native: "English" }];
            options.forEach((l) => {
                const opt = el("option", "", `${l.code.toUpperCase()} — ${l.native}`);
                opt.value = l.code;
                if (l.code === state.default_language) opt.selected = true;
                defSelect.appendChild(opt);
            });
            colLeft.appendChild(defSelect);

            colLeft.appendChild(el("label", "form-label small fw-semibold mb-1",
                tr("tinyasr_target_tiers", "Active tiers (CSV)")));
            const tiersInp = el("input", "form-control form-control-sm");
            tiersInp.type = "text";
            tiersInp.value = state.target_tiers || "panel,workspace,cms";
            colLeft.appendChild(tiersInp);

            const colRight = el("div", "col-12 col-lg-8");
            colRight.appendChild(el("div", "form-label small fw-semibold mb-2",
                tr("tinyasr_surfaces_heading", "Where to display the microphone button")));
            const surf = state.surfaces || {};
            const mkCheck = (labelKey, fallback, val) => {
                const wrap = el("label", "form-check form-switch mb-1");
                const input = el("input", "form-check-input");
                input.type = "checkbox";
                input.checked = Boolean(val);
                wrap.append(input, el("span", "form-check-label small", tr(labelKey, fallback)));
                colRight.appendChild(wrap);
                return input;
            };
        const chkInputs = mkCheck("tinyasr_surf_inputs", "Text inputs", surf.form_inputs !== false);
            const chkNotes = mkCheck("tinyasr_surf_notes", "Notes", surf.textareas_and_notes !== false);
            const chkEd = mkCheck("tinyasr_surf_editors", "Editors & Mail", surf.rich_editors_and_mail !== false);
            const chkChat = mkCheck("tinyasr_surf_chat", "AI & Chats", surf.chat_and_inquiries !== false);
            const chkGuests = mkCheck("tinyasr_surf_cms_guests", "CMS guests", Boolean(state.cms_guest_forms));

            const isAct = state.status === "active";
            const toggleLabel = isAct
                ? tr("tinyasr_btn_disable", "Disable Integration")
                : tr("tinyasr_btn_enable", "Enable Integration");
            const btnSave = el("button", "btn btn-sm btn-primary",
                tr("tinyasr_btn_save_sync", "Save Configuration & Sync Tiers"));
            btnSave.type = "button";
            const btnToggle = el("button",
                `btn btn-sm ${isAct ? "btn-outline-warning" : "btn-outline-success"}`, toggleLabel);
            btnToggle.type = "button";
            btnToggle.disabled = !state.packs_ready && !isAct;

        const submitConfig = async (desiredStatus, triggerBtn) => {
                const selectedLangs = [...card.querySelectorAll(".js-tinyasr-lang-chk:checked")].map((c) => c.value);
                triggerBtn.disabled = true;
                const res = await apiCall(`/integrations/${recordId}/asr-config`, "PUT", {
                    enabledLanguages: selectedLangs, defaultLanguage: defSelect.value || "pl",
                    status: desiredStatus, targetTiers: tiersInp.value.trim() || "panel,workspace,cms",
                    cmsGuestForms: chkGuests.checked, formInputs: chkInputs.checked,
                    textareasAndNotes: chkNotes.checked, richEditorsAndMail: chkEd.checked,
                    chatAndInquiries: chkChat.checked, syncTiers: true,
                });
                triggerBtn.disabled = false;
                if (!res.ok) {
                    setAlert(globalThis.AmmonlyApiClient.extractError(res.json, "Save failed."), "danger");
                    return;
                }
                setAlert(tr("tinyasr_saved_ok", "TinyASR configuration saved and synchronized."), "success");
                applyState(res.json.data);
            };

            const saveStatus = state.packs_ready ? "active" : "inactive";
            btnSave.addEventListener("click", () => submitConfig(saveStatus, btnSave));
            btnToggle.addEventListener("click", () => submitConfig(isAct ? "inactive" : "active", btnToggle));

            const actionBar = el("div", "d-flex flex-wrap align-items-center gap-2 mt-3");
            actionBar.append(btnSave, btnToggle);
            colRight.appendChild(actionBar);
            row.append(colLeft, colRight);
            configSection.appendChild(row);
        };

        const ensureOfflineAndTestDom = () => {
            if (offlineSection.childElementCount === 0) {
                offlineSection.appendChild(el("label", "form-label small fw-semibold mb-1",
                    tr("tinyasr_offline_label", "Offline / Air-Gapped Pack Upload (.tzf.gz / .onnx.gz / .tpar.gz)")));
                const fileInput = el("input", "form-control form-control-sm");
                fileInput.type = "file";
                fileInput.accept = ".gz,application/gzip";
                fileInput.addEventListener("change", async () => {
                    const file = fileInput.files?.[0];
                    if (!file) return;
                    fileInput.disabled = true;
                    await uploadFileInChunks(recordId, file, setAlert, applyState);
                    fileInput.disabled = false;
                    fileInput.value = "";
                });
                offlineSection.appendChild(fileInput);
            }
            if (testSection.childElementCount === 0) {
                testSection.appendChild(el("label", "form-label small fw-semibold mb-1",
                    tr("tinyasr_test_heading", "Live Microphone Test")));
                const testArea = el("textarea", "form-control form-control-sm");
                testArea.rows = 2;
                testArea.dataset.asr = "force";
                testArea.placeholder = tr("tinyasr_test_placeholder", "Click the microphone icon and speak...");
                testSection.appendChild(testArea);
                globalThis.AmmonlyTinyAsr?.scan?.(testSection);
            }
        };

        const applyState = (state) => {
            currentState = state;
            const isActive = state.status === "active" && state.packs_ready;
            const langSummary = (state.enabled_languages || []).join(", ").toUpperCase();
            statusBadge.className = isActive ? "badge bg-success-lt" : "badge bg-secondary-lt";
            statusBadge.textContent = isActive
                ? `${tr("tinyasr_status_active", "Active")} (${langSummary})`
                : tr("tinyasr_status_inactive", "Inactive");
            const plEnReady = (state.enabled_languages || []).includes("pl")
                && (state.enabled_languages || []).includes("en") && isActive;
            btnQuickPlEn.classList.toggle("d-none", plEnReady);
            renderLanguages(state);
            renderConfigControls(state);
            ensureOfflineAndTestDom();
            syncStandardFormFields(state);
        };

        apiCall(`/integrations/${recordId}/asr-status`, "GET").then((res) => {
            if (res.ok && res.json?.data) applyState(res.json.data);
        });

        return card;
    }

    function mountTinyAsrAdminPanel() {
        if (!isTinyAsrRecordPage() || document.getElementById("tinyasr-integration-manager")) return;
        const recordId = parseRecordId();
        const host = recordId > 0
            ? document.querySelector("main .container-fluid, .page-body .container-xl, main")
            : null;
        if (host) host.prepend(buildManagerPanel(recordId));
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", mountTinyAsrAdminPanel);
    else mountTinyAsrAdminPanel();
    document.addEventListener("htmx:afterSettle", mountTinyAsrAdminPanel);
})();
