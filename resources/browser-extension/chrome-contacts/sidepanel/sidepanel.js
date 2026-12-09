/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file sidepanel/sidepanel.js
 * @description Cross-browser Side Panel / Firefox Sidebar UI controller for Ammonly CRM & Helpdesk Capture.
 * Zero innerHTML usage on untrusted strings (OWASP ASVS 5.0.0 V1 / V3.2).
 */
(function () {
    const FORM_FIELDS = [
        "target_entity", "first_name", "last_name", "c_o", "detected_nip", "job_title", "gender",
        "email", "secondary_email", "phone", "secondary_phone", "website",
        "address_street", "address_building_number", "address_apartment_number",
        "address_postal_code", "address_city", "address_country", "tags", "description",
    ];
    const PENDING_DRAFT_KEY = "ammonly_pending_draft_v1";
    const extApi = globalThis.browser || globalThis.chrome;
    const sendMsg = (payload) => globalThis.AmmonlyPairingClient?.sendRuntimeMessage
        ? globalThis.AmmonlyPairingClient.sendRuntimeMessage(payload)
        : extApi.runtime.sendMessage(payload);

    let currentLang = "pl";
    let lastFocusedInput = null;
    let currentSourceUrl = "";
    let speechRecognizer = null;
    let isListening = false;

    const dict = () => globalThis.AmmonlyExtensionCatalogs?.[currentLang]?.ui
        || globalThis.AmmonlyExtensionCatalogs?.en?.ui || {};

    function setText(id, key) {
        const el = document.getElementById(id);
        const val = dict()[key];
        if (el && val) el.textContent = val;
    }

    function applyLocale(lang) {
        currentLang = lang === "en" ? "en" : "pl";
        document.getElementById("btn-lang-pl")?.classList.toggle("active", currentLang === "pl");
        document.getElementById("btn-lang-en")?.classList.toggle("active", currentLang === "en");
        [
            ["lbl-app-title", "app_title"], ["tab-btn-capture", "tab_capture"], ["lbl-tab-queue", "tab_queue"],
            ["tab-btn-security", "tab_security"], ["btn-capture-page", "btn_from_page"],
            ["btn-capture-clipboard", "btn_from_clipboard"], ["btn-scan-qr", "btn_scan_qr"],
            ["btn-dictate-voice", isListening ? "btn_voice_stop" : "btn_voice"],
            ["btn-smart-raw-clip", "btn_smart_clip"], ["btn-send-to-copilot", "btn_send_copilot"],
            ["lbl-raw-input", "raw_input_label"], ["btn-parse-raw", "btn_parse_raw"],
            ["sec-basic", "sec_basic"], ["lbl-target-entity", "lbl_target_entity"],
            ["opt-entity-contacts", "entity_contacts"], ["opt-entity-companies", "entity_companies"],
            ["opt-entity-opportunities", "entity_opportunities"], ["opt-entity-tickets", "entity_tickets"],
            ["sec-contact", "sec_contact"], ["sec-address", "sec_address"], ["sec-notes", "sec_notes"],
            ["lbl-first-name", "lbl_first_name"], ["lbl-last-name", "lbl_last_name"],
            ["lbl-company", "lbl_company"], ["lbl-nip", "lbl_nip"], ["lbl-job-title", "lbl_job_title"],
            ["lbl-gender", "lbl_gender"], ["opt-gender-none", "gender_none"], ["opt-gender-female", "gender_female"],
            ["opt-gender-male", "gender_male"], ["opt-gender-other", "gender_other"], ["lbl-email", "lbl_email"],
            ["lbl-secondary-email", "lbl_secondary_email"], ["lbl-phone", "lbl_phone"],
            ["lbl-secondary-phone", "lbl_secondary_phone"], ["lbl-website", "lbl_website"],
            ["lbl-street", "lbl_street"], ["lbl-building", "lbl_building"], ["lbl-apartment", "lbl_apartment"],
            ["lbl-postal-code", "lbl_postal_code"], ["lbl-city", "lbl_city"], ["lbl-country", "lbl_country"],
            ["lbl-tags", "lbl_tags"], ["lbl-description", "lbl_description"],
            ["lbl-unassigned-hint", "unassigned_hint"], ["btn-save-queue", "btn_save_queue"],
            ["btn-clear-form", "btn_clear_form"], ["btn-clear-queue", "btn_clear_queue"],
            ["lbl-sec-title", "sec_status_title"], ["lbl-sec-desc", "sec_status_desc"],
            ["btn-pair-active-tab", "btn_pair_active_tab"], ["lbl-crm-origin", "lbl_crm_origin"],
            ["lbl-pairing-id", "lbl_pairing_id"], ["lbl-pairing-key", "lbl_pairing_key"],
            ["btn-toggle-key", "btn_toggle_key"], ["btn-copy-key", "btn_copy_key"],
            ["lbl-mute-shortcuts", "lbl_mute_shortcuts"],
        ].forEach(([id, key]) => setText(id, key));
        const rawArea = document.getElementById("input-raw-source");
        if (rawArea) rawArea.placeholder = dict().raw_input_placeholder || "";
    }

    function showBanner(msg, isError = false) {
        const el = document.getElementById("status-banner");
        if (!el) return;
        el.textContent = String(msg || "");
        el.classList.toggle("error", isError);
        el.classList.remove("hidden");
        setTimeout(() => el.classList.add("hidden"), 3800);
    }

    function renderUnassignedChips(tokens) {
        const box = document.getElementById("unassigned-box");
        const wrap = document.getElementById("unassigned-chips");
        if (!box || !wrap) return;
        wrap.replaceChildren();
        box.classList.toggle("hidden", tokens.length === 0);
        for (const tok of tokens) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "phrase-chip";
            btn.textContent = tok;
            btn.addEventListener("click", () => {
                if (!lastFocusedInput) return;
                lastFocusedInput.value = tok;
                lastFocusedInput.focus();
            });
            wrap.appendChild(btn);
        }
    }

    function populateFormFromDraft(draft) {
        currentSourceUrl = String(draft.source_url || currentSourceUrl || "");
        for (const key of FORM_FIELDS) {
            const input = document.getElementById(`f-${key}`);
            if (input && draft[key] !== undefined && draft[key] !== "") input.value = String(draft[key]);
        }
        renderUnassignedChips(Array.isArray(draft.unassigned_tokens) ? draft.unassigned_tokens : []);
    }

    async function captureFromActivePage() {
        const [tab] = await extApi.tabs.query({ active: true, currentWindow: true });
        if (!tab?.id || globalThis.AmmonlyPairingClient?.isRestrictedTabUrl(tab.url)) return;
        const results = await extApi.scripting.executeScript({
            target: { tabId: tab.id },
            func: () => {
                const sel = String(globalThis.getSelection?.() || "").trim();
                const jsonLd = [];
                for (const s of document.querySelectorAll('script[type="application/ld+json"]')) {
                    try {
                        const parsed = JSON.parse(s.textContent || "null");
                        if (Array.isArray(parsed)) jsonLd.push(...parsed);
                        else if (parsed && Array.isArray(parsed["@graph"])) jsonLd.push(...parsed["@graph"]);
                        else if (parsed) jsonLd.push(parsed);
                    } catch (err) {
                        console.debug("[AmmonlyCapture] Skipping invalid JSON-LD:", err);
                    }
                }
                const mailto = document.querySelector('a[href^="mailto:"]')?.getAttribute("href")?.slice(7) || "";
                const tel = document.querySelector('a[href^="tel:"]')?.getAttribute("href")?.slice(4) || "";
                return { sel, jsonLd, mailto: mailto.split("?")[0], tel, url: globalThis.location.href };
            },
        });
        const info = results?.[0]?.result;
        if (!info) return;
        const rawArea = document.getElementById("input-raw-source");
        if (rawArea && info.sel) rawArea.value = info.sel;
        populateFormFromDraft(globalThis.AmmonlyHeuristicContactParser.parseContactInput(info.sel || "", {
            source_url: info.url, json_ld: info.jsonLd, mailto: info.mailto, tel: info.tel,
        }));
    }

    function pasteFromClipboard() {
        return globalThis.AmmonlyMediaClipActions?.pasteClipboardOrQr({ populateFormFromDraft, showBanner, dict });
    }

    async function triggerQrScreenSnip() {
        const [tab] = await extApi.tabs.query({ active: true, currentWindow: true });
        if (!tab?.id || globalThis.AmmonlyPairingClient?.isRestrictedTabUrl(tab.url)) return;
        await extApi.scripting.executeScript({ target: { tabId: tab.id }, files: ["content/area-snipper.js"] });
    }

    async function toggleVoiceDictation() {
        const SpeechApi = globalThis.SpeechRecognition || globalThis.webkitSpeechRecognition;
        const btn = document.getElementById("btn-dictate-voice");
        if (!SpeechApi) {
            const ok = await globalThis.AmmonlyMediaClipActions?.toggleVoiceMemoRecording({
                btn, setText, showBanner, dict,
            });
            if (!ok) showBanner(dict().msg_voice_unsupported, true);
            return;
        }
        if (isListening && speechRecognizer) {
            speechRecognizer.stop();
            return;
        }
        speechRecognizer = new SpeechApi();
        speechRecognizer.lang = currentLang === "pl" ? "pl-PL" : "en-US";
        speechRecognizer.continuous = true;
        speechRecognizer.interimResults = true;
        const rawArea = document.getElementById("input-raw-source");
        const baseText = rawArea?.value ? `${rawArea.value}\n` : "";
        speechRecognizer.onstart = () => {
            isListening = true;
            btn?.classList.add("recording");
            setText("btn-dictate-voice", "btn_voice_stop");
            showBanner(dict().msg_listening, false);
        };
        speechRecognizer.onresult = (ev) => {
            let chunk = "";
            for (let i = 0; i < ev.results.length; i += 1) chunk += `${ev.results[i][0].transcript} `;
            if (rawArea) rawArea.value = `${baseText}${chunk.trim()}`;
        };
        speechRecognizer.onend = () => {
            isListening = false;
            btn?.classList.remove("recording");
            setText("btn-dictate-voice", "btn_voice");
            if (rawArea?.value.trim()) {
                populateFormFromDraft(globalThis.AmmonlyHeuristicContactParser.parseContactInput(rawArea.value));
            }
        };
        speechRecognizer.start();
    }

    async function refreshQueueView() {
        const resp = await sendMsg({ type: "AMMONLY_QUEUE_LIST" });
        const items = Array.isArray(resp?.items) ? resp.items : [];
        const pill = document.getElementById("queue-count-pill");
        if (pill) pill.textContent = String(items.length);
        const listEl = document.getElementById("queue-list");
        if (!listEl) return;
        listEl.replaceChildren();
        if (items.length === 0) {
            const p = document.createElement("p");
            p.className = "muted-hint";
            p.textContent = dict().queue_empty || "";
            listEl.appendChild(p);
            return;
        }
        for (const item of items) {
            const card = document.createElement("div");
            card.className = "queue-item";
            const title = document.createElement("div");
            title.className = "queue-item-title";
            const nameText = `${item.first_name || ""} ${item.last_name || ""}`.trim();
            title.textContent = nameText || item.subject || item.c_o || item.email || "Smart Clip";
            const sub = document.createElement("div");
            sub.className = "muted-hint";
            sub.textContent = [item.target_entity, item.c_o, item.email, item.phone].filter(Boolean).join(" • ");
            card.append(title, sub);
            listEl.appendChild(card);
        }
    }

    async function consumePendingBackgroundDraft() {
        const pending = (await extApi.storage.local.get([PENDING_DRAFT_KEY]))?.[PENDING_DRAFT_KEY];
        if (!pending) return;
        await extApi.storage.local.remove([PENDING_DRAFT_KEY]);
        currentSourceUrl = String(pending.source_url || currentSourceUrl || "");
        if (pending.snip_image_base64) {
            globalThis.AmmonlyMediaClipActions?.setPendingSnipImage(pending.snip_image_base64, dict);
        }
        const rawText = pending.raw_text || (pending.qr_result?.ok ? pending.qr_result.rawValue : "");
        if (rawText) {
            document.getElementById("input-raw-source").value = rawText;
            populateFormFromDraft(globalThis.AmmonlyHeuristicContactParser.parseContactInput(rawText, {
                source_url: pending.source_url,
            }));
        } else if (pending.snip_image_base64) {
            showBanner(dict().msg_snip_ocr_ready || "Screen snip attached for AI Vision OCR.", false);
        } else if (pending.qr_result) {
            showBanner(dict().msg_qr_not_found, true);
        }
    }

    function resetForm() {
        document.getElementById("contact-capture-form")?.reset();
        document.getElementById("f-tags").value = "browser-capture";
        document.getElementById("input-raw-source").value = "";
        currentSourceUrl = "";
        globalThis.AmmonlyMediaClipActions?.clearMediaAttachments(dict);
        renderUnassignedChips([]);
    }

    function renderSecurityFields(cfg) {
        if (cfg?.locale) applyLocale(cfg.locale);
        document.getElementById("val-crm-origin").textContent = cfg?.crm_origin || "-";
        document.getElementById("val-pairing-id").textContent = cfg?.pairing_id || "-";
        document.getElementById("val-pairing-key").value = cfg?.key_hint || cfg?.pairing_key || "";
    }

    async function handleApplyPairingToken() {
        const inp = document.getElementById("input-pairing-token");
        const res = await globalThis.AmmonlyPairingClient.applyPairingToken(inp?.value || "");
        if (!res?.ok) {
            showBanner("Invalid pairing token or origin permission denied.", true);
            return;
        }
        if (inp) inp.value = "";
        renderSecurityFields(res.config);
        await refreshQueueView();
        showBanner(dict().msg_paired_ok || "Browser paired with Ammonly origin.", false);
    }

    async function handleSaveFormSubmit(ev) {
        ev.preventDefault();
        const media = globalThis.AmmonlyMediaClipActions?.getMediaAttachments() || {};
        const item = { source_url: currentSourceUrl, ...media };
        for (const key of FORM_FIELDS) item[key] = String(document.getElementById(`f-${key}`)?.value || "").trim();
        item.subject = item.job_title;
        const hasIdentity = Boolean(
            item.first_name || item.last_name || item.c_o || item.description
            || item.snip_image_base64 || item.voice_audio_base64
        );
        if (!hasIdentity) {
            showBanner(dict().msg_missing_name, true);
            return;
        }
        if (item.target_entity === "contacts" && !item.snip_image_base64 && !item.voice_audio_base64) {
            item.first_name = item.first_name || "Contact";
            item.last_name = item.last_name || "-";
        }
        const saved = await sendMsg({ type: "AMMONLY_QUEUE_ADD", item });
        if (saved?.reason === "UNPAIRED") {
            document.getElementById("tab-btn-security")?.click();
            showBanner(dict().msg_pair_first || "Pair this browser in Security tab first.", true);
            return;
        }
        if (saved?.ok) {
            resetForm();
            await refreshQueueView();
            showBanner(dict().msg_saved, false);
        }
    }

    function bindSidepanelEvents() {
        const mediaActions = globalThis.AmmonlyMediaClipActions;
        const clipCtx = { dict, showBanner, refreshQueueView, resetForm, renderSecurityFields };
        document.getElementById("btn-lang-pl")?.addEventListener("click", () => applyLocale("pl"));
        document.getElementById("btn-lang-en")?.addEventListener("click", () => applyLocale("en"));
        document.getElementById("btn-capture-page")?.addEventListener("click", captureFromActivePage);
        document.getElementById("btn-capture-clipboard")?.addEventListener("click", pasteFromClipboard);
        document.getElementById("btn-scan-qr")?.addEventListener("click", triggerQrScreenSnip);
        document.getElementById("btn-dictate-voice")?.addEventListener("click", toggleVoiceDictation);
        document.getElementById("btn-smart-raw-clip")?.addEventListener("click", () => {
            mediaActions?.captureSmartRawClip(clipCtx);
        });
        document.getElementById("btn-send-to-copilot")?.addEventListener("click", () => {
            mediaActions?.sendClipToAiCopilot(clipCtx);
        });
        document.getElementById("btn-pair-active-tab")?.addEventListener("click", () => {
            mediaActions?.handleOneClickTabPairing(clipCtx);
        });
        document.getElementById("btn-apply-pairing-token")?.addEventListener("click", handleApplyPairingToken);
        document.getElementById("btn-parse-raw")?.addEventListener("click", () => {
            const raw = document.getElementById("input-raw-source")?.value || "";
            populateFormFromDraft(globalThis.AmmonlyHeuristicContactParser.parseContactInput(raw));
        });
        document.getElementById("btn-clear-form")?.addEventListener("click", resetForm);
        document.getElementById("contact-capture-form")?.addEventListener("submit", handleSaveFormSubmit);
        document.getElementById("btn-clear-queue")?.addEventListener("click", async () => {
            if (!globalThis.confirm(dict().confirm_clear_queue || "Clear queue?")) return;
            await sendMsg({ type: "AMMONLY_QUEUE_CLEAR_LOCAL" });
            await refreshQueueView();
        });
        document.getElementById("btn-toggle-key")?.addEventListener("click", () => {
            const inp = document.getElementById("val-pairing-key");
            if (inp) inp.type = inp.type === "password" ? "text" : "password";
        });
        document.getElementById("btn-copy-key")?.addEventListener("click", () => {
            const val = document.getElementById("val-pairing-key")?.value || "";
            if (val) navigator.clipboard?.writeText(val);
        });
        mediaActions?.initShortcutMuteGuard({
            onCapturePage: captureFromActivePage,
            onSmartClip: () => mediaActions.captureSmartRawClip(clipCtx),
            onScanArea: triggerQrScreenSnip,
        });
    }

    async function init() {
        const runtimeCfg = await sendMsg({ type: "AMMONLY_GET_PAIRING_CONFIG" });
        if (runtimeCfg?.config) renderSecurityFields(runtimeCfg.config);
        else {
            try { renderSecurityFields(await (await fetch(extApi.runtime.getURL("config/preconfig.json"))).json()); }
            catch { applyLocale("pl"); }
        }
        document.querySelectorAll("#contact-capture-form input, #contact-capture-form textarea").forEach((inp) => {
            inp.addEventListener("focus", () => { lastFocusedInput = inp; });
        });
        document.querySelectorAll(".ext-tab").forEach((tabBtn) => {
            tabBtn.addEventListener("click", () => {
                const target = tabBtn.dataset.tab;
                document.querySelectorAll(".ext-tab").forEach((b) => b.classList.toggle("active", b === tabBtn));
                ["capture", "queue", "security"].forEach((name) => {
                    document.getElementById(`panel-${name}`)?.classList.toggle("hidden", name !== target);
                });
                if (target === "queue") refreshQueueView();
            });
        });
        bindSidepanelEvents();
        extApi.runtime.onMessage.addListener((msg) => {
            if (msg?.type === "AMMONLY_SIDEPANEL_REFRESH_DRAFT") consumePendingBackgroundDraft();
        });
        await consumePendingBackgroundDraft();
        await refreshQueueView();
    }

    document.addEventListener("DOMContentLoaded", init);
})();
