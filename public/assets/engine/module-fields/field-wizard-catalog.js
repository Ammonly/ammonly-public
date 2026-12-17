/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-wizard-catalog.js
 * @description UIType catalog, category filtering, and visual tile rendering for Field Builder Wizard.
 * @module EngineModuleFields/WizardCatalog
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const UITYPE_CATALOG = [
        {
            id: 1001, name: "string_input", category: "text", icon: "bi bi-input-cursor-text",
            title: "Short text", desc: "Single-line text input (up to 255 characters)"
        },
        {
            id: 1002, name: "text_area", category: "text", icon: "bi bi-card-text",
            title: "Long text / Note", desc: "Multi-line text area for descriptions and notes"
        },
        {
            id: 6001, name: "single_select", category: "picklist", icon: "bi bi-list-ul",
            title: "Single Select (Picklist)", desc: "Dropdown list with custom values and badge colors"
        },
        {
            id: 7001, name: "entity_reference", category: "relation", icon: "bi bi-link-45deg",
            title: "Entity Reference (1:M)", desc: "Relation to a record in another module (e.g. Company)"
        },
        {
            id: 5001, name: "boolean_toggle", category: "special", icon: "bi bi-toggle-on",
            title: "Boolean YES / NO toggle", desc: "Logical true/false switch control"
        },
        {
            id: 4001, name: "date_picker", category: "datetime", icon: "bi bi-calendar-date",
            title: "Date", desc: "Calendar date selector (YYYY-MM-DD)"
        },
        {
            id: 4002, name: "datetime_picker", category: "datetime", icon: "bi bi-calendar2-week",
            title: "Date & Time", desc: "Date and time selector with hours and minutes"
        },
        {
            id: 2001, name: "integer_number", category: "number", icon: "bi bi-123",
            title: "Integer", desc: "Whole number value without decimals"
        },
        {
            id: 2002, name: "decimal_number", category: "number", icon: "bi bi-calculator",
            title: "Decimal number", desc: "Numeric value with decimal precision"
        },
        {
            id: 3001, name: "currency_amount", category: "number", icon: "bi bi-cash-coin",
            title: "Currency Amount", desc: "Financial value with currency formatting"
        },
        {
            id: 1003, name: "email_input", category: "text", icon: "bi bi-envelope-at",
            title: "Email Address", desc: "Email address input with format validation"
        },
        {
            id: 1006, name: "phone_input", category: "text", icon: "bi bi-telephone",
            title: "Phone Number", desc: "Telephone number input with prefix support"
        },
        {
            id: 1007, name: "url_input", category: "text", icon: "bi bi-globe2",
            title: "URL / Website", desc: "Website link or external resource address"
        },
        {
            id: 6015, name: "multi_select", category: "picklist", icon: "bi bi-ui-checks",
            title: "Multi-Select Picklist", desc: "Multi-choice dropdown list bound to a dictionary picklist"
        },
        {
            id: 6013, name: "tags", category: "picklist", icon: "bi bi-tags-fill",
            title: "Tags (Multi-Labels)", desc: "Color-coded tags assigned to records"
        },
        {
            id: 8001, name: "badge_status", category: "picklist", icon: "bi bi-patch-check",
            title: "Status / Highlighted Badge", desc: "Color status badge backed by a picklist"
        },
        {
            id: 7005, name: "relation_1m_picklist", category: "picklist", icon: "bi bi-collection",
            title: "1:M Picklist Relation", desc: "Selection from a linked dictionary catalog"
        },
        {
            id: 6009, name: "tree_select", category: "picklist", icon: "bi bi-diagram-2",
            title: "Tree Structure Select", desc: "Hierarchical category or structure selector"
        },
        {
            id: 7004, name: "user_reference", category: "relation", icon: "bi bi-person-badge",
            title: "User Reference", desc: "Reference to a system user account"
        },
        {
            id: 7002, name: "autocomplete", category: "relation", icon: "bi bi-search-heart",
            title: "Record Autocomplete", desc: "Dynamic search and link to related record"
        },
        {
            id: 7003, name: "module_reference", category: "relation", icon: "bi bi-box",
            title: "Module Reference", desc: "System module selector dropdown"
        },
        {
            id: 7007, name: "relation_1m", category: "relation", icon: "bi bi-diagram-3",
            title: "1:M Direct Entity Relation", desc: "Direct 1:M entity reference bound to a target module"
        },
        {
            id: 7008, name: "relation_polymorphic", category: "relation", icon: "bi bi-shuffle",
            title: "Polymorphic Relation", desc: "Link to a record across multiple target modules"
        },
        {
            id: 1005, name: "autonumber", category: "text", icon: "bi bi-hash",
            title: "Autonumber / Signature", desc: "Auto-incrementing document or record code"
        },
        {
            id: 1008, name: "password_input", category: "text", icon: "bi bi-key",
            title: "Password / Secret", desc: "Masked password or secret key input"
        },
        {
            id: 1004, name: "ip_address", category: "text", icon: "bi bi-hdd-network",
            title: "IP Address", desc: "IPv4 or IPv6 network address"
        },
        {
            id: 2003, name: "bigint_number", category: "number", icon: "bi bi-infinity",
            title: "Big integer", desc: "64-bit integer for counters and large identifiers"
        },
        {
            id: 9001, name: "star_rating", category: "number", icon: "bi bi-star-half",
            title: "Star Rating (1-5)", desc: "Interactive 1 to 5 star rating selector"
        },
        {
            id: 6006, name: "timezone", category: "datetime", icon: "bi bi-clock-history",
            title: "Timezone", desc: "IANA timezone selector (e.g. Europe/Warsaw)"
        },
        {
            id: 5002, name: "favorite", category: "special", icon: "bi bi-star",
            title: "Favorite (Star)", desc: "Quick star toggle for marking favorite records"
        },
        {
            id: 5003, name: "pin", category: "special", icon: "bi bi-pin-angle",
            title: "Record Pin", desc: "Pin record to the top of DataGrid lists"
        },
        {
            id: 6005, name: "color_picker", category: "special", icon: "bi bi-palette",
            title: "Color Picker", desc: "HEX color picker with preset palette"
        },
        {
            id: 6002, name: "icon_picker", category: "special", icon: "bi bi-emoji-smile",
            title: "Icon Picker", desc: "Visual Bootstrap Icons catalog selector"
        },
        {
            id: 1010, name: "virtual_composite", category: "special", icon: "bi bi-layers",
            title: "Virtual composite field", desc: "Combines multiple fields into one virtual column"
        },
        {
            id: 7011, name: "virtual_relation_omnibox", category: "relation", icon: "bi bi-diagram-3",
            title: "Virtual relation omnibox", desc: "Unified multi-module relation search across polymorphic slots"
        }
    ];

    const PICKLIST_UITYPE_IDS = new Set([6001, 6015, 7005, 6009, 8001]);
    const RELATION_UITYPE_IDS = new Set([7001, 7002, 7003, 7004, 7007, 7008, 7011]);
    const COMPOSITE_UITYPE_IDS = new Set([1010]);
    const NO_PLACEHOLDER_IDS = new Set([5001, 5002, 5003, 6001, 6002, 6005, 6009, 6015, 7005, 8001, 9001, 1010]);

    function mapServerCategory(rawCategory, id) {
        const cat = String(rawCategory || "").toLowerCase();
        if (cat === "textual" || cat === "text") return "text";
        if (cat === "numeric" || cat === "number") return "number";
        if (cat === "date_time" || cat === "date" || cat === "datetime") return "datetime";
        if (cat === "selection" || cat === "picklist") return "picklist";
        if (cat === "relational" || cat === "relation") return "relation";
        if (id >= 9000) return "number";
        return "special";
    }

    function resolveSupportsPlaceholder(row, prev, id) {
        if (row.supports_placeholder !== undefined) {
            return Boolean(Number(row.supports_placeholder) || row.supports_placeholder === true);
        }
        return prev ? !NO_PLACEHOLDER_IDS.has(id) : true;
    }

    function mergeHydratedUiTypeRow(row, byId) {
        const id = Number.parseInt(String(row?.id ?? 0), 10);
        const name = String(row?.name || "").trim();
        if (!id || !name) {
            return;
        }
        const prev = byId.get(id);
        if (resolveSupportsPlaceholder(row, prev, id)) {
            NO_PLACEHOLDER_IDS.delete(id);
        } else {
            NO_PLACEHOLDER_IDS.add(id);
        }
        const nextItem = {
            id,
            name,
            category: prev?.category || mapServerCategory(row.category, id),
            icon: String(row.icon_class || row.iconClass || row.icon || prev?.icon || "bi bi-input-cursor-text"),
            title: String(row.label || row.title || prev?.title || name),
            desc: String(row.description || row.desc || prev?.desc || "")
        };
        if (prev) {
            Object.assign(prev, nextItem);
        } else {
            UITYPE_CATALOG.push(nextItem);
            byId.set(id, nextItem);
        }
    }

    function hydrateCatalog(rows) {
        if (!Array.isArray(rows) || rows.length === 0) {
            return UITYPE_CATALOG;
        }
        const byId = new Map(UITYPE_CATALOG.map(item => [item.id, item]));
        for (const row of rows) {
            mergeHydratedUiTypeRow(row, byId);
        }
        return UITYPE_CATALOG;
    }

    function autoHydrateFromEnvironment() {
        if (Array.isArray(globalThis.__AMMONLY_UITYPES__) && globalThis.__AMMONLY_UITYPES__.length > 0) {
            hydrateCatalog(globalThis.__AMMONLY_UITYPES__);
            return;
        }
        const dsEl = typeof document !== "undefined" ? document.getElementById("ammonly-uitypes-dataset") : null;
        const rawJson = dsEl?.dataset?.uitypes || "";
        if (rawJson) {
            try {
                hydrateCatalog(JSON.parse(rawJson));
            } catch (err) {
                console.warn("[AmmonlyFieldWizardCatalog] Malformed uitype dataset ignored:", err);
            }
        }
    }

    autoHydrateFromEnvironment();

    function getUiTypeById(uitypeId) {
        const num = Number.parseInt(String(uitypeId), 10) || 1001;
        return UITYPE_CATALOG.find(item => item.id === num) || UITYPE_CATALOG[0];
    }

    function isPicklistUiType(uitypeId) {
        return PICKLIST_UITYPE_IDS.has(Number.parseInt(String(uitypeId), 10));
    }

    function isRelationUiType(uitypeId) {
        return RELATION_UITYPE_IDS.has(Number.parseInt(String(uitypeId), 10));
    }

    function isCompositeUiType(uitypeId) {
        return COMPOSITE_UITYPE_IDS.has(Number.parseInt(String(uitypeId), 10));
    }

    function supportsPlaceholder(uitypeId) {
        return !NO_PLACEHOLDER_IDS.has(Number.parseInt(String(uitypeId), 10));
    }

    function renderTiles(containerEl, selectedId, activeCategory, searchQuery, onSelect, onDoubleClick) {
        if (!containerEl) {
            return;
        }
        const query = String(searchQuery || "").trim().toLowerCase();
        const cat = activeCategory || "all";

        const filtered = UITYPE_CATALOG.filter(item => {
            if (cat !== "all" && item.category !== cat) {
                return false;
            }
            if (!query) {
                return true;
            }
            const tTitle = __t(item.title);
            const tDesc = __t(item.desc);
            const haystack = `${tTitle} ${tDesc} ${item.title} ${item.desc} ${item.name} ${item.id}`.toLowerCase();
            return haystack.includes(query);
        });

        containerEl.replaceChildren();

        if (filtered.length === 0) {
            const emptyCol = document.createElement("div");
            emptyCol.className = "col-12 text-center py-4 text-secondary small";
            emptyCol.textContent = __t("No matching field types found.");
            containerEl.appendChild(emptyCol);
            return;
        }

        const currentSelected = Number.parseInt(String(selectedId), 10) || 1001;
        const fragment = document.createDocumentFragment();

        filtered.forEach(item => {
            const col = document.createElement("div");
            col.className = "col-sm-6 col-md-4";

            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `uitype-tile h-100 align-items-start ${item.id === currentSelected ? "active" : ""}`;
            btn.dataset.uitypeId = String(item.id);
            btn.setAttribute("role", "option");
            btn.setAttribute("aria-selected", item.id === currentSelected ? "true" : "false");

            const iconBox = document.createElement("span");
            iconBox.className = "uitype-tile-icon-box mt-0.5";
            const icon = document.createElement("i");
            icon.className = `${item.icon} fs-4`;
            icon.setAttribute("aria-hidden", "true");
            iconBox.appendChild(icon);

            const body = document.createElement("span");
            body.className = "uitype-tile-body";

            const title = document.createElement("span");
            title.className = "uitype-tile-title";
            title.textContent = __t(item.title);

            const desc = document.createElement("span");
            desc.className = "text-secondary fs-7 lh-sm mt-0.5 d-block text-wrap";
            desc.textContent = __t(item.desc);

            const sub = document.createElement("span");
            sub.className = "uitype-tile-sub mt-1";
            sub.textContent = `${item.name} · #${item.id}`;

            body.appendChild(title);
            body.appendChild(desc);
            body.appendChild(sub);

            btn.appendChild(iconBox);
            btn.appendChild(body);

            btn.addEventListener("click", () => {
                if (typeof onSelect === "function") {
                    onSelect(item);
                }
            });
            btn.addEventListener("dblclick", () => {
                if (typeof onSelect === "function") {
                    onSelect(item);
                }
                if (typeof onDoubleClick === "function") {
                    onDoubleClick(item);
                }
            });

            col.appendChild(btn);
            fragment.appendChild(col);
        });

        containerEl.appendChild(fragment);
    }

    globalThis.AmmonlyFieldWizardCatalog = {
        UITYPE_CATALOG,
        hydrateCatalog,
        getUiTypeById,
        isPicklistUiType,
        isRelationUiType,
        isCompositeUiType,
        supportsPlaceholder,
        renderTiles
    };
})();
