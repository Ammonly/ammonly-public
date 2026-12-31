/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file ai-copilot-speech.js
 * @description Bidirectional Voice controller for AI Copilot:
 *              - Speech-to-Text (STT): Instant Web Speech API with automatic MediaRecorder -> Gemini API fallback.
 *              - Text-to-Speech (TTS): Per-bubble speaker buttons + persistent auto-read toggle via speechSynthesis.
 */
(function (root) {
    const AUTO_TTS_STORAGE_KEY = "ammonly_ai_tts_auto";
    const MAX_RECORD_SECONDS = 60;

    const mapLocaleToBcp47 = (rawLang) => {
        const clean = String(rawLang || "pl").toLowerCase().trim();
        if (clean.startsWith("pl")) return "pl-PL";
        if (clean.startsWith("en")) return "en-US";
        if (clean.startsWith("de")) return "de-DE";
        if (clean.startsWith("fr")) return "fr-FR";
        if (clean.startsWith("es")) return "es-ES";
        if (clean.startsWith("uk")) return "uk-UA";
        return clean.includes("-") ? clean : `${clean}-${clean.toUpperCase()}`;
    };

    const pickPreferredVoice = (synth, bcp47) => {
        if (!synth || typeof synth.getVoices !== "function") return null;
        const voices = synth.getVoices() || [];
        const langPrefix = bcp47.split("-")[0].toLowerCase();
        const matching = voices.filter((v) => String(v.lang || "").toLowerCase().startsWith(langPrefix));
        if (matching.length === 0) return null;
        return (
            matching.find((v) => /natural|online|neural/i.test(v.name))
            || matching.find((v) => /google|microsoft/i.test(v.name))
            || matching[0]
        );
    };

    const blobToBase64 = (blob) => new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onloadend = () => resolve(String(reader.result || ""));
        reader.onerror = () => reject(new Error("Audio encoding failed"));
        reader.readAsDataURL(blob);
    });

    function createSpeechController(cfg) {
        const tr = cfg.tr || ((_, fb) => fb);
        let activeUtteranceBtn = null;
        let isRecording = false;
        let recognitionInstance = null;
        let mediaRecorder = null;
        let mediaStream = null;
        let recordTimer = null;
        let recordSeconds = 0;

        const readAutoPref = () => {
            try {
                return globalThis.localStorage?.getItem(AUTO_TTS_STORAGE_KEY) === "1";
            } catch (storageErr) {
                return Boolean(storageErr && false);
            }
        };
        let autoReadEnabled = readAutoPref();

        const setSpeakerBtnVisual = (btn, speaking) => {
            if (!btn) return;
            btn.classList.toggle("is-speaking", speaking);
            btn.setAttribute("aria-pressed", speaking ? "true" : "false");
            const icon = btn.querySelector("i");
            if (icon) icon.className = speaking ? "bi bi-stop-fill" : "bi bi-volume-up";
        };

        const stopSpeaking = () => {
            if (globalThis.speechSynthesis && typeof globalThis.speechSynthesis.cancel === "function") {
                try {
                    globalThis.speechSynthesis.cancel();
                } catch (synthErr) {
                    if (synthErr) activeUtteranceBtn = activeUtteranceBtn || null;
                }
            }
            if (activeUtteranceBtn) {
                setSpeakerBtnVisual(activeUtteranceBtn, false);
                activeUtteranceBtn = null;
            }
        };

        const speak = (plainText, triggerBtn = null) => {
            const synth = globalThis.speechSynthesis;
            const UtterCtor = globalThis.SpeechSynthesisUtterance;
            if (!synth || !UtterCtor || !plainText) return false;

            if (triggerBtn && activeUtteranceBtn === triggerBtn) {
                stopSpeaking();
                return false;
            }
            stopSpeaking();

            const bcp47 = mapLocaleToBcp47(cfg.getLocale ? cfg.getLocale() : "pl");
            const utter = new UtterCtor(String(plainText).slice(0, 3500));
            utter.lang = bcp47;
            const voice = pickPreferredVoice(synth, bcp47);
            if (voice) utter.voice = voice;

            if (triggerBtn) {
                activeUtteranceBtn = triggerBtn;
                setSpeakerBtnVisual(triggerBtn, true);
            }
            const clearActive = () => {
                if (activeUtteranceBtn === triggerBtn) {
                    setSpeakerBtnVisual(triggerBtn, false);
                    activeUtteranceBtn = null;
                }
            };
            utter.onend = clearActive;
            utter.onerror = clearActive;
            synth.speak(utter);
            return true;
        };

        const syncAutoReadButton = (btn) => {
            if (!btn) return;
            btn.setAttribute("aria-pressed", autoReadEnabled ? "true" : "false");
            btn.classList.toggle("text-primary", autoReadEnabled);
            const icon = btn.querySelector("i");
            if (icon) icon.className = autoReadEnabled ? "bi bi-volume-up-fill" : "bi bi-volume-mute";
        };

        const toggleAutoRead = (btn) => {
            autoReadEnabled = !autoReadEnabled;
            try {
                globalThis.localStorage?.setItem(AUTO_TTS_STORAGE_KEY, autoReadEnabled ? "1" : "0");
            } catch (storageErr) {
                if (storageErr && !autoReadEnabled) stopSpeaking();
            }
            if (!autoReadEnabled) stopSpeaking();
            syncAutoReadButton(btn);
            return autoReadEnabled;
        };

        const setMicVisual = (micBtn, active, statusMsg = "") => {
            if (micBtn) {
                micBtn.classList.toggle("is-recording", active);
                micBtn.classList.toggle("btn-danger", active);
                micBtn.classList.toggle("btn-outline-secondary", !active);
                micBtn.setAttribute("aria-pressed", active ? "true" : "false");
                const icon = micBtn.querySelector("i");
                if (icon) icon.className = active ? "bi bi-stop-circle-fill" : "bi bi-mic";
            }
            if (typeof cfg.onStatusChange === "function") {
                cfg.onStatusChange(statusMsg, active);
            }
        };

        const cleanupMediaTracks = () => {
            if (recordTimer) {
                clearInterval(recordTimer);
                recordTimer = null;
            }
            if (mediaStream && typeof mediaStream.getTracks === "function") {
                mediaStream.getTracks().forEach((t) => t.stop());
            }
            mediaStream = null;
            mediaRecorder = null;
        };

        const stopRecording = (micBtn) => {
            isRecording = false;
            if (globalThis.AmmonlyTinyAsrEngine?.isRecording?.()) {
                globalThis.AmmonlyTinyAsrEngine.stopSession();
            }
            if (recognitionInstance) {
                const activeRec = recognitionInstance;
                recognitionInstance = null;
                try {
                    activeRec.stop();
                } catch (stopErr) {
                    if (stopErr) isRecording = false;
                }
            }
            if (mediaRecorder && mediaRecorder.state !== "inactive") {
                try {
                    mediaRecorder.stop();
                } catch (recErr) {
                    if (recErr) cleanupMediaTracks();
                }
            } else {
                cleanupMediaTracks();
            }
            setMicVisual(micBtn, false, "");
        };

        const applyTranscribedResponse = (res, micBtn, baseText, failMsg) => {
            const text = res.ok && res.json?.data?.text ? String(res.json.data.text).trim() : "";
            if (text && typeof cfg.onTranscript === "function") {
                const prefix = baseText ? `${baseText.trimEnd()} ` : "";
                cfg.onTranscript(`${prefix}${text}`, true);
            }
            const errText = res.ok ? "" : globalThis.AmmonlyApiClient.extractError(res.json, failMsg);
            setMicVisual(micBtn, false, errText);
        };

        const transcribeRecordedChunks = async (chunks, usedMime, micBtn, baseText) => {
            if (chunks.length === 0 || typeof cfg.apiPost !== "function") {
                setMicVisual(micBtn, false, "");
                return;
            }
            setMicVisual(micBtn, false, tr("voice_transcribing", "Transcribing voice..."));
            const failMsg = tr("voice_failed", "Voice transcription failed.");
            try {
                const dataUrl = await blobToBase64(new Blob(chunks, { type: usedMime }));
                const res = await cfg.apiPost("/ai/speech/transcribe", {
                    audioBase64: dataUrl,
                    mimeType: usedMime.split(";")[0] || "audio/webm",
                    aiUserId: cfg.getAssistantId ? cfg.getAssistantId() : null,
                    locale: cfg.getLocale ? cfg.getLocale() : "pl",
                });
                applyTranscribedResponse(res, micBtn, baseText, failMsg);
            } catch (netErr) {
                setMicVisual(micBtn, false, netErr ? failMsg : failMsg);
            }
        };

        const startServerFallbackRecording = async (micBtn, baseText) => {
            if (!globalThis.navigator?.mediaDevices?.getUserMedia || !globalThis.MediaRecorder) {
                setMicVisual(micBtn, false, tr("voice_unsupported", "Voice input is not supported in this browser."));
                return;
            }
            try {
                mediaStream = await globalThis.navigator.mediaDevices.getUserMedia({ audio: true });
            } catch (permErr) {
                const deniedMsg = tr("voice_mic_denied", "Microphone access was denied.");
                setMicVisual(micBtn, false, permErr ? deniedMsg : deniedMsg);
                return;
            }
            const preferredMime = ["audio/webm;codecs=opus", "audio/webm", "audio/ogg", "audio/mp4"].find(
                (m) => typeof MediaRecorder.isTypeSupported === "function" && MediaRecorder.isTypeSupported(m)
            ) || "";
            const chunks = [];
            mediaRecorder = preferredMime
                ? new MediaRecorder(mediaStream, { mimeType: preferredMime })
                : new MediaRecorder(mediaStream);
            isRecording = true;
            recordSeconds = 0;
            setMicVisual(micBtn, true, `${tr("voice_listening", "Listening...")} 0s`);

            recordTimer = setInterval(() => {
                recordSeconds += 1;
                if (recordSeconds >= MAX_RECORD_SECONDS) {
                    stopRecording(micBtn);
                    return;
                }
                setMicVisual(micBtn, true, `${tr("voice_listening", "Listening...")} ${recordSeconds}s`);
            }, 1000);

            mediaRecorder.ondataavailable = (ev) => {
                if (ev.data && ev.data.size > 0) chunks.push(ev.data);
            };
            mediaRecorder.onstop = () => {
                const usedMime = (mediaRecorder && mediaRecorder.mimeType) || preferredMime || "audio/webm";
                cleanupMediaTracks();
                transcribeRecordedChunks(chunks, usedMime, micBtn, baseText);
            };
            mediaRecorder.start();
        };

        const startLocalTinyAsrRecording = (localAsr, micBtn, baseText) => {
            isRecording = true;
            const prefix = baseText ? `${baseText.trimEnd()} ` : "";
            setMicVisual(micBtn, true, tr("voice_listening", "Listening..."));
            localAsr.startSession({
                lang: cfg.getLocale ? cfg.getLocale() : "pl",
                onStatus: (st, pct) => {
                    const msg = st === "loading"
                        ? `${tr("tinyasr_model_loading", "Loading model...")} ${pct}%`
                        : tr("voice_listening", "Listening...");
                    setMicVisual(micBtn, true, msg);
                },
                onTranscript: (text, isFinal) => {
                    cfg.onTranscript?.(`${prefix}${String(text || "").trim()}`.trimEnd(), Boolean(isFinal));
                },
                onError: (msg) => {
                    isRecording = false;
                    setMicVisual(micBtn, false, msg || tr("voice_failed", "Voice transcription failed."));
                },
                onStopped: () => {
                    isRecording = false;
                    setMicVisual(micBtn, false, "");
                },
            }).catch((err) => {
                isRecording = false;
                const denied = /denied|notallowed/i.test(String(err?.name || err?.message || ""));
                const errText = denied ? tr("voice_mic_denied", "Microphone access was denied.") : "";
                setMicVisual(micBtn, false, errText || String(err?.message || ""));
            });
        };

        const toggleRecording = (micBtn, currentPromptText = "") => {
            if (isRecording) {
                stopRecording(micBtn);
                return;
            }
            stopSpeaking();
            const localAsr = globalThis.AmmonlyTinyAsrEngine;
            if (typeof localAsr?.isEnabledForChat === "function" && localAsr.isEnabledForChat()) {
                startLocalTinyAsrRecording(localAsr, micBtn, currentPromptText);
                return;
            }
            const SpeechCtor = globalThis.SpeechRecognition || globalThis.webkitSpeechRecognition;
            if (!SpeechCtor) {
                startServerFallbackRecording(micBtn, currentPromptText);
                return;
            }

            const rec = new SpeechCtor();
            recognitionInstance = rec;
            isRecording = true;
            const basePrefix = currentPromptText ? `${currentPromptText.trimEnd()} ` : "";
            let committed = "";

            rec.lang = mapLocaleToBcp47(cfg.getLocale ? cfg.getLocale() : "pl");
            rec.interimResults = true;
            rec.continuous = false;
            setMicVisual(micBtn, true, tr("voice_listening", "Listening..."));

            rec.onresult = (ev) => {
                let interim = "";
                for (let i = ev.resultIndex; i < ev.results.length; i += 1) {
                    const piece = ev.results[i][0]?.transcript || "";
                    if (ev.results[i].isFinal) committed += piece;
                    else interim += piece;
                }
                if (typeof cfg.onTranscript === "function") {
                    cfg.onTranscript(`${basePrefix}${(committed + interim).trim()}`, Boolean(committed && !interim));
                }
            };
            rec.onerror = (ev) => {
                const code = String(ev?.error || "");
                recognitionInstance = null;
                isRecording = false;
                if (code === "network" || code === "service-not-allowed") {
                    startServerFallbackRecording(micBtn, currentPromptText);
                    return;
                }
                const msg = code === "not-allowed" ? tr("voice_mic_denied", "Microphone access was denied.") : "";
                setMicVisual(micBtn, false, msg);
            };
            rec.onend = () => {
                if (recognitionInstance === rec) {
                    recognitionInstance = null;
                    isRecording = false;
                    setMicVisual(micBtn, false, "");
                }
            };
            try {
                rec.start();
            } catch (startErr) {
                recognitionInstance = startErr ? null : null;
                isRecording = false;
                startServerFallbackRecording(micBtn, currentPromptText);
            }
        };

        return {
            speak, stopSpeaking, toggleAutoRead, syncAutoReadButton,
            isAutoReadEnabled: () => autoReadEnabled, toggleRecording, stopRecording,
            stopAll: (micBtn) => { stopSpeaking(); if (isRecording) stopRecording(micBtn); },
        };
    }

    const bindDrawerVoice = (dom, maxChars, apiPost, tr, onStatus, onInputSync) => {
        const speech = createSpeechController({
            tr, getLocale: () => document.documentElement?.lang || "pl",
            getAssistantId: () => (dom.assistantSelect?.value ? Number.parseInt(dom.assistantSelect.value, 10) : null),
            apiPost,
            onTranscript: (text) => {
                if (!dom.promptInput) return;
                dom.promptInput.value = text.slice(0, maxChars);
                onInputSync?.(dom.promptInput);
                if (dom.charCounter) dom.charCounter.textContent = `${dom.promptInput.value.length} / ${maxChars}`;
            },
            onStatusChange: (msg) => onStatus?.(msg),
        });
        if (dom.btnTtsAuto) {
            speech.syncAutoReadButton(dom.btnTtsAuto);
            dom.btnTtsAuto.addEventListener("click", () => speech.toggleAutoRead(dom.btnTtsAuto));
        }
        dom.btnMic?.addEventListener("click", () => {
            speech.toggleRecording(dom.btnMic, dom.promptInput ? dom.promptInput.value : "");
        });
        return speech;
    };

    root.AmmonlyAiSpeech = Object.freeze({ createSpeechController, bindDrawerVoice, mapLocaleToBcp47 });
})(globalThis);
