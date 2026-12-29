/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-formatting.js
 * @description Quantity format precision and step resolver for inventory line items.
 */

(() => {
    /**
     * Resolves the HTML input step attribute value corresponding to a quantity format.
     *
     * @param {string} format
     * @return {string}
     */
    function getStepForFormat(format) {
        if (format === "integer") {
            return "1";
        }
        if (format === "decimal_1") {
            return "0.1";
        }
        if (format === "decimal_3") {
            return "0.001";
        }
        if (format === "decimal_4") {
            return "0.0001";
        }
        return "0.01";
    }

    /**
     * Formats and rounds quantity input value according to format precision.
     *
     * @param {HTMLInputElement} input
     * @param {string} format
     */
    function formatQuantityValue(input, format) {
        if (!input?.value) {
            return;
        }
        const raw = Number.parseFloat(input.value.replace(",", "."));
        if (Number.isNaN(raw)) {
            return;
        }
        let decimals = 2;
        if (format === "integer") {
            decimals = 0;
        } else if (format === "decimal_1") {
            decimals = 1;
        } else if (format === "decimal_3") {
            decimals = 3;
        } else if (format === "decimal_4") {
            decimals = 4;
        }
        input.value = raw.toFixed(decimals);
    }

    globalThis.AmmonlyLineItemsFormatting = {
        getStepForFormat,
        formatQuantityValue,
    };
})();
