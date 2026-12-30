/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file public/assets/js/browser-extension-import.js
 * @description Executes the OWASP ASVS 5.0.0 Mutual HMAC handshake over a private MessageChannel port,
 * supports 1-click AI Copilot batch enrichment (OCR/STT/NIP), multi-entity review (`contacts`, `companies`,
 * `opportunities`, `tickets`), live WebClip forwarding to `#aiCopilotDrawer`, and signed `EXT_PURGE` wiping.
 */
(function (root) {
    const SNOOZE_KEY = "ammonly_bext_import_snoozed_v1";
    const __t = (key, fallback) => (root.AmmonlyUtils?.t || root.t)?.(key) ?? fallback ?? key;
    const notifyToast = (type, msg) => (root.AmmonlyUtils?.showToast || root.showToast)?.(type, msg);
    const apiUrl = (path) => (root.AmmonlyUtils?.prefixPath ? root.AmmonlyUtils.prefixPath(path) : path);
    const readCsrf = () => root.AmmonlyUtils?.getCsrfToken?.() || (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "");
    const detectDefaultEntity = () => "contacts";
    const mkEl = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = String(text);
        return n;
    };
    const CARD_FIELD_SPECS = [
        ["col-md-3", "First name", "first_name"], ["col-md-3", "Last name", "last_name"],
        ["col-md-3", "Job title / Subject", "job_title"], ["col-md-3", "Organization", "c_o"],
        ["col-md-3", "Tax ID (NIP)", "detected_nip"], ["col-md-3", "Email", "email"],
        ["col-md-3", "Phone", "phone"], ["col-md-3", "Website", "website"],
        ["col-md-3", "Secondary phone", "secondary_phone"], ["col-md-3", "Street", "address_street"],
        ["col-md-2", "Building", "address_building_number"], ["col-md-2", "Postal code", "address_postal_code"],
        ["col-md-2", "City", "address_city"], ["col-md-4", "Tags", "tags"],
        ["col-md-8", "Description / Notes", "description"],
    ];

    let extensionPort = null;
    let verifiedPairingId = "";
    let pendingItems = [];
    let candidateAnalysis = {};
    let pendingPurgeResolver = null;

    const postJsonApi = (path, payload) => root.AmmonlyApiClient.raw(apiUrl(path), {
        method: "POST",
        headers: { "X-CSRF-Token": readCsrf() },
        body: payload,
    });

    function updatePendingIndicators(count) {
        const safeCount = Math.max(0, Number(count || 0));
        for (const id of ["bext-topbar-pending-count", "bext-launcher-pending-count", "bext-profile-pending-count"]) {
            const n = document.getElementById(id); if (n) n.textContent = String(safeCount);
        }
        const launcherBtn = document.getElementById("btn-bext-launcher-pending");
        const fallbackBtn = document.getElementById("btn-bext-topbar-pending");
        if (launcherBtn && fallbackBtn) {
            fallbackBtn.classList.add("d-none");
            fallbackBtn.classList.remove("d-inline-flex");
        }
        const activeTopBtn = launcherBtn || fallbackBtn;
        activeTopBtn?.classList.toggle("d-none", safeCount === 0);
        activeTopBtn?.classList.toggle("d-inline-flex", safeCount > 0);
        document.getElementById("btn-bext-profile-open-import")?.classList.toggle("d-none", safeCount === 0);
    }

    function showFeedbackBanner(message, variant = "success") {
        const box = document.getElementById("bext-import-feedback-alert");
        if (box) { box.className = `alert alert-${variant} mb-3`; box.textContent = String(message || ""); }
    }

    function createFieldCol(colCls, labelText, fieldName, value) {
        const col = mkEl("div", colCls);
        const inp = mkEl("input", "form-control form-control-sm");
        inp.type = "text";
        inp.dataset.bextField = fieldName;
        inp.value = String(value || "");
        col.append(mkEl("label", "form-label small text-secondary mb-1", labelText), inp);
        return col;
    }

    function buildEntitySelector(selectedEntity) {
        const wrap = mkEl("div", "d-flex align-items-center gap-1");
        const sel = mkEl("select", "form-select form-select-sm w-auto");
        sel.dataset.bextField = "target_entity";
        const choices = [
            ["contacts", __t("bext_entity_contacts", "Contact (Workspace)")],
            ["companies", __t("bext_entity_companies", "Company (Workspace)")],
            ["opportunities", __t("bext_entity_opportunities", "Opportunity / Lead (Workspace)")],
            ["tickets", __t("bext_entity_tickets", "Support Ticket (Workspace)")],
        ];
        const targetVal = choices.some(([v]) => v === selectedEntity) ? selectedEntity : detectDefaultEntity();
        for (const [val, text] of choices) {
            const opt = Object.assign(mkEl("option", "", text), { value: val, selected: val === targetVal });
            sel.appendChild(opt);
        }
        sel.value = targetVal;
        wrap.append(mkEl("span", "small text-secondary", __t("bext_target_entity_label", "Target module:")), sel);
        return wrap;
    }

    function appendCompanyOptions(card, item, companyMatch) {
        const relRow = mkEl("div", "mt-2 pt-2 border-top d-flex align-items-center gap-2 flex-wrap");
        if (companyMatch) {
            const sel = mkEl("select", "form-select form-select-sm w-auto");
            sel.dataset.bextField = "organizations";
            const nipPart = companyMatch.tax_identifier ? ` (${companyMatch.tax_identifier})` : "";
            const optLink = mkEl("option", "", `${companyMatch.name}${nipPart} [#${companyMatch.id}]`);
            optLink.value = String(companyMatch.relation);
            optLink.selected = true;
            const optText = mkEl("option", "", __t("bext_company_keep_text_only", "Keep as text only"));
            optText.value = "";
            sel.append(optLink, optText);
            sel.value = optLink.value;
            relRow.append(mkEl("span", "small fw-semibold text-primary", __t("bext_company_match_link", "Link:")), sel);
            card.appendChild(relRow);
            return;
        }
        if (item.c_o || item.detected_nip) {
            const chkWrap = mkEl("label", "form-check m-0 d-flex align-items-center gap-2 small text-secondary");
            const chk = mkEl("input", "form-check-input");
            chk.type = "checkbox";
            chk.dataset.bextField = "create_company_if_missing";
            chk.checked = Boolean(item.create_company_if_missing);
            chkWrap.append(chk, mkEl("span", "", __t("bext_create_company_label", "Auto-create & link CRM company")));
            relRow.appendChild(chkWrap);
            card.appendChild(relRow);
        }
    }

    function buildCardHeader(item, duplicate) {
        const headerCls = "d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2 pb-2 border-bottom";
        const header = mkEl("div", headerCls);
        const checkWrap = mkEl("label", "form-check m-0 d-flex align-items-center gap-2");
        const chk = mkEl("input", "form-check-input bext-select-contact");
        chk.type = "checkbox";
        chk.checked = duplicate === null;
        const fullName = `${item.first_name || ""} ${item.last_name || ""}`.trim();
        const cardTitle = fullName || item.subject || item.c_o || item.email || "Item";
        checkWrap.append(chk, mkEl("span", "fw-bold text-body", cardTitle));

        const rightBadges = mkEl("div", "d-flex align-items-center gap-2 flex-wrap");
        if (item.raw_clip || item.snip_image_base64 || item.voice_audio_base64) {
            const rawLbl = __t("bext_raw_clip_badge", "Raw WebClip / Media ready for AI mapping");
            rightBadges.appendChild(mkEl("span", "badge bg-azure-lt text-azure-emphasis", rawLbl));
        }
        if (duplicate) {
            const dupPrefix = __t("bext_duplicate_badge", "Potential duplicate in CRM:");
            const cls = "badge bg-warning-lt text-warning border border-warning-subtle";
            rightBadges.appendChild(mkEl("span", cls, `${dupPrefix} ${duplicate.name} (#${duplicate.id})`));
        }
        rightBadges.appendChild(buildEntitySelector(String(item.target_entity || "")));
        header.append(checkWrap, rightBadges);
        return header;
    }

    function buildContactReviewCard(item, analysisRow) {
        const card = mkEl("div", "card border shadow-sm p-3");
        card.dataset.clientItemId = String(item.client_item_id || "");
        const grid = mkEl("div", "row g-2");
        for (const [colCls, label, key] of CARD_FIELD_SPECS) {
            let val = item[key];
            if (key === "job_title") val = item.job_title || item.subject;
            else if (key === "tags") val = item.tags || "browser-capture";
            else if (key === "description") val = item.description || item.raw_clip;
            grid.appendChild(createFieldCol(colCls, label, key, val));
        }
        card.append(buildCardHeader(item, analysisRow?.duplicate_contact || null), grid);
        appendCompanyOptions(card, item, analysisRow?.matched_company || null);
        return card;
    }

    function renderImportModalCards() {
        const container = document.getElementById("bext-import-cards-container");
        if (!container) return;
        container.replaceChildren();
        for (const item of pendingItems) {
            container.appendChild(buildContactReviewCard(item, candidateAnalysis[item.client_item_id] || null));
        }
    }

    function sendPurgeTokenToExtension(purgeToken) {
        return new Promise((resolve) => {
            if (!extensionPort || !purgeToken) { resolve({ ok: false }); return; }
            const timer = setTimeout(() => {
                if (pendingPurgeResolver) { pendingPurgeResolver = null; resolve({ ok: false }); }
            }, 4000);
            pendingPurgeResolver = (ack) => { clearTimeout(timer); resolve(ack); };
            extensionPort.postMessage({ type: "AMMONLY_CRM_PURGE_REQUEST", purge_token: purgeToken });
        });
    }

    function collectSelectedContacts(container) {
        const selected = [];
        container.querySelectorAll("[data-client-item-id]").forEach((card) => {
            if (!card.querySelector(".bext-select-contact")?.checked) return;
            const row = { client_item_id: card.dataset.clientItemId };
            card.querySelectorAll("[data-bext-field]").forEach((inp) => {
                row[inp.dataset.bextField] = inp.type === "checkbox"
                    ? Boolean(inp.checked)
                    : String(inp.value || "").trim();
            });
            if (row.job_title && !row.subject) row.subject = row.job_title;
            selected.push(row);
        });
        return selected;
    }

    async function applyImportOutcome(data) {
        const imported = Array.isArray(data?.imported) ? data.imported : [];
        const importedIds = new Set(imported.map((r) => r.client_item_id));
        pendingItems = pendingItems.filter((it) => !importedIds.has(it.client_item_id));
        renderImportModalCards();
        let ackMsg = `${__t("bext_import_success_msg", "Imported contacts into CRM:")} ${imported.length}.`;
        if (data?.purge_token) {
            const ack = await sendPurgeTokenToExtension(data.purge_token);
            if (ack?.ok) {
                const rem = Number(ack.remaining_count ?? pendingItems.length);
                updatePendingIndicators(rem);
                ackMsg += rem === 0
                    ? ` ${__t("bext_purge_ack_zero", "Extension storage wiped — 0 contacts remain.")}`
                    : ` ${__t("bext_purge_ack_remaining", "Remaining items in queue:")} ${rem}.`;
            }
        } else {
            updatePendingIndicators(pendingItems.length);
        }
        showFeedbackBanner(ackMsg, "success");
        notifyToast("success", ackMsg);
    }

    async function handleAiEnrichAll() {
        const btn = document.getElementById("btn-bext-ai-enrich");
        if (!verifiedPairingId || pendingItems.length === 0) return;
        if (btn) btn.disabled = true;
        showFeedbackBanner(__t("bext_ai_enriching", "AI Copilot is extracting fields and NIP data..."), "info");
        try {
            const res = await postJsonApi("/api/v1/user/browser-extension/ai-enrich", {
                pairing_id: verifiedPairingId, items: pendingItems, locale: document.documentElement?.lang || "en",
            });
            const json = await res.json();
            if (!res.ok || !Array.isArray(json?.data?.items)) {
                showFeedbackBanner(json?.error?.message || "AI enrichment could not be completed.", "danger");
                return;
            }
            pendingItems = json.data.items;
            candidateAnalysis = { ...candidateAnalysis, ...(json.data.analysis || {}) };
            renderImportModalCards();
            const okMsg = __t("bext_ai_enriched_msg", "AI Copilot mapped and enriched queued items.");
            showFeedbackBanner(okMsg, "success");
            notifyToast("success", okMsg);
        } catch {
            showFeedbackBanner("Network error during AI enrichment.", "danger");
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function handleImportSelected() {
        const container = document.getElementById("bext-import-cards-container");
        const submitBtn = document.getElementById("btn-bext-import-submit");
        if (!container || !verifiedPairingId) return;
        const selectedContacts = collectSelectedContacts(container);
        if (selectedContacts.length === 0) {
            showFeedbackBanner(__t("bext_no_items_selected", "Select at least one contact card to import."), "warning");
            return;
        }
        if (submitBtn) submitBtn.disabled = true;
        try {
            const res = await postJsonApi("/api/v1/user/browser-extension/import-contacts", {
                pairing_id: verifiedPairingId,
                contacts: selectedContacts,
                purge_after_import: Boolean(document.getElementById("chk-bext-purge-after-import")?.checked),
            });
            const json = await res.json();
            if (!res.ok) {
                const errMsg = root.AmmonlyApiClient?.extractError?.(json, "Failed to import contacts.")
                    || "Failed to import contacts.";
                showFeedbackBanner(errMsg, "danger");
                return;
            }
            await applyImportOutcome(json?.data);
        } catch {
            showFeedbackBanner("Network error during contact import.", "danger");
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    async function handlePurgeAllFromExtension() {
        if (!verifiedPairingId) return;
        const promptMsg = __t("bext_confirm_purge_all", "Permanently wipe all queued contacts from extension?");
        const confirmed = typeof root.AmmonlyModal?.confirm === "function"
            ? await root.AmmonlyModal.confirm(promptMsg)
            : (typeof root["confirm"] !== "function" || Boolean(root["confirm"](promptMsg)));
        if (!confirmed) return;
        try {
            const res = await postJsonApi("/api/v1/user/browser-extension/authorize-purge", {
                pairing_id: verifiedPairingId, mode: "all", client_item_ids: [],
            });
            const json = await res.json();
            if (!res.ok || !json?.data?.purge_token) {
                showFeedbackBanner("Failed to authorize purge token.", "danger");
                return;
            }
            const ack = await sendPurgeTokenToExtension(json.data.purge_token);
            if (ack?.ok) {
                pendingItems = [];
                renderImportModalCards();
                updatePendingIndicators(0);
                root.sessionStorage?.removeItem(SNOOZE_KEY);
                showFeedbackBanner(__t("bext_purge_ack_zero", "Extension storage wiped."), "success");
            }
        } catch {
            showFeedbackBanner("Network error while wiping extension storage.", "danger");
        }
    }

    async function verifyExtensionProofWithServer(proofMsg) {
        const candidates = (Array.isArray(proofMsg.items) ? proofMsg.items : []).map((it) => ({
            client_item_id: String(it.client_item_id || ""), email: String(it.email || ""),
            phone: String(it.phone || ""), detected_nip: String(it.detected_nip || ""), c_o: String(it.c_o || ""),
        }));
        const res = await postJsonApi("/api/v1/user/browser-extension/verify-handshake", {
            pairing_id: proofMsg.pairing_id, server_nonce: proofMsg.server_nonce,
            ext_nonce: proofMsg.ext_nonce, batch_sha256: proofMsg.batch_sha256,
            client_proof_mac: proofMsg.client_proof_mac, candidates,
        });
        const json = await res.json();
        if (!res.ok || !json?.data?.verified) return;
        verifiedPairingId = String(proofMsg.pairing_id);
        pendingItems = Array.isArray(proofMsg.items) ? proofMsg.items : [];
        candidateAnalysis = json.data.analysis || {};
        updatePendingIndicators(pendingItems.length);
        renderImportModalCards();
        const modalEl = document.getElementById("modal-browser-extension-import");
        if (modalEl && root.bootstrap?.Modal && root.sessionStorage?.getItem(SNOOZE_KEY) !== "1") {
            root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function handlePortMessage(ev) {
        const msg = ev?.data;
        if (!msg || typeof msg !== "object") return;
        if (msg.type === "AMMONLY_BEXT_PURGE_ACK" && pendingPurgeResolver) {
            const resolver = pendingPurgeResolver;
            pendingPurgeResolver = null;
            resolver(msg);
        } else if (msg.type === "AMMONLY_BEXT_HANDSHAKE_PROOF" && Number(msg.pending_count || 0) > 0) {
            verifyExtensionProofWithServer(msg).catch((e) => console.error("[BextHandshake]", e));
        }
    }

    function handleLiveWebClipMessage(ev) {
        if (ev?.source !== root || ev.origin !== root.location?.origin) return;
        if (ev.data?.source !== "ammonly-bext-bridge" || ev.data?.type !== "AMMONLY_BEXT_LIVE_WEBCLIP") return;
        const clip = ev.data.clip;
        if (!clip || typeof clip !== "object") return;
        const drawer = document.getElementById("aiCopilotDrawer");
        if (drawer && root.bootstrap?.Offcanvas) root.bootstrap.Offcanvas.getOrCreateInstance(drawer).show();
        if (typeof root.CustomEvent === "function" && typeof root.dispatchEvent === "function") {
            root.dispatchEvent(new root.CustomEvent("ammonly:bext-webclip", { detail: clip }));
        }
    }

    async function initiateMutualHandshake() {
        if (root.top !== root.self || !document.getElementById("modal-browser-extension-import")) return;
        try {
            const res = await root.AmmonlyApiClient.raw(apiUrl("/api/v1/user/browser-extension/status"));
            if (!res.ok) return;
            const offers = (await res.json())?.data?.offers;
            if (!Array.isArray(offers) || offers.length === 0) return;
            const channel = new MessageChannel();
            extensionPort = channel.port1;
            extensionPort.onmessage = handlePortMessage;
            root.postMessage(
                { source: "ammonly-crm-host", type: "AMMONLY_CRM_HELLO_INIT", offers },
                root.location.origin,
                [channel.port2]
            );
        } catch (err) {
            console.debug("[BrowserExtensionImport] Handshake skipped:", err);
        }
    }

    function bindImportModalEvents() {
        document.getElementById("btn-bext-ai-enrich")?.addEventListener("click", handleAiEnrichAll);
        document.getElementById("btn-bext-import-submit")?.addEventListener("click", handleImportSelected);
        document.getElementById("btn-bext-purge-all")?.addEventListener("click", handlePurgeAllFromExtension);
        document.getElementById("btn-bext-remind-later")?.addEventListener("click", () => {
            root.sessionStorage?.setItem(SNOOZE_KEY, "1");
        });
        root.addEventListener?.("message", handleLiveWebClipMessage);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => { bindImportModalEvents(); initiateMutualHandshake(); });
    } else {
        bindImportModalEvents();
        initiateMutualHandshake();
    }
})(typeof globalThis !== "undefined" ? globalThis : window);
