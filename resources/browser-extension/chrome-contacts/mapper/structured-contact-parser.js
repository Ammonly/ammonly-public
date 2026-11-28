/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mapper/structured-contact-parser.js
 * @description Lossless deterministic parsers for vCard (2.1/3.0/4.0), MECARD QR codes, and Schema.org JSON-LD.
 */
(function (root) {
    function emptyContactDraft() {
        return {
            first_name: "",
            last_name: "",
            c_o: "",
            detected_nip: "",
            job_title: "",
            gender: "",
            email: "",
            secondary_email: "",
            phone: "",
            secondary_phone: "",
            website: "",
            address_street: "",
            address_building_number: "",
            address_apartment_number: "",
            address_postal_code: "",
            address_city: "",
            address_country: "",
            tags: "browser-capture",
            description: "",
            source_url: "",
            unassigned_tokens: [],
        };
    }

    function decodeQuotedPrintableUtf8(value) {
        const cleaned = String(value || "").replace(/=\r?\n/g, "");
        if (!/=[A-F\d]{2}/i.test(cleaned)) {
            return cleaned;
        }
        try {
            const bytes = [];
            for (let i = 0; i < cleaned.length; i += 1) {
                if (cleaned[i] === "=" && /^[A-F\d]{2}$/i.test(cleaned.slice(i + 1, i + 3))) {
                    bytes.push(Number.parseInt(cleaned.slice(i + 1, i + 3), 16));
                    i += 2;
                } else {
                    bytes.push(cleaned.codePointAt(i) || 32);
                }
            }
            return new TextDecoder("utf-8").decode(new Uint8Array(bytes));
        } catch {
            return cleaned;
        }
    }

    function splitStreetAndNumbers(rawStreet) {
        const clean = String(rawStreet || "").trim().replace(/^(?:ul\.?|al\.?|pl\.?|os\.?)\s+/i, "");
        const match = /^(.+?)\s+(\d+[a-zA-Z]?)(?:\s*(?:\/|lok\.?|m\.?|apt\.?)\s*([a-zA-Z\d-]+))?$/.exec(clean);
        if (!match) {
            return { street: clean, building: "", apartment: "" };
        }
        return {
            street: match[1].trim(),
            building: match[2].trim(),
            apartment: (match[3] || "").trim(),
        };
    }

    function sanitizeSafeHttpUrl(rawUrl) {
        const trimmed = String(rawUrl || "").trim();
        if (!trimmed) {
            return "";
        }
        let withProto = "";
        if (/^https?:\/\//i.test(trimmed)) {
            withProto = trimmed;
        } else if (/^[a-z\d.-]+\.[a-z]{2,}(?:\/.*)?$/i.test(trimmed)) {
            withProto = `https://${trimmed}`;
        }
        if (!withProto) {
            return "";
        }
        try {
            const parsed = new URL(withProto);
            return parsed.protocol === "https:" || parsed.protocol === "http:" ? parsed.href : "";
        } catch {
            return "";
        }
    }

    function assignPrimaryOrSecondary(draft, primaryField, secondaryField, val) {
        if (!draft[primaryField]) {
            draft[primaryField] = val;
        } else if (!draft[secondaryField] && val !== draft[primaryField]) {
            draft[secondaryField] = val;
        }
    }

    function applyStructuredAddress(draft, parts) {
        const streetParsed = splitStreetAndNumbers(parts[2] || parts[0] || "");
        draft.address_street = draft.address_street || streetParsed.street;
        draft.address_building_number = draft.address_building_number || streetParsed.building;
        draft.address_apartment_number = draft.address_apartment_number || streetParsed.apartment;
        draft.address_city = draft.address_city || (parts[3] || "").trim();
        draft.address_postal_code = draft.address_postal_code || (parts[5] || "").trim();
        draft.address_country = draft.address_country || (parts[6] || "").trim();
    }

    const VCARD_HANDLERS = {
        N: (draft, val) => {
            const [last = "", first = ""] = val.split(";");
            draft.last_name = draft.last_name || last.trim();
            draft.first_name = draft.first_name || first.trim();
        },
        FN: (draft, val) => {
            if (!draft.first_name && !draft.last_name) {
                const tokens = val.split(/\s+/);
                draft.first_name = tokens[0] || "";
                draft.last_name = tokens.slice(1).join(" ");
            }
        },
        ORG: (draft, val) => {
            draft.c_o = draft.c_o || val.split(";")[0].trim();
        },
        TITLE: (draft, val) => {
            draft.job_title = draft.job_title || val;
        },
        ROLE: (draft, val) => {
            draft.job_title = draft.job_title || val;
        },
        EMAIL: (draft, val) => assignPrimaryOrSecondary(draft, "email", "secondary_email", val.toLowerCase()),
        TEL: (draft, val) => assignPrimaryOrSecondary(draft, "phone", "secondary_phone", val),
        URL: (draft, val) => {
            draft.website = draft.website || sanitizeSafeHttpUrl(val);
        },
        ADR: (draft, val) => applyStructuredAddress(draft, val.split(";")),
        NOTE: (draft, val) => {
            draft.description = draft.description ? `${draft.description}\n${val}` : val;
        },
    };

    function applyVcardProperty(draft, keyPart, rawVal) {
        const propName = (keyPart.split(";")[0] || "").toUpperCase();
        const handler = VCARD_HANDLERS[propName];
        if (!handler) {
            return;
        }
        const decoded = /ENCODING=QUOTED-PRINTABLE/i.test(keyPart) ? decodeQuotedPrintableUtf8(rawVal) : rawVal;
        const val = decoded.replace(/\\n/gi, "\n").replaceAll("\\,", ",").trim();
        if (val) {
            handler(draft, val);
        }
    }

    function parseVCard(text) {
        if (!/BEGIN\s*:\s*VCARD/i.test(String(text || ""))) {
            return null;
        }
        const draft = emptyContactDraft();
        const unfolded = String(text).replace(/\r?\n[ \t]/g, "");
        for (const rawLine of unfolded.split(/\r?\n/)) {
            const colonIdx = rawLine.indexOf(":");
            if (colonIdx > 0) {
                applyVcardProperty(draft, rawLine.slice(0, colonIdx).trim(), rawLine.slice(colonIdx + 1));
            }
        }
        return draft;
    }

    const MECARD_HANDLERS = {
        N: (draft, val) => {
            const [last = "", first = ""] = val.split(",");
            draft.last_name = last.trim();
            draft.first_name = first.trim();
        },
        ORG: (draft, val) => {
            draft.c_o = val;
        },
        TITLE: (draft, val) => {
            draft.job_title = val;
        },
        TEL: (draft, val) => assignPrimaryOrSecondary(draft, "phone", "secondary_phone", val),
        EMAIL: (draft, val) => assignPrimaryOrSecondary(draft, "email", "secondary_email", val.toLowerCase()),
        URL: (draft, val) => {
            draft.website = sanitizeSafeHttpUrl(val);
        },
        ADR: (draft, val) => applyStructuredAddress(draft, val.split(",")),
        NOTE: (draft, val) => {
            draft.description = val;
        },
    };

    function parseMeCard(text) {
        const raw = String(text || "").trim();
        if (!/^MECARD:/i.test(raw)) {
            return null;
        }
        const draft = emptyContactDraft();
        for (const segment of raw.slice(7).split(/(?<!\\);/)) {
            const idx = segment.indexOf(":");
            if (idx <= 0) continue;
            const handler = MECARD_HANDLERS[segment.slice(0, idx).trim().toUpperCase()];
            const val = segment.slice(idx + 1).replace(/\\([\\;,:])/g, "$1").trim();
            if (handler && val) {
                handler(draft, val);
            }
        }
        return draft;
    }

    function applyJsonLdPerson(node, draft) {
        draft.first_name = draft.first_name || String(node.givenName || "").trim();
        draft.last_name = draft.last_name || String(node.familyName || "").trim();
        if (!draft.first_name && !draft.last_name && node.name) {
            const parts = String(node.name).trim().split(/\s+/);
            draft.first_name = parts[0] || "";
            draft.last_name = parts.slice(1).join(" ");
        }
        draft.job_title = draft.job_title || String(node.jobTitle || "").trim();
        if (node.worksFor && typeof node.worksFor === "object") {
            draft.c_o = draft.c_o || String(node.worksFor.name || "").trim();
        }
    }

    function applyJsonLdCommon(node, draft) {
        const email = String(node.email || "").replace(/^mailto:/i, "").trim().toLowerCase();
        if (email) draft.email = draft.email || email;
        const tel = String(node.telephone || "").trim();
        if (tel) draft.phone = draft.phone || tel;
        draft.website = draft.website || sanitizeSafeHttpUrl(node.url || "");

        const addr = node.address;
        if (addr && typeof addr === "object") {
            applyStructuredAddress(draft, [
                "", "", String(addr.streetAddress || ""), String(addr.addressLocality || ""),
                "", String(addr.postalCode || ""), String(addr.addressCountry || ""),
            ]);
        }
    }

    function parseJsonLdNodes(nodes, draft) {
        for (const node of nodes) {
            if (!node || typeof node !== "object") continue;
            const typeVal = Array.isArray(node["@type"]) ? node["@type"].join(" ") : String(node["@type"] || "");
            if (/Person/i.test(typeVal)) {
                applyJsonLdPerson(node, draft);
            } else if (/Organization|LocalBusiness|Corporation/i.test(typeVal)) {
                draft.c_o = draft.c_o || String(node.name || "").trim();
                draft.detected_nip = draft.detected_nip || String(node.taxID || node.vatID || "").replace(/\D/g, "");
            }
            applyJsonLdCommon(node, draft);
        }
    }

    const api = {
        emptyContactDraft,
        splitStreetAndNumbers,
        sanitizeSafeHttpUrl,
        parseVCard,
        parseMeCard,
        parseJsonLdNodes,
    };

    root.AmmonlyStructuredContactParser = api;
    if (typeof module !== "undefined" && module.exports) {
        module.exports = api;
    }
})(typeof globalThis !== "undefined" ? globalThis : self);
