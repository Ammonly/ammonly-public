/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file sidepanel/media-and-clip-actions.js
 * @description Companion controller for Browser Extension Side Panel:
 * - Cross-browser `MediaRecorder` (`audio/webm`, <= 25s, <= 512 KB) voice memo fallback when Web Speech API is absent,
 * - Cropped screen snip & voice attachment state in volatile RAM,
 * - 1-Click `Smart Raw Clip` into AES-256-GCM encrypted queue for AI Copilot enrichment,
 * - Live `Send to AI Copilot` bridge forwarding WebClips directly to `#aiCopilotDrawer`,
 * - 1-Click Zero-Clipboard tab pairing & WCAG 2.1.4 single-key shortcut mute guard.
 */
(function (root) {
    const SHORTCUT_MUTE_KEY = "ammonly_shortcuts_muted_v1";
    const MAX_MEDIA_BYTES = 512 * 1024;
    const MAX_VOICE_MS = 25000;

    let pendingSnipImageBase64 = "";
    let pendingVoiceAudioBase64 = "";
    let mediaRecorder = null;
    let mediaStream = null;
    let voiceTimer = null;
    let shortcutsMuted = false;

    function getExtApi() {
        return root.browser || root.chrome;
    }

    function sendMsg(payload) {
        return root.AmmonlyPairingClient?.sendRuntimeMessage
            ? root.AmmonlyPairingClient.sendRuntimeMessage(payload)
            : getExtApi()?.runtime?.sendMessage(payload);
    }

    function updateMediaBadge(dict) {
        const badge = document.getElementById("media-attachments-badge");
        if (!badge) return;
        const parts = [];
        if (pendingSnipImageBase64) parts.push(dict().badge_snip_ready || "Vision OCR snip attached");
        if (pendingVoiceAudioBase64) parts.push(dict().badge_voice_ready || "Voice memo attached");
        badge.textContent = parts.join(" • ");
        badge.classList.toggle("hidden", parts.length === 0);
    }

    function setPendingSnipImage(dataUrl, dict) {
        pendingSnipImageBase64 = String(dataUrl || "").length <= MAX_MEDIA_BYTES ? String(dataUrl || "") : "";
        updateMediaBadge(dict);
    }

    function getMediaAttachments() {
        return {
            snip_image_base64: pendingSnipImageBase64,
            voice_audio_base64: pendingVoiceAudioBase64,
        };
    }

    function clearMediaAttachments(dict) {
        pendingSnipImageBase64 = "";
        pendingVoiceAudioBase64 = "";
        updateMediaBadge(dict);
    }

    function stopMediaTracks() {
        if (voiceTimer) {
            clearTimeout(voiceTimer);
            voiceTimer = null;
        }
        if (mediaStream) {
            mediaStream.getTracks().forEach((t) => t.stop());
            mediaStream = null;
        }
    }

    function isVoiceMemoRecording() {
        return Boolean(mediaRecorder && mediaRecorder.state === "recording");
    }

    async function toggleVoiceMemoRecording({ btn, setText, showBanner, dict }) {
        if (isVoiceMemoRecording()) {
            mediaRecorder.stop();
            return true;
        }
        if (!root.navigator?.mediaDevices?.getUserMedia || typeof root.MediaRecorder === "undefined") {
            return false;
        }
        try {
            mediaStream = await root.navigator.mediaDevices.getUserMedia({ audio: true });
            const mimeType = root.MediaRecorder.isTypeSupported?.("audio/webm;codecs=opus")
                ? "audio/webm;codecs=opus"
                : "audio/webm";
            const chunks = [];
            mediaRecorder = new root.MediaRecorder(mediaStream, { mimeType });
            mediaRecorder.ondataavailable = (ev) => {
                if (ev.data && ev.data.size > 0) chunks.push(ev.data);
            };
            mediaRecorder.onstop = () => {
                stopMediaTracks();
                btn?.classList.remove("recording");
                setText("btn-dictate-voice", "btn_voice");
                const blob = new Blob(chunks, { type: "audio/webm" });
                if (blob.size === 0 || blob.size > MAX_MEDIA_BYTES) {
                    showBanner(dict().msg_voice_unsupported || "Audio clip exceeded 512 KB limit.", true);
                    return;
                }
                const reader = new FileReader();
                reader.onload = () => {
                    pendingVoiceAudioBase64 = String(reader.result || "");
                    updateMediaBadge(dict);
                    showBanner(dict().msg_voice_memo_ready || "Voice memo attached for AI transcription.", false);
                };
                reader.readAsDataURL(blob);
            };
            mediaRecorder.start();
            btn?.classList.add("recording");
            setText("btn-dictate-voice", "btn_voice_stop");
            showBanner(dict().msg_listening || "Recording voice memo...", false);
            voiceTimer = setTimeout(() => {
                if (isVoiceMemoRecording()) mediaRecorder.stop();
            }, MAX_VOICE_MS);
            return true;
        } catch (err) {
            stopMediaTracks();
            console.debug("[AmmonlyVoiceMemo] Microphone access denied:", err);
            showBanner(dict().msg_voice_unsupported || "Microphone unavailable.", true);
            return true;
        }
    }

    async function readActiveTabSelectionAndMeta() {
        const api = getExtApi();
        if (!api?.tabs?.query) return { text: "", url: "", title: "" };
        const [tab] = await api.tabs.query({ active: true, currentWindow: true });
        if (!tab?.id || root.AmmonlyPairingClient?.isRestrictedTabUrl(tab.url)) {
            return { text: "", url: String(tab?.url || ""), title: String(tab?.title || "") };
        }
        try {
            const res = await api.scripting.executeScript({
                target: { tabId: tab.id },
                func: () => ({
                    text: String(globalThis.getSelection?.() || "").trim(),
                    url: globalThis.location.href,
                    title: document.title || "",
                }),
            });
            return res?.[0]?.result || { text: "", url: String(tab.url || ""), title: String(tab.title || "") };
        } catch {
            return { text: "", url: String(tab.url || ""), title: String(tab.title || "") };
        }
    }

    async function captureSmartRawClip({ dict, showBanner, refreshQueueView, resetForm }) {
        const tabClip = await readActiveTabSelectionAndMeta();
        const rawAreaVal = String(document.getElementById("input-raw-source")?.value || "").trim();
        const combinedText = [rawAreaVal, tabClip.text, tabClip.title].filter(Boolean).join("\n").slice(0, 6000);
        if (!combinedText && !pendingSnipImageBase64 && !pendingVoiceAudioBase64) {
            showBanner(dict().msg_clip_empty || "Select text on page, snip an area, or record voice first.", true);
            return;
        }
        const targetEntity = String(document.getElementById("f-target_entity")?.value || "contacts");
        const item = {
            target_entity: targetEntity,
            raw_clip: combinedText,
            subject: String(tabClip.title || "").slice(0, 180),
            description: combinedText.slice(0, 1500),
            source_url: tabClip.url,
            tags: "smart-webclip",
            snip_image_base64: pendingSnipImageBase64,
            voice_audio_base64: pendingVoiceAudioBase64,
        };
        const saved = await sendMsg({ type: "AMMONLY_QUEUE_ADD", item });
        if (saved?.reason === "UNPAIRED") {
            document.getElementById("tab-btn-security")?.click();
            showBanner(dict().msg_pair_first || "Pair this browser in Security tab first.", true);
            return;
        }
        if (saved?.ok) {
            resetForm();
            await refreshQueueView();
            showBanner(dict().msg_smart_clip_saved || "Smart clip encrypted & queued for AI Copilot.", false);
        }
    }

    async function sendClipToAiCopilot({ dict, showBanner }) {
        const tabClip = await readActiveTabSelectionAndMeta();
        const rawAreaVal = String(document.getElementById("input-raw-source")?.value || "").trim();
        const clipText = (rawAreaVal || tabClip.text || "").slice(0, 6000);
        if (!clipText) {
            showBanner(dict().msg_clip_empty || "Highlight text on the page or paste into Raw text first.", true);
            return;
        }
        const res = await sendMsg({
            type: "AMMONLY_SEND_WEBCLIP_TO_COPILOT",
            clip: { text: clipText, url: tabClip.url, title: tabClip.title },
        });
        if (!res?.ok) {
            document.getElementById("tab-btn-security")?.click();
            showBanner(dict().msg_pair_first || "Pair this browser in Security tab first.", true);
            return;
        }
        showBanner(dict().msg_sent_to_copilot || "WebClip forwarded to AI Copilot drawer.", false);
    }

    async function handleOneClickTabPairing({ renderSecurityFields, refreshQueueView, showBanner, dict }) {
        const res = await root.AmmonlyPairingClient?.pairWithActiveAmmonlyTab();
        if (!res?.ok) {
            showBanner(
                dict().msg_one_click_pair_failed
                    || "Open the Browser Extension Pairing modal in Ammonly on the active tab first.",
                true
            );
            return;
        }
        renderSecurityFields(res.config);
        await refreshQueueView();
        showBanner(dict().msg_paired_ok || "Browser paired with Ammonly in 1 click.", false);
    }

    async function initShortcutMuteGuard(handlers) {
        const api = getExtApi();
        const chk = document.getElementById("chk-mute-shortcuts");
        const stored = await api?.storage?.local?.get([SHORTCUT_MUTE_KEY]);
        shortcutsMuted = Boolean(stored?.[SHORTCUT_MUTE_KEY]);
        if (chk) {
            chk.checked = shortcutsMuted;
            chk.addEventListener("change", async () => {
                shortcutsMuted = Boolean(chk.checked);
                await api?.storage?.local?.set({ [SHORTCUT_MUTE_KEY]: shortcutsMuted });
            });
        }
        document.addEventListener("keydown", (ev) => {
            if (shortcutsMuted || ev.ctrlKey || ev.altKey || ev.metaKey) return;
            const tag = String(ev.target?.tagName || "").toUpperCase();
            if (["INPUT", "TEXTAREA", "SELECT"].includes(tag) || ev.target?.isContentEditable) return;
            const key = String(ev.key || "").toLowerCase();
            if (key === "c") handlers.onCapturePage?.();
            else if (key === "s") handlers.onSmartClip?.();
            else if (key === "q") handlers.onScanArea?.();
        });
    }

    async function pasteClipboardOrQr({ populateFormFromDraft, showBanner, dict }) {
        try {
            if (root.navigator?.clipboard?.read) {
                for (const item of await root.navigator.clipboard.read()) {
                    const imgType = item.types.find((t) => t.startsWith("image/"));
                    if (!imgType) continue;
                    const blob = await item.getType(imgType);
                    const dataUrl = await new Promise((resolve) => {
                        const r = new FileReader();
                        r.onload = () => resolve(String(r.result || ""));
                        r.readAsDataURL(blob);
                    });
                    const qr = await sendMsg({ type: "AMMONLY_DECODE_IMAGE_DATAURL", dataUrl });
                    if (qr?.ok && qr.rawValue) {
                        document.getElementById("input-raw-source").value = qr.rawValue;
                        populateFormFromDraft(root.AmmonlyHeuristicContactParser.parseContactInput(qr.rawValue));
                        return;
                    }
                }
            }
            const text = await root.navigator?.clipboard?.readText();
            if (!text?.trim()) {
                showBanner(dict().msg_clipboard_empty, true);
                return;
            }
            document.getElementById("input-raw-source").value = text;
            populateFormFromDraft(root.AmmonlyHeuristicContactParser.parseContactInput(text));
        } catch {
            showBanner(dict().msg_clipboard_empty, true);
        }
    }

    root.AmmonlyMediaClipActions = {
        setPendingSnipImage,
        getMediaAttachments,
        clearMediaAttachments,
        toggleVoiceMemoRecording,
        pasteClipboardOrQr,
        captureSmartRawClip,
        sendClipToAiCopilot,
        handleOneClickTabPairing,
        initShortcutMuteGuard,
    };
})(typeof globalThis !== "undefined" ? globalThis : self);
