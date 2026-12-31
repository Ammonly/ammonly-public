/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file tinyasr-audio-worklet.js
 * @description Same-origin AudioWorkletProcessor resampling native hardware microphone audio (44.1/48 kHz)
 *              down to 16 kHz mono Float32Array 40 ms frames (640 samples) with a 3-tap anti-alias filter.
 */
if (typeof AudioWorkletProcessor === "function" && typeof registerProcessor === "function") {
    class TinyAsrResamplerProcessor extends AudioWorkletProcessor {
        constructor() {
            super();
            this.ratio = sampleRate / 16000;
            this.cursor = 0;
            this.prevRaw = 0;
            this.prevFiltered = 0;
            this.outBuffer = [];
        }

        process(inputs) {
            const channel = inputs && inputs[0] ? inputs[0][0] : null;
            if (!channel || channel.length === 0) {
                return true;
            }
            const ratio = this.ratio;
            const len = channel.length;
            const filtered = new Float32Array(len);

            for (let j = 0; j < len; j++) {
                const a = j > 0 ? channel[j - 1] : this.prevRaw;
                const b = channel[j];
                const d = j + 1 < len ? channel[j + 1] : channel[j];
                filtered[j] = ratio >= 2 ? (a + b + d) / 3 : b;
            }

            let pos = this.cursor;
            while (pos < len - 1) {
                const idx = Math.floor(pos);
                const frac = pos - idx;
                const left = idx < 0 ? this.prevFiltered : filtered[idx];
                this.outBuffer.push(left + (filtered[idx + 1] - left) * frac);
                pos += ratio;
            }

            this.cursor = pos - len;
            this.prevRaw = channel[len - 1];
            this.prevFiltered = filtered[len - 1];

            if (this.outBuffer.length >= 640) {
                const chunk = Float32Array.from(this.outBuffer);
                this.outBuffer = [];
                this.port.postMessage(chunk, [chunk.buffer]);
            }
            return true;
        }
    }

    registerProcessor("tinyasr-16k-resampler", TinyAsrResamplerProcessor);
}
