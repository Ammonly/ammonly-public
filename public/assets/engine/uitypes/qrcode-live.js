/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file qrcode-live.js
 * @description Real-time scannable ISO/IEC 18004 QR Code (Byte mode, ECC Level L, Versions 1..10)
 *              vector SVG generator and one-click SVG downloader for UIType 1020 (`qrcode`).
 * @module EngineUiTypes/QrCodeLive
 */
(function () {
    // Version 1..10 parameters for ECC Level L: [totalCodewords, ecCodewordsPerBlock, numBlocks, alignCoords...]
    const VERSION_TABLE = [
        null,
        [26, 7, 1, []],
        [44, 10, 1, [6, 18]],
        [70, 15, 1, [6, 22]],
        [100, 20, 1, [6, 26]],
        [134, 26, 1, [6, 30]],
        [172, 18, 2, [6, 34]],
        [196, 20, 2, [6, 22, 38]],
        [242, 24, 2, [6, 24, 42]],
        [292, 30, 2, [6, 26, 46]],
        [346, 18, 4, [6, 28, 50]],
    ];

    const GF_EXP = new Uint8Array(512);
    const GF_LOG = new Uint8Array(256);
    (() => {
        let x = 1;
        for (let i = 0; i < 255; i++) {
            GF_EXP[i] = x;
            GF_LOG[x] = i;
            x <<= 1;
            if (x & 0x100) x ^= 0x11d;
        }
        for (let i = 255; i < 512; i++) GF_EXP[i] = GF_EXP[i - 255];
    })();

    const gfMul = (a, b) => (a === 0 || b === 0 ? 0 : GF_EXP[GF_LOG[a] + GF_LOG[b]]);

    function rsGeneratorPoly(degree) {
        let poly = new Uint8Array([1]);
        for (let i = 0; i < degree; i++) {
            const next = new Uint8Array(poly.length + 1);
            for (let j = 0; j < poly.length; j++) {
                next[j] ^= poly[j];
                next[j + 1] ^= gfMul(poly[j], GF_EXP[i]);
            }
            poly = next;
        }
        return poly;
    }

    function rsComputeRemainder(data, degree) {
        const gen = rsGeneratorPoly(degree);
        const rem = new Uint8Array(degree);
        for (const byte of data) {
            const factor = byte ^ rem[0];
            rem.copyWithin(0, 1);
            rem[degree - 1] = 0;
            for (let j = 0; j < degree; j++) rem[j] ^= gfMul(gen[j + 1], factor);
        }
        return rem;
    }

    function selectVersion(byteLen) {
        for (let v = 1; v <= 10; v++) {
            const [totalCw, ecCw, blocks] = VERSION_TABLE[v];
            const dataCap = totalCw - ecCw * blocks;
            const headerBytes = v <= 9 ? 2 : 3;
            if (byteLen + headerBytes <= dataCap) return v;
        }
        return 0;
    }

    function packBitStreamToDataBytes(utf8Bytes, version, dataCap) {
        const bits = [];
        const pushBits = (val, len) => {
            for (let i = len - 1; i >= 0; i--) bits.push((val >>> i) & 1);
        };
        pushBits(0b0100, 4);
        pushBits(utf8Bytes.length, version <= 9 ? 8 : 16);
        for (const b of utf8Bytes) pushBits(b, 8);
        pushBits(0, Math.min(4, dataCap * 8 - bits.length));
        while (bits.length % 8 !== 0) bits.push(0);

        const dataBytes = new Uint8Array(dataCap);
        const byteLen = bits.length / 8;
        for (let i = 0; i < byteLen; i++) {
            let byte = 0;
            for (let b = 0; b < 8; b++) byte = (byte << 1) | bits[i * 8 + b];
            dataBytes[i] = byte;
        }
        for (let i = byteLen, padIdx = 0; i < dataCap; i++, padIdx++) {
            dataBytes[i] = padIdx % 2 === 0 ? 0xec : 0x11;
        }
        return dataBytes;
    }

    function interleaveBlocks(dataBlocks, ecBlocks, maxDataLen, ecCw) {
        const out = [];
        for (let i = 0; i < maxDataLen; i++) {
            for (const blk of dataBlocks) {
                if (i < blk.length) out.push(blk[i]);
            }
        }
        for (let i = 0; i < ecCw; i++) {
            for (const blk of ecBlocks) out.push(blk[i]);
        }
        return out;
    }

    function buildCodewords(utf8Bytes, version) {
        const [totalCw, ecCw, numBlocks] = VERSION_TABLE[version];
        const dataCap = totalCw - ecCw * numBlocks;
        const dataBytes = packBitStreamToDataBytes(utf8Bytes, version, dataCap);
        const baseBlockLen = Math.floor(dataCap / numBlocks);
        const extraBlocks = dataCap % numBlocks;
        const dataBlocks = [];
        const ecBlocks = [];
        let offset = 0;
        for (let b = 0; b < numBlocks; b++) {
            const len = baseBlockLen + (b >= numBlocks - extraBlocks ? 1 : 0);
            const slice = dataBytes.slice(offset, offset + len);
            offset += len;
            dataBlocks.push(slice);
            ecBlocks.push(rsComputeRemainder(slice, ecCw));
        }
        return interleaveBlocks(dataBlocks, ecBlocks, baseBlockLen + (extraBlocks > 0 ? 1 : 0), ecCw);
    }

    function placeFinder(mat, used, x, y, size) {
        for (let dy = -1; dy <= 7; dy++) {
            for (let dx = -1; dx <= 7; dx++) {
                const xx = x + dx; const yy = y + dy;
                if (xx < 0 || yy < 0 || xx >= size || yy >= size) continue;
                used[yy][xx] = true;
                const inOuter = dx >= 0 && dx <= 6 && dy >= 0 && dy <= 6;
                const onBorder = dx === 0 || dx === 6 || dy === 0 || dy === 6;
                const inCore = dx >= 2 && dx <= 4 && dy >= 2 && dy <= 4;
                mat[yy][xx] = inOuter && (onBorder || inCore);
            }
        }
    }

    function placeAlignment(mat, used, cx, cy) {
        for (let dy = -2; dy <= 2; dy++) {
            for (let dx = -2; dx <= 2; dx++) {
                used[cy + dy][cx + dx] = true;
                mat[cy + dy][cx + dx] = Math.max(Math.abs(dx), Math.abs(dy)) !== 1;
            }
        }
    }

    function writeFormatBits(mat, size, maskPattern) {
        // ECC Level L = 01, BCH(15,5) format bits XOR 0x5412
        const data = (0b01 << 3) | maskPattern;
        let rem = data << 10;
        for (let i = 14; i >= 10; i--) {
            if ((rem >>> i) & 1) rem ^= (0x537 << (i - 10));
        }
        const bits = ((data << 10) | rem) ^ 0x5412;
        const getBit = (i) => ((bits >>> i) & 1) === 1;

        for (let i = 0; i <= 5; i++) mat[8][i] = getBit(i);
        mat[8][7] = getBit(6);
        mat[8][8] = getBit(7);
        mat[7][8] = getBit(8);
        for (let i = 9; i < 15; i++) mat[14 - i][8] = getBit(i);
        for (let i = 0; i < 8; i++) mat[8][size - 1 - i] = getBit(i);
        for (let i = 8; i < 15; i++) mat[size - 15 + i][8] = getBit(i);
        mat[size - 8][8] = true;
    }

    function reserveFunctionPatterns(mat, used, version, size) {
        placeFinder(mat, used, 0, 0, size);
        placeFinder(mat, used, size - 7, 0, size);
        placeFinder(mat, used, 0, size - 7, size);
        for (const cy of VERSION_TABLE[version][3]) {
            for (const cx of VERSION_TABLE[version][3]) {
                if (!used[cy][cx]) placeAlignment(mat, used, cx, cy);
            }
        }
        for (let i = 8; i < size - 8; i++) {
            if (!used[6][i]) { mat[6][i] = i % 2 === 0; used[6][i] = true; }
            if (!used[i][6]) { mat[i][6] = i % 2 === 0; used[i][6] = true; }
        }
        for (let i = 0; i < 9; i++) {
            used[8][i] = true; used[i][8] = true;
            if (i < 8) { used[8][size - 1 - i] = true; used[size - 1 - i][8] = true; }
        }
    }

    function placeDataCodewords(mat, used, codewords, size) {
        const totalBits = codewords.length * 8;
        let bitIdx = 0;
        let upward = true;
        for (let right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (let step = 0; step < size; step++) {
                const y = upward ? (size - 1 - step) : step;
                bitIdx = placeModulePair(mat, used, codewords, totalBits, right, y, bitIdx);
            }
            upward = !upward;
        }
    }

    function placeModulePair(mat, used, codewords, totalBits, right, y, startBit) {
        let bitIdx = startBit;
        for (let dx = 0; dx < 2; dx++) {
            const x = right - dx;
            if (used[y][x]) continue;
            const dark = bitIdx < totalBits && (((codewords[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1) === 1);
            bitIdx += 1;
            mat[y][x] = ((x + y) % 2 === 0) ? !dark : dark;
        }
        return bitIdx;
    }

    /** Encodes UTF-8 string (up to ~270 bytes) into a scannable 2D QR boolean matrix. */
    function encodeQrMatrix(text) {
        const bytes = new TextEncoder().encode(String(text || ""));
        const version = bytes.length > 0 ? selectVersion(bytes.length) : 0;
        if (version === 0) return null;
        const size = version * 4 + 17;
        const mat = Array.from({ length: size }, () => new Array(size).fill(false));
        const used = Array.from({ length: size }, () => new Array(size).fill(false));

        reserveFunctionPatterns(mat, used, version, size);
        placeDataCodewords(mat, used, buildCodewords(bytes, version), size);
        writeFormatBits(mat, size, 0);
        return mat;
    }

    function buildQrPathData(mat, quietZone = 2) {
        const n = mat.length;
        let pathD = "";
        for (let y = 0; y < n; y++) {
            for (let x = 0; x < n; x++) {
                if (mat[y][x]) pathD += `M${x + quietZone},${y + quietZone}h1v1h-1z`;
            }
        }
        return { dim: n + quietZone * 2, pathD };
    }

    /** Generates crisp SVG markup string for a payload. */
    function buildQrSvgMarkup(text, quietZone = 2) {
        const mat = encodeQrMatrix(text);
        if (!mat) return "";
        const { dim, pathD } = buildQrPathData(mat, quietZone);
        return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${dim} ${dim}" `
            + `shape-rendering="crispEdges" width="128" height="128">`
            + `<rect width="${dim}" height="${dim}" fill="#ffffff"/>`
            + `<path d="${pathD}" fill="#000000"/></svg>`;
    }

    function buildQrSvgElement(text, quietZone = 2) {
        const mat = encodeQrMatrix(text);
        if (!mat || typeof document?.createElementNS !== "function") return null;
        const ns = "http://www.w3.org/2000/svg";
        const { dim, pathD } = buildQrPathData(mat, quietZone);
        const svg = document.createElementNS(ns, "svg");
        svg.setAttribute("viewBox", `0 0 ${dim} ${dim}`);
        svg.setAttribute("shape-rendering", "crispEdges");
        svg.setAttribute("class", "w-100 h-100 d-block");
        svg.setAttribute("role", "img");
        svg.setAttribute("aria-label", "QR Code");
        const rect = document.createElementNS(ns, "rect");
        rect.setAttribute("width", String(dim));
        rect.setAttribute("height", String(dim));
        rect.setAttribute("fill", "#ffffff");
        const path = document.createElementNS(ns, "path");
        path.setAttribute("d", pathD);
        path.setAttribute("fill", "#000000");
        svg.append(rect, path);
        return svg;
    }

    function setupQrComponent(comp) {
        if (!comp || comp.dataset?.amQrReady === "1") return;
        comp.dataset.amQrReady = "1";
        const inp = comp.querySelector?.(".js-qrcode-payload-input");
        const preview = comp.querySelector?.(".js-qrcode-live-preview");
        const dlBtn = comp.querySelector?.(".js-qrcode-download-btn");
        if (!inp || !preview) return;

        let latestSvg = "";
        const refresh = () => {
            const val = inp.value.trim();
            latestSvg = val ? buildQrSvgMarkup(val) : "";
            const svgEl = val ? buildQrSvgElement(val) : null;
            dlBtn?.classList.toggle("d-none", !latestSvg);
            if (!latestSvg) {
                preview.classList.add("d-none");
                return;
            }
            preview.classList.remove("d-none");
            preview.textContent = "";
            if (svgEl) preview.appendChild(svgEl);
        };

        inp.addEventListener("input", refresh);
        dlBtn?.addEventListener("click", () => {
            if (!latestSvg) return;
            const blob = new Blob([latestSvg], { type: "image/svg+xml;charset=utf-8" });
            const url = URL.createObjectURL(blob);
            const a = Object.assign(document.createElement("a"), { href: url, download: "qrcode.svg" });
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        });
        if (inp.value && !inp.value.startsWith("data:image/")) refresh();
    }

    function init(root = document) {
        (root || document).querySelectorAll?.(".js-am-qrcode-component")?.forEach(setupQrComponent);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }

    globalThis.AmmonlyQrCodeLive = Object.freeze({
        init, encodeQrMatrix, buildQrSvgMarkup, buildQrSvgElement,
    });
})();
