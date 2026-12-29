/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mapper/heuristic-contact-parser.js
 * @description Self-contained zero-AI algorithmic contact field mapper for Ammonly Workspace
 * (`t2_mod_contacts_records`).
 * Classifies emails, phones, Polish NIP checksums, streets/apartments, companies, job titles, names, and notes.
 */
(function (root) {
    const FREE_EMAIL_DOMAINS = new Set([
        "gmail.com", "googlemail.com", "outlook.com", "hotmail.com", "live.com", "icloud.com",
        "yahoo.com", "proton.me", "protonmail.com", "wp.pl", "onet.pl", "op.pl", "vp.pl",
        "interia.pl", "interia.eu", "o2.pl", "tlen.pl", "gazeta.pl", "poczta.fm",
    ]);
    const NIP_WEIGHTS = [6, 5, 7, 2, 3, 4, 5, 6, 7];

    function getMergedLexicon() {
        const catalogs = root.AmmonlyExtensionCatalogs || {};
        const en = catalogs.en?.lexicon || {};
        const pl = catalogs.pl?.lexicon || {};
        return {
            voiceReplacements: [...(pl.voiceReplacements || []), ...(en.voiceReplacements || [])],
            honorifics: new Set([...(pl.honorifics || []), ...(en.honorifics || [])]),
            companyMarkers: [...(pl.companyMarkers || []), ...(en.companyMarkers || [])],
            jobTitles: [...(pl.jobTitles || []), ...(en.jobTitles || [])],
            streetPrefixes: new Set([...(pl.streetPrefixes || []), ...(en.streetPrefixes || [])]),
        };
    }

    function isValidPolishNip(rawCandidate) {
        const digits = String(rawCandidate || "").replace(/\D/g, "");
        if (digits.length !== 10 || /^(\d)\1{9}$/.test(digits)) {
            return false;
        }
        let sum = 0;
        for (let i = 0; i < 9; i += 1) {
            sum += Number(digits[i]) * NIP_WEIGHTS[i];
        }
        const check = sum % 11;
        return check < 10 && check === Number(digits[9]);
    }

    function normalizeSpokenTranscript(rawText, lexicon) {
        let text = String(rawText || "");
        for (const [pattern, replacement] of lexicon.voiceReplacements) {
            text = text.replace(pattern, replacement);
        }
        if (text.includes("@")) {
            text = text
                .replace(/\bdot\b/gi, ".")
                .replace(/\bhyphen\b/gi, "-")
                .replace(/\bunderscore\b/gi, "_");
            let prev = "";
            while (prev !== text) {
                prev = text;
                text = text
                    .replace(/([a-z\d._+-])\s*([._-])\s*([a-z\d._+-]+\s*@)/gi, "$1$2$3")
                    .replace(/(@\s*[a-z\d.-]*?)\s*([.-])\s*([a-z\d-]+)/gi, "$1$2$3")
                    .replace(/([a-z\d._+-])\s*@\s*([a-z\d.-]+)/gi, "$1@$2");
            }
        }
        return text;
    }

    function extractEmails(text, draft) {
        const matches = text.match(/[a-z\d._%+-]+@[a-z\d.-]+\.[a-z]{2,12}/gi) || [];
        const unique = [...new Set(matches.map((m) => m.toLowerCase()))];
        unique.sort((a, b) => {
            const domA = a.split("@")[1] || "";
            const domB = b.split("@")[1] || "";
            return (FREE_EMAIL_DOMAINS.has(domA) ? 1 : 0) - (FREE_EMAIL_DOMAINS.has(domB) ? 1 : 0);
        });
        if (unique[0]) draft.email = draft.email || unique[0];
        if (unique[1]) draft.secondary_email = draft.secondary_email || unique[1];
        return text.replace(/[a-z\d._%+-]+@[a-z\d.-]+\.[a-z]{2,12}/gi, " ");
    }

    function extractWebsites(text, draft) {
        const structured = root.AmmonlyStructuredContactParser;
        const urlRe = /\b(?:https?:\/\/|www\.)[^\s,;<>()]+/gi;
        const matches = text.match(urlRe) || [];
        for (const m of matches) {
            let trimmedUrl = m;
            while (trimmedUrl.endsWith(".") || trimmedUrl.endsWith(")")) {
                trimmedUrl = trimmedUrl.slice(0, -1);
            }
            const safe = structured.sanitizeSafeHttpUrl(trimmedUrl);
            if (safe && !draft.website) {
                draft.website = safe;
            }
        }
        if (!draft.website && draft.email) {
            const domain = draft.email.split("@")[1] || "";
            if (domain && !FREE_EMAIL_DOMAINS.has(domain)) {
                draft.website = `https://${domain}`;
            }
        }
        return text.replace(urlRe, " ");
    }

    function extractNipNumbers(text, draft) {
        const nipLabelRe = /\b(?:NIP|VAT(?:\s*UE)?|TAX\s*ID)\s*:?\s*(?:PL\s*)?((?:\d[\s-]?){10})\b/gi;
        let match;
        while ((match = nipLabelRe.exec(text)) !== null) {
            const digits = match[1].replace(/\D/g, "");
            if (isValidPolishNip(digits) && !draft.detected_nip) {
                draft.detected_nip = digits;
            }
        }
        if (!draft.detected_nip) {
            const bareRe = /\b(\d{3}-\d{3}-\d{2}-\d{2}|\d{3}-\d{2}-\d{2}-\d{3}|\d{10})\b/g;
            let bareMatch;
            while ((bareMatch = bareRe.exec(text)) !== null) {
                const digits = bareMatch[1].replace(/\D/g, "");
                if (isValidPolishNip(digits)) {
                    draft.detected_nip = digits;
                    break;
                }
            }
        }
        return text.replace(nipLabelRe, " ");
    }

    function extractPhones(text, draft) {
        const phoneRe = /(?:(?:\+|00)\d{1,3}[\s.-]?)?(?:\(\d{2,3}\)[\s.-]?)?(?:\d[\s.-]?){8,11}\d/g;
        const found = [];
        let m;
        while ((m = phoneRe.exec(text)) !== null) {
            const raw = m[0].trim();
            const digits = raw.replace(/\D/g, "");
            if (digits.length < 9 || digits.length > 15 || digits === draft.detected_nip) {
                continue;
            }
            const normalized = raw.startsWith("+") ? `+${digits}` : digits;
            if (!found.includes(normalized)) {
                found.push(normalized);
            }
        }
        if (found[0]) draft.phone = draft.phone || found[0];
        if (found[1]) draft.secondary_phone = draft.secondary_phone || found[1];
        return text.replace(/(?:tel\.?|mob\.?|kom\.?|phone|mobile)\s*:?\s*/gi, " ").replace(phoneRe, " ");
    }

    function extractPostalAndCity(line, draft) {
        const plZip = /\b(\d{2}-\d{3})\s+([A-Z\u00C0-\u017F][A-Za-z\u00C0-\u017F\s-]{1,40})\b/.exec(line);
        if (plZip) {
            draft.address_postal_code = draft.address_postal_code || plZip[1];
            draft.address_city = draft.address_city || plZip[2].trim();
            draft.address_country = draft.address_country || "Poland";
            return true;
        }
        return false;
    }

    function tryClassifyStreetLine(line, lexicon, draft) {
        const structured = root.AmmonlyStructuredContactParser;
        const lower = line.toLowerCase();
        const firstToken = lower.split(/\s+/)[0]?.replace(/\.$/, "") || "";
        const hasPrefix = lexicon.streetPrefixes.has(firstToken) || lexicon.streetPrefixes.has(`${firstToken}.`);
        const hasNumberPattern = /\b[A-Za-z\u00C0-\u017F]{3,}\s+\d+[a-zA-Z]?(?:\/\d+|\s+lok\.?\s*\d+)?$/.test(line);
        if (!hasPrefix && !hasNumberPattern) {
            return false;
        }
        const parsed = structured.splitStreetAndNumbers(line);
        if (!parsed.street) {
            return false;
        }
        draft.address_street = draft.address_street || parsed.street;
        draft.address_building_number = draft.address_building_number || parsed.building;
        draft.address_apartment_number = draft.address_apartment_number || parsed.apartment;
        return true;
    }

    function containsMarker(lowerLine, markers) {
        return markers.some((marker) => {
            const escaped = marker.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
            return new RegExp(`(?:^|[\\s,./-])${escaped}(?:$|[\\s,./-])`, "i").test(lowerLine);
        });
    }

    function matchesCorporateDomain(line, email) {
        if (!email) {
            return false;
        }
        const domain = email.split("@")[1] || "";
        if (!domain || FREE_EMAIL_DOMAINS.has(domain)) {
            return false;
        }
        const stem = domain.split(".")[0].replace(/[-_]/g, "").toLowerCase();
        const compactLine = line.toLowerCase().replace(/[^a-z\d]/g, "");
        return stem.length >= 4 && compactLine.includes(stem);
    }

    function tryClassifyPersonName(line, lexicon, draft) {
        const cleaned = line
            .split(/\s+/)
            .filter((tok) => !lexicon.honorifics.has(tok.toLowerCase().replace(/\.$/, "")))
            .join(" ")
            .trim();
        const words = cleaned.split(/\s+/).filter(Boolean);
        if (words.length < 2 || words.length > 3) {
            return false;
        }
        const allCapitalizedWords = words.every(
            (w) => /^[A-Z\u00C0-\u017F][a-z\u00DF-\u017F]+(?:-[A-Z\u00C0-\u017F][a-z\u00DF-\u017F]+)?$/.test(w)
        );
        if (!allCapitalizedWords) {
            return false;
        }
        draft.first_name = words[0];
        draft.last_name = words.slice(1).join(" ");
        if (!draft.gender) {
            const lowerFirst = draft.first_name.toLowerCase();
            if (lowerFirst.endsWith("a") && lowerFirst !== "kuba" && lowerFirst !== "barnaba") {
                draft.gender = "female";
            } else {
                draft.gender = "male";
            }
        }
        return true;
    }

    function inferNameFromEmailLocalPart(draft) {
        if (draft.first_name || draft.last_name || !draft.email) {
            return;
        }
        const local = (draft.email.split("@")[0] || "").replace(/\d+/g, "");
        const parts = local.split(/[._-]+/).filter((p) => p.length >= 2);
        if (parts.length >= 2) {
            const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1).toLowerCase();
            draft.first_name = cap(parts[0]);
            draft.last_name = cap(parts[1]);
        }
    }

    function classifySingleSegment(seg, lexicon, draft) {
        const lower = seg.toLowerCase();
        if (extractPostalAndCity(seg, draft)) {
            return true;
        }
        if (!draft.address_street && tryClassifyStreetLine(seg, lexicon, draft)) {
            return true;
        }
        const isCompany = containsMarker(lower, lexicon.companyMarkers) || matchesCorporateDomain(seg, draft.email);
        if (!draft.c_o && isCompany) {
            draft.c_o = seg;
            return true;
        }
        if (!draft.job_title && containsMarker(lower, lexicon.jobTitles)) {
            draft.job_title = seg;
            return true;
        }
        return !draft.first_name && !draft.last_name && tryClassifyPersonName(seg, lexicon, draft);
    }

    function applyContextMeta(draft, contextMeta) {
        const structured = root.AmmonlyStructuredContactParser;
        draft.source_url = structured.sanitizeSafeHttpUrl(contextMeta.source_url || "");
        if (Array.isArray(contextMeta.json_ld) && contextMeta.json_ld.length > 0) {
            structured.parseJsonLdNodes(contextMeta.json_ld, draft);
        }
        if (contextMeta.mailto && !draft.email) {
            draft.email = String(contextMeta.mailto).toLowerCase();
        }
        if (contextMeta.tel && !draft.phone) {
            draft.phone = String(contextMeta.tel);
        }
    }

    function parseContactInput(rawInput, contextMeta = {}) {
        const structured = root.AmmonlyStructuredContactParser;
        const text = String(rawInput || "").trim();

        const vcardDraft = structured.parseVCard(text) || structured.parseMeCard(text);
        if (vcardDraft) {
            vcardDraft.source_url = structured.sanitizeSafeHttpUrl(contextMeta.source_url || "");
            return vcardDraft;
        }

        const draft = structured.emptyContactDraft();
        applyContextMeta(draft, contextMeta);

        const lexicon = getMergedLexicon();
        let working = normalizeSpokenTranscript(text, lexicon);
        working = extractEmails(working, draft);
        working = extractWebsites(working, draft);
        working = extractNipNumbers(working, draft);
        working = extractPhones(working, draft);

        const rawSegments = working
            .split(/\r?\n|[|•·]+|\s+-\s+|;\s+/)
            .flatMap((line) => line.split(/,\s+(?=\d{2}-\d{3}\b|ul\.?\s|al\.?\s)/i))
            .map((s) => s.replace(/\s+/g, " ").trim())
            .filter((s) => s.length >= 2);

        const notes = [];
        for (const seg of rawSegments) {
            if (!classifySingleSegment(seg, lexicon, draft)) {
                notes.push(seg);
                if (draft.unassigned_tokens.length < 12) {
                    draft.unassigned_tokens.push(seg);
                }
            }
        }

        inferNameFromEmailLocalPart(draft);
        if (notes.length > 0) {
            draft.description = draft.description ? `${draft.description}\n${notes.join("\n")}` : notes.join("\n");
        }

        return draft;
    }

    const api = {
        isValidPolishNip,
        parseContactInput,
    };

    root.AmmonlyHeuristicContactParser = api;
    if (typeof module !== "undefined" && module.exports) {
        module.exports = api;
    }
})(typeof globalThis !== "undefined" ? globalThis : self);
