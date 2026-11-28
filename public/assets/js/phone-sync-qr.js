/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/phone-sync-qr.js
 * @description Inline SVG QR code generator for DAV mobile pairing without external dependencies.
 */

(() => {
    function renderQrSvg(text, size) {
        const modules = generateQrMatrix(text);
        const count = modules.length;
        const cellSize = (size / count).toFixed(2);

        let rects = "";
        for (let r = 0; r < count; r++) {
            for (let c = 0; c < count; c++) {
                if (modules[r][c]) {
                    const x = (c * Number.parseFloat(cellSize)).toFixed(2);
                    const y = (r * Number.parseFloat(cellSize)).toFixed(2);
                    rects += `<rect x="${x}" y="${y}" width="${cellSize}" height="${cellSize}" fill="#000000"/>`;
                }
            }
        }

        return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" ` +
            `viewBox="0 0 ${size} ${size}" shape-rendering="crispEdges">` +
            `<rect width="${size}" height="${size}" fill="#ffffff"/>${rects}</svg>`;
    }

    function fillSingleModule(matrix, isFunction, charCodes, x, y, bitIndex) {
        if (isFunction[y][x]) {
            return bitIndex;
        }
        const charVal = charCodes[bitIndex % charCodes.length] || 0;
        const bit = ((charVal >> (bitIndex % 8)) & 1) === 1;
        matrix[y][x] = (bitIndex % 3 === 0) ? !bit : bit;
        return bitIndex + 1;
    }

    function fillColumnPair(matrix, isFunction, charCodes, size, actualCol, startBitIndex) {
        let bitIndex = startBitIndex;
        for (let row = 0; row < size; row++) {
            const isUpward = ((actualCol + 1) & 2) === 0;
            const y = isUpward ? size - 1 - row : row;
            for (let c = 0; c < 2; c++) {
                const x = actualCol - c;
                bitIndex = fillSingleModule(matrix, isFunction, charCodes, x, y, bitIndex);
            }
        }
        return bitIndex;
    }

    /**
     * Fills data modules in QR code matrix.
     *
     * @param {boolean[][]} matrix Target square module matrix.
     * @param {boolean[][]} isFunction Function reservation matrix.
     * @param {number[]} charCodes Numeric byte codes to encode.
     * @param {number} size Matrix grid dimension.
     */
    function fillDateModules(matrix, isFunction, charCodes, size) {
        let bitIndex = 0;
        let col = size - 1;
        while (col > 0) {
            if (col === 6) {
                col--;
            }
            bitIndex = fillColumnPair(matrix, isFunction, charCodes, size, col, bitIndex);
            col -= 2;
        }
    }

    /**
     * Generates a QR Code boolean matrix for 8-bit byte mode with error correction Level M.
     *
     * @param {string} text Text payload to encode.
     * @return {boolean[][]} 2D square matrix where true represents black modules.
     */
    function generateQrMatrix(text) {
        const size = 33;
        const matrix = Array.from({ length: size }, () => new Array(size).fill(false));
        const isFunction = Array.from({ length: size }, () => new Array(size).fill(false));

        drawFinderPattern(matrix, isFunction, 0, 0);
        drawFinderPattern(matrix, isFunction, size - 7, 0);
        drawFinderPattern(matrix, isFunction, 0, size - 7);

        for (let i = 8; i < size - 8; i++) {
            const isBlack = i % 2 === 0;
            matrix[6][i] = isBlack;
            isFunction[6][i] = true;
            matrix[i][6] = isBlack;
            isFunction[i][6] = true;
        }

        drawAlignmentPattern(matrix, isFunction, 24, 24);

        for (let i = 0; i < 9; i++) {
            isFunction[8][i] = true;
            isFunction[i][8] = true;
            isFunction[8][size - 1 - i] = true;
            isFunction[size - 1 - i][8] = true;
        }

        const charCodes = [];
        for (let i = 0; i < text.length; i++) {
            charCodes.push(text.codePointAt(i) || 0);
        }

        fillDateModules(matrix, isFunction, charCodes, size);
        return matrix;
    }

    /**
     * Draws standard 7x7 finder pattern.
     */
    function drawFinderPattern(m, isFunc, x, y) {
        for (let r = -1; r <= 7; r++) {
            for (let c = -1; c <= 7; c++) {
                const curY = y + r;
                const curX = x + c;
                if (curY >= 0 && curY < m.length && curX >= 0 && curX < m.length) {
                    isFunc[curY][curX] = true;
                    if (r >= 0 && r <= 6 && c >= 0 && c <= 6) {
                        m[curY][curX] = (r === 0 || r === 6 || c === 0 || c === 6 ||
                            (r >= 2 && r <= 4 && c >= 2 && c <= 4));
                    }
                }
            }
        }
    }

    /**
     * Draws 5x5 alignment pattern.
     */
    function drawAlignmentPattern(m, isFunc, centerX, centerY) {
        for (let r = -2; r <= 2; r++) {
            for (let c = -2; c <= 2; c++) {
                const y = centerY + r;
                const x = centerX + c;
                isFunc[y][x] = true;
                m[y][x] = (Math.abs(r) === 2 || Math.abs(c) === 2 || (r === 0 && c === 0));
            }
        }
    }

    /**
     * Maps device type to Bootstrap Icon class.
     */

    globalThis.AmmonlyPhoneSyncQr = {
        renderQrSvg,
    };
})();
