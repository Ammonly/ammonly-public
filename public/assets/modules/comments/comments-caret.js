/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file comments-caret.js
 * @description Pixel measurement mirror utility for computing textarea caret coordinates.
 * @module Comments/Caret
 */

(function () {
    const CARET_PROPERTIES = [
        "direction",
        "boxSizing",
        "width",
        "height",
        "overflowX",
        "overflowY",
        "borderTopWidth",
        "borderRightWidth",
        "borderBottomWidth",
        "borderLeftWidth",
        "paddingTop",
        "paddingRight",
        "paddingBottom",
        "paddingLeft",
        "fontStyle",
        "fontVariant",
        "fontWeight",
        "fontStretch",
        "fontSize",
        "fontSizeAdjust",
        "lineHeight",
        "fontFamily",
        "textAlign",
        "textTransform",
        "textIndent",
        "textDecoration",
        "letterSpacing",
        "wordSpacing",
        "tabSize"
    ];

    function getCaretCoordinates(element, position) {
        const mirror = document.createElement("div");
        mirror.id = "comments-caret-mirror";
        document.body.appendChild(mirror);

        const style = mirror.style;
        const computed = globalThis.getComputedStyle(element);

        style.whiteSpace = "pre-wrap";
        style.overflowWrap = "break-word";
        style.position = "absolute";
        style.visibility = "hidden";
        style.top = "-9999px";
        style.left = "-9999px";

        CARET_PROPERTIES.forEach(function (prop) {
            style[prop] = computed[prop];
        });

        const val = element.value || "";
        const safePos = Math.max(0, Math.min(position, val.length));
        mirror.textContent = val.substring(0, safePos);

        const marker = document.createElement("span");
        marker.textContent = val.substring(safePos) || "\u200b";
        mirror.appendChild(marker);

        const borderTop = Number.parseInt(computed.borderTopWidth, 10) || 0;
        const borderLeft = Number.parseInt(computed.borderLeftWidth, 10) || 0;
        const parsedLineHeight = Number.parseInt(computed.lineHeight, 10);
        const parsedFontSize = Number.parseInt(computed.fontSize, 10) || 14;
        const lineHeight = Number.isNaN(parsedLineHeight)
            ? Math.round(parsedFontSize * 1.4)
            : parsedLineHeight;

        const coordinates = {
            top: marker.offsetTop + borderTop,
            left: marker.offsetLeft + borderLeft,
            lineHeight: lineHeight
        };

        mirror.remove();
        return coordinates;
    }

    globalThis.AmmonlyCommentsCaret = {
        getCaretCoordinates
    };
})();
