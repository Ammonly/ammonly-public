/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file tinyasr-engine-client.js
 * @description Singleton browser audio + WebAssembly Worker client for TinyASR local speech-to-text.
 */
(function (root) {
    const CACHE_NAME = "ammonly-tinyasr-packs-v1";
    const LANG_STORAGE_KEY = "ammonly_tinyasr_lang";

    let runtimeCfg = null;
    let workerInstance = null;
    let workerInitPromise = null;
    const loadedPackFiles = Object.create(null);
    const pendingModelLoads = Object.create(null);
    let activeRec = null;

    const parseInitialConfig = () => {
        const node = document.getElementById("ammonly-tinyasr-config");
        if (!node?.textContent) return null;
        try {
            return JSON.parse(node.textContent);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return null;
        }
    };

    const resolveUrl = (relPath) => {
        if (relPath.startsWith("http") || relPath.startsWith("/assets/")) {
            return relPath;
        }
        if (typeof globalThis.AmmonlyUtils?.prefixApiPath === "function") {
            return globalThis.AmmonlyUtils.prefixApiPath(relPath);
        }
        const base = String(runtimeCfg?.basePath || document.body?.dataset?.basePath || "").replace(/\/$/, "");
        return `${base}${relPath}`;
    };

    const toTrustedScriptUrl = (urlStr) => {
        const full = new URL(urlStr, globalThis.location?.origin || "https://localhost").href;
        const policy = globalThis.trustedTypes?.defaultPolicy;
        return policy && typeof policy.createScriptURL === "function" ? policy.createScriptURL(full) : full;
    };

    const gunzipBuffer = async (arrayBuf) => {
        const head = new Uint8Array(arrayBuf, 0, Math.min(2, arrayBuf.byteLength));
        if (head[0] !== 0x1f || head[1] !== 0x8b || typeof DecompressionStream !== "function") {
            return arrayBuf;
        }
        const stream = new Blob([arrayBuf]).stream().pipeThrough(new DecompressionStream("gzip"));
        return new Response(stream).arrayBuffer();
    };

    const openPackCache = async () => {
        if (typeof globalThis.caches?.open !== "function") return null;
        try {
            return await globalThis.caches.open(CACHE_NAME);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return null;
        }
    };

    const readStreamWithProgress = async (res, onProgress) => {
        if (!res.body || typeof res.body.getReader !== "function") {
            return res.arrayBuffer();
        }
        const total = Number.parseInt(res.headers.get("content-length") || "0", 10);
        const reader = res.body.getReader();
        const chunks = [];
        let loaded = 0;
        for (;;) {
            const step = await reader.read();
            if (step.done) break;
            chunks.push(step.value);
            loaded += step.value.byteLength;
            if (total > 0 && typeof onProgress === "function") {
                onProgress(Math.min(99, Math.round((loaded / total) * 100)));
            }
        }
        return new Blob(chunks).arrayBuffer();
    };

    const fetchCachedBinary = async (url, onProgress) => {
        const cache = await openPackCache();
        if (cache) {
            const hit = await cache.match(url).catch(() => null);
            if (hit?.ok) return hit.arrayBuffer();
        }

        const client = globalThis.AmmonlyApiClient;
        if (!client?.raw) throw new Error("AmmonlyApiClient unavailable.");
        const res = await client.raw(url, { method: "GET" });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);

        const fullBuf = await readStreamWithProgress(res, onProgress);
        if (cache) {
            cache.put(url, new Response(fullBuf.slice(0), {
                headers: { "Content-Type": "application/octet-stream" },
            })).catch(() => null);
        }
        return fullBuf;
    };

    const loadBestWasmBinary = async (wasmBase) => {
        try {
            const relaxed = await fetchCachedBinary(resolveUrl(`${wasmBase}/tinyasr-relaxed.wasm`));
            if (WebAssembly.validate(relaxed)) return relaxed;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return fetchCachedBinary(resolveUrl(`${wasmBase}/tinyasr.wasm`));
    };

    const formatWords = (words) => {
        let out = "";
        for (const w of words) {
            if (!w?.text) continue;
            if (w.text === "\n" || w.text === "\n\n") {
                out += w.text;
            } else {
                const needSpace = out !== "" && !out.endsWith("\n") && !w.join;
                out += (needSpace ? " " : "") + w.text;
            }
        }
        return out;
    };

    const applyWorkerEvents = (events) => {
        for (const item of events) {
            if (item.type === "commit" && Array.isArray(item.words)) {
                activeRec.committed.push(...item.words);
                activeRec.open = [];
                activeRec.tail = [];
            } else if (item.type === "replace" && Array.isArray(item.words)) {
                activeRec.committed = [...item.words];
                activeRec.open = [];
                activeRec.tail = [];
            } else if (item.type === "partial") {
                activeRec.open = Array.isArray(item.open) ? item.open : [];
                activeRec.tail = Array.isArray(item.tail) ? item.tail : [];
            }
        }
        const combined = [...activeRec.committed, ...activeRec.open, ...activeRec.tail];
        const isFinal = activeRec.open.length === 0 && activeRec.tail.length === 0;
        activeRec.onTranscript?.(formatWords(combined), isFinal);
    };

    const rejectPendingLoads = (errMsg) => {
        for (const key of Object.keys(pendingModelLoads)) {
            pendingModelLoads[key].reject(new Error(errMsg));
            delete pendingModelLoads[key];
        }
    };

    const handleWorkerMessage = (ev) => {
        const msg = ev.data || {};
        if (msg.type === "loaded" && pendingModelLoads[msg.file]) {
            loadedPackFiles[msg.file] = true;
            pendingModelLoads[msg.file].resolve();
            delete pendingModelLoads[msg.file];
            return;
        }
        if (msg.type === "error") {
            rejectPendingLoads(msg.message || "ASR error");
            activeRec?.onError?.(msg.message || "ASR worker error");
            return;
        }
        if (!activeRec) return;

        if (msg.type === "events" && Array.isArray(msg.ev)) {
            applyWorkerEvents(msg.ev);
        } else if (msg.type === "stopped") {
            activeRec.onTranscript?.(formatWords(activeRec.committed), true);
            const doneCb = activeRec.onStopped;
            activeRec = null;
            doneCb?.();
        }
    };

    const ensureWorkerReady = (onStatus) => {
        if (workerInitPromise) return workerInitPromise;
        workerInitPromise = (async () => {
            const cfg = runtimeCfg || {};
            const wasmBase = cfg.wasmBaseUrl || "/assets/engine/asr";
            const packApi = cfg.packApiBaseUrl || "/api/v1/guest/asr/packs";
            onStatus?.("loading", 5);

            const [wasmBuf, vadGz, paraGz] = await Promise.all([
                loadBestWasmBinary(wasmBase),
                fetchCachedBinary(resolveUrl(`${packApi}/${cfg.vadFile || "silero_vad.onnx.gz"}`)),
                fetchCachedBinary(resolveUrl(`${packApi}/${cfg.paragraphFile || "tinypar.tpar.gz"}`)).catch(() => null),
            ]);
            const [vadBuf, paraBuf] = await Promise.all([
                gunzipBuffer(vadGz),
                paraGz ? gunzipBuffer(paraGz).catch(() => null) : Promise.resolve(null),
            ]);

            workerInstance = new Worker(toTrustedScriptUrl(resolveUrl(`${wasmBase}/tinyasr-worker.js`)));
            await new Promise((resolve, reject) => {
                workerInstance.onmessage = (ev) => {
                    const data = ev.data || {};
                    if (data.type === "ready") {
                        workerInstance.onmessage = handleWorkerMessage;
                        resolve();
                    } else if (data.type === "error") {
                        reject(new Error(data.message || "TinyASR init failed"));
                    }
                };
                workerInstance.onerror = (e) => reject(new Error(e.message || "Worker load failed"));
                const transfers = [wasmBuf, vadBuf, ...(paraBuf ? [paraBuf] : [])];
                workerInstance.postMessage({ type: "init", wasm: wasmBuf, vad: vadBuf, para: paraBuf }, transfers);
            });
        })().catch((err) => {
            workerInitPromise = null;
            throw err;
        });
        return workerInitPromise;
    };

    const ensureLanguagePackLoaded = async (langMeta, onStatus) => {
        const packFile = langMeta.packFile;
        if (loadedPackFiles[packFile]) return;
        if (pendingModelLoads[packFile]) return pendingModelLoads[packFile].promise;

        let resolveLoad;
        let rejectLoad;
        const promise = new Promise((res, rej) => {
            resolveLoad = res;
            rejectLoad = rej;
        });
        pendingModelLoads[packFile] = { promise, resolve: resolveLoad, reject: rejectLoad };

        try {
            const packApi = runtimeCfg?.packApiBaseUrl || "/api/v1/guest/asr/packs";
            onStatus?.("loading", 10);
            const gzBuf = await fetchCachedBinary(resolveUrl(`${packApi}/${packFile}`), (pct) => {
                onStatus?.("loading", pct);
            });
            const rawBuf = await gunzipBuffer(gzBuf);
            workerInstance.postMessage({ type: "model", file: packFile, buf: rawBuf }, [rawBuf]);
            await promise;
        } catch (err) {
            delete pendingModelLoads[packFile];
            throw err;
        }
    };

    const openMicrophoneCapture = async (rawMode, onPcmChunk) => {
        const constraints = rawMode
            ? { audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false } }
            : { audio: true };
        const stream = await globalThis.navigator.mediaDevices.getUserMedia(constraints);
        const AudioCtx = globalThis.AudioContext || globalThis.webkitAudioContext;
        const ctx = new AudioCtx();
        const source = ctx.createMediaStreamSource(stream);
        const wasmBase = runtimeCfg?.wasmBaseUrl || "/assets/engine/asr";

        if (typeof ctx.audioWorklet?.addModule === "function") {
            await ctx.audioWorklet.addModule(toTrustedScriptUrl(resolveUrl(`${wasmBase}/tinyasr-audio-worklet.js`)));
            const node = new AudioWorkletNode(ctx, "tinyasr-16k-resampler");
            node.port.onmessage = (ev) => onPcmChunk(ev.data);
            source.connect(node);
        } else {
            const proc = ctx.createScriptProcessor(2048, 1, 1);
            const ratio = ctx.sampleRate / 16000;
            proc.onaudioprocess = (ev) => {
                const input = ev.inputBuffer.getChannelData(0);
                const outLen = Math.floor(input.length / ratio);
                const out = new Float32Array(outLen);
                for (let i = 0; i < outLen; i++) out[i] = input[Math.floor(i * ratio)];
                onPcmChunk(out);
            };
            source.connect(proc);
            proc.connect(ctx.destination);
        }
        if (ctx.state === "suspended") await ctx.resume();
        return { stream, ctx };
    };

    const closeAudioCapture = (cap) => {
        if (!cap) return;
        try { cap.stream?.getTracks?.().forEach((t) => t.stop()); } catch (err) { globalThis.AmmonlyDebug?.(err); }
        try { cap.ctx?.close?.(); } catch (err) { globalThis.AmmonlyDebug?.(err); }
    };

    const readSavedLang = () => {
        try {
            return globalThis.localStorage?.getItem(LANG_STORAGE_KEY) || "";
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return "";
        }
    };

    const resolveLanguageMeta = (preferredCode) => {
        const list = Array.isArray(runtimeCfg?.languages) ? runtimeCfg.languages : [];
        if (list.length === 0) return null;
        const docLang = String(document.documentElement?.lang || "").split("-")[0].toLowerCase();
        const candidates = [preferredCode, readSavedLang(), docLang, runtimeCfg?.defaultLanguage, list[0].code];
        for (const cand of candidates) {
            const clean = String(cand || "").toLowerCase();
            const found = list.find((item) => item.code === clean);
            if (found) return found;
        }
        return list[0];
    };

    const stopSession = () => {
        if (!activeRec) return;
        closeAudioCapture(activeRec.capture);
        activeRec.capture = null;
        if (workerInstance) {
            workerInstance.postMessage({ type: "stop" });
            return;
        }
        const done = activeRec.onStopped;
        activeRec = null;
        done?.();
    };

    const startSession = async (opts) => {
        if (activeRec) stopSession();
        if (!globalThis.navigator?.mediaDevices?.getUserMedia) {
            throw new Error("Microphone API is not available in this browser.");
        }
        const langMeta = resolveLanguageMeta(opts?.lang);
        if (!langMeta) throw new Error("No TinyASR language pack is enabled.");

        await ensureWorkerReady(opts?.onStatus);
        await ensureLanguagePackLoaded(langMeta, opts?.onStatus);

        const sessionState = {
            lang: langMeta.code,
            committed: [],
            open: [],
            tail: [],
            capture: null,
            onTranscript: opts?.onTranscript,
            onError: opts?.onError,
            onStopped: opts?.onStopped,
        };
        activeRec = sessionState;

        let heardSamples = 0;
        let peakLevel = 0;
        let usingRaw = true;
        const onChunk = (pcm) => {
            if (activeRec !== sessionState) return;
            for (let i = 0; i < pcm.length; i++) peakLevel = Math.max(peakLevel, Math.abs(pcm[i]));
            heardSamples += pcm.length;
            if (usingRaw && heardSamples >= 32000 && peakLevel < 0.001) {
                usingRaw = false;
                heardSamples = 0;
                closeAudioCapture(sessionState.capture);
                openMicrophoneCapture(false, onChunk).then((cap) => {
                    if (activeRec === sessionState) sessionState.capture = cap;
                    else closeAudioCapture(cap);
                }).catch((e) => opts?.onError?.(e.message));
            }
            workerInstance.postMessage({ type: "audio", pcm }, [pcm.buffer]);
        };

        sessionState.capture = await openMicrophoneCapture(true, onChunk);
        workerInstance.postMessage({ type: "start", file: langMeta.packFile, lang: langMeta.modelCode });
        opts?.onStatus?.("listening", 100, langMeta.code);
        return langMeta.code;
    };

    runtimeCfg = parseInitialConfig();

    root.AmmonlyTinyAsrEngine = {
        getConfig: () => runtimeCfg,
        setConfig: (patch) => {
            runtimeCfg = { ...(runtimeCfg || {}), ...(patch || {}) };
            return runtimeCfg;
        },
        isEnabled: () => Boolean(runtimeCfg?.enabled),
        isEnabledForChat: () => Boolean(runtimeCfg?.enabled && runtimeCfg?.surfaces?.chat_and_inquiries !== false),
        getActiveLanguage: (pref) => resolveLanguageMeta(pref)?.code || "pl",
        setPreferredLanguage: (code) => {
            try {
                globalThis.localStorage?.setItem(LANG_STORAGE_KEY, String(code || "").toLowerCase());
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        },
        isRecording: () => Boolean(activeRec),
        startSession,
        stopSession,
    };
})(globalThis);
