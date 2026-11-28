/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid.js
 * @description Central Entrypoint for DataGrid Engine.
 *              Orchestrates submodules (Formatter, Filters, Modals, RelationPicker, ViewToggle, Core).
 * @module EngineGrid
 */

"use strict";

(function () {
    if (!globalThis._engineGridEventsBound) {
        if (globalThis.AmmonlyGridRelationPicker) {
            document.addEventListener('click', globalThis.AmmonlyGridRelationPicker.handleRelationPickClick);
            document.addEventListener('click', globalThis.AmmonlyGridRelationPicker.handleRelationClearClick);
        }
        globalThis._engineGridEventsBound = true;
    }

    function initGlobalForms() {
        if (globalThis.AmmonlyGridCore?.initEngineGrid) {
            globalThis.AmmonlyGridCore.initEngineGrid();
        }
        if (typeof globalThis.initFilterVisualBuilder === 'function') {
            globalThis.initFilterVisualBuilder(document);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initGlobalForms);
    } else {
        initGlobalForms();
    }
})();
