/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail.js
 * @description Main Webmail client orchestrator and module bootstrap coordinator.
 */

(function (root) {
    "use strict";

    function init() {
        root.AmmonlyWebmailCache?.init?.();
        root.AmmonlyWebmailTree?.init?.();
        root.AmmonlyWebmailCompose?.init?.();
        root.AmmonlyWebmailComposeExtras?.init?.();
        root.AmmonlyWebmailSelection?.init?.();
        root.AmmonlyWebmailDragDrop?.init?.();
        root.AmmonlyWebmailMessages?.init?.();
        root.AmmonlyWebmailShortcuts?.init?.();
        root.AmmonlyWebmailAppearance?.init?.();
        root.AmmonlyWebmailUI?.init?.();
        root.AmmonlyWebmailPreviewToolbar?.init?.();
        root.AmmonlyWebmailActions?.init?.();

        const syncOffset = function () {
            root.AmmonlyWebmailSelection?.syncBulkToolbarScrollbarOffset?.();
        };

        root.addEventListener("resize", syncOffset);
        syncOffset();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})(globalThis);
