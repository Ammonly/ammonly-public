/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file tinyasr-worker.js
 * @description Same-origin Web Worker executing quantized INT4 Zipformer inference via TinyASR WebAssembly (SIMD128)
 *              with Silero VAD and TinyPar paragraph boundaries completely off the main UI thread.
 */
(function () {
    const BEAM_WIDTH = 1;
    let exportsObj = null;
    let wasmMemory = null;
    let vadBytes = null;
    let paraBytes = null;
    let activeSession = 0;
    let activeModel = 0;
    const loadedModels = Object.create(null);

    const viewMem = () => new Uint8Array(wasmMemory.buffer);

    const readCString = (ptr) => {
        if (!ptr) return null;
        const mem = viewMem();
        let end = ptr;
        while (mem[end]) end++;
        return new TextDecoder().decode(mem.slice(ptr, end));
    };

    const allocBytes = (bytes) => {
        const ptr = exportsObj.tinyasr_alloc(bytes.length);
        viewMem().set(bytes, ptr);
        return [ptr, bytes.length];
    };

    const allocCString = (text) => allocBytes(new TextEncoder().encode(`${text}\0`));

    const freeSlice = (pair) => {
        exportsObj.tinyasr_dealloc(pair[0], pair[1]);
    };

    const withPcmBuffer = (pcmFloat32, fn) => {
        const byteLen = pcmFloat32.length * 4;
        const allocLen = byteLen + 4;
        const rawPtr = exportsObj.tinyasr_alloc(allocLen);
        const alignedPtr = (rawPtr + 3) & ~3;
        const pcmBytes = new Uint8Array(pcmFloat32.buffer, pcmFloat32.byteOffset, byteLen);
        viewMem().set(pcmBytes, alignedPtr);
        try {
            return fn(alignedPtr);
        } finally {
            exportsObj.tinyasr_dealloc(rawPtr, allocLen);
        }
    };

    const instantiateWasm = (wasmBuffer) => {
        const mod = new WebAssembly.Module(wasmBuffer);
        const instance = new WebAssembly.Instance(mod, {
            env: { now: () => performance.now() / 1000 },
        });
        wasmMemory = instance.exports.memory;
        return instance.exports;
    };

    const ensureModelLoaded = (fileKey, modelBuffer) => {
        if (loadedModels[fileKey]) return;
        const modelSlice = allocBytes(new Uint8Array(modelBuffer));
        const vadSlice = allocBytes(vadBytes);
        const errPtr = exportsObj.tinyasr_alloc(256);
        viewMem()[errPtr] = 0;

        const modelHandle = exportsObj.tinyasr_load(
            modelSlice[0], modelSlice[1], vadSlice[0], vadSlice[1], errPtr, 256
        );
        freeSlice(modelSlice);
        freeSlice(vadSlice);
        const errText = readCString(errPtr);
        exportsObj.tinyasr_dealloc(errPtr, 256);

        if (!modelHandle) {
            throw new Error(errText || `Could not load TinyASR model ${fileKey}`);
        }
        if (paraBytes) {
            const paraSlice = allocBytes(paraBytes);
            const paraErr = exportsObj.tinyasr_alloc(256);
            exportsObj.tinyasr_set_para(modelHandle, paraSlice[0], paraSlice[1], paraErr, 256);
            freeSlice(paraSlice);
            exportsObj.tinyasr_dealloc(paraErr, 256);
        }
        loadedModels[fileKey] = modelHandle;
    };

    const createSession = (modelHandle, modelLangCode) => {
        const langSlice = allocCString(modelLangCode || "en");
        const errPtr = exportsObj.tinyasr_alloc(512);
        viewMem()[errPtr] = 0;

        const sess = exportsObj.tinyasr_session_new(
            modelHandle, langSlice[0], exportsObj.tinyasr_clock(), BEAM_WIDTH, 0, errPtr, 512
        );
        const errText = readCString(errPtr);
        freeSlice(langSlice);
        exportsObj.tinyasr_dealloc(errPtr, 512);

        if (!sess) {
            throw new Error(errText || "Could not initialize TinyASR session.");
        }
        return sess;
    };

    const finishActiveSession = () => {
        if (!activeSession) return;
        const jsonStr = readCString(exportsObj.tinyasr_session_finish(activeSession));
        exportsObj.tinyasr_session_free(activeSession);
        activeSession = 0;
        if (jsonStr) {
            postMessage({ type: "events", ev: JSON.parse(jsonStr) });
        }
    };

    globalThis.onmessage = (ev) => {
        const msg = ev.data || {};
        try {
            if (msg.type === "init") {
                vadBytes = new Uint8Array(msg.vad);
                paraBytes = msg.para ? new Uint8Array(msg.para) : null;
                exportsObj = instantiateWasm(msg.wasm);
                postMessage({ type: "ready" });
            } else if (msg.type === "model") {
                ensureModelLoaded(msg.file, msg.buf);
                postMessage({ type: "loaded", file: msg.file });
            } else if (msg.type === "start") {
                finishActiveSession();
                activeModel = loadedModels[msg.file];
                activeSession = createSession(activeModel, msg.lang);
                postMessage({ type: "started", lang: msg.lang });
            } else if (msg.type === "audio") {
                if (!activeSession) return;
                const jsonStr = readCString(
                    withPcmBuffer(msg.pcm, (ptr) => exportsObj.tinyasr_session_push(activeSession, ptr, msg.pcm.length))
                );
                if (jsonStr) postMessage({ type: "events", ev: JSON.parse(jsonStr) });
            } else if (msg.type === "stop") {
                finishActiveSession();
                postMessage({ type: "stopped" });
            }
        } catch (err) {
            postMessage({ type: "error", message: String((err && err.message) || err) });
        }
    };
})();
