/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file AmmonlyCountryCatalog.js
 * @description Canonical frontend ISO 3166-1 alpha-2 country catalog (250 codes), localized display names
 *              via `Intl.DisplayNames`, ITU-T E.164 calling prefixes, and safe SVG flag DOM builders.
 * @module Shared/AmmonlyCountryCatalog
 */

(function () {
    const ENGLISH_NAMES = Object.freeze({
        AD: "Andorra", AE: "United Arab Emirates", AF: "Afghanistan", AG: "Antigua and Barbuda",
        AI: "Anguilla", AL: "Albania", AM: "Armenia", AO: "Angola", AQ: "Antarctica",
        AR: "Argentina", AS: "American Samoa", AT: "Austria", AU: "Australia", AW: "Aruba",
        AX: "Aland Islands", AZ: "Azerbaijan", BA: "Bosnia and Herzegovina", BB: "Barbados",
        BD: "Bangladesh", BE: "Belgium", BF: "Burkina Faso", BG: "Bulgaria", BH: "Bahrain",
        BI: "Burundi", BJ: "Benin", BL: "Saint Barthelemy", BM: "Bermuda", BN: "Brunei",
        BO: "Bolivia", BQ: "Caribbean Netherlands", BR: "Brazil", BS: "Bahamas", BT: "Bhutan",
        BV: "Bouvet Island", BW: "Botswana", BY: "Belarus", BZ: "Belize", CA: "Canada",
        CC: "Cocos (Keeling) Islands", CD: "Congo - Kinshasa", CF: "Central African Republic",
        CG: "Congo - Brazzaville", CH: "Switzerland", CI: "Cote d'Ivoire", CK: "Cook Islands",
        CL: "Chile", CM: "Cameroon", CN: "China", CO: "Colombia", CR: "Costa Rica",
        CU: "Cuba", CV: "Cape Verde", CW: "Curacao", CX: "Christmas Island", CY: "Cyprus",
        CZ: "Czechia", DE: "Germany", DJ: "Djibouti", DK: "Denmark", DM: "Dominica",
        DO: "Dominican Republic", DZ: "Algeria", EC: "Ecuador", EE: "Estonia", EG: "Egypt",
        EH: "Western Sahara", ER: "Eritrea", ES: "Spain", ET: "Ethiopia", FI: "Finland",
        FJ: "Fiji", FK: "Falkland Islands", FM: "Micronesia", FO: "Faroe Islands", FR: "France",
        GA: "Gabon", GB: "United Kingdom", GD: "Grenada", GE: "Georgia", GF: "French Guiana",
        GG: "Guernsey", GH: "Ghana", GI: "Gibraltar", GL: "Greenland", GM: "Gambia",
        GN: "Guinea", GP: "Guadeloupe", GQ: "Equatorial Guinea", GR: "Greece",
        GS: "South Georgia and South Sandwich Islands", GT: "Guatemala", GU: "Guam",
        GW: "Guinea-Bissau", GY: "Guyana", HK: "Hong Kong", HM: "Heard and McDonald Islands",
        HN: "Honduras", HR: "Croatia", HT: "Haiti", HU: "Hungary", ID: "Indonesia",
        IE: "Ireland", IL: "Israel", IM: "Isle of Man", IN: "India",
        IO: "British Indian Ocean Territory", IQ: "Iraq", IR: "Iran", IS: "Iceland",
        IT: "Italy", JE: "Jersey", JM: "Jamaica", JO: "Jordan", JP: "Japan", KE: "Kenya",
        KG: "Kyrgyzstan", KH: "Cambodia", KI: "Kiribati", KM: "Comoros",
        KN: "Saint Kitts and Nevis", KP: "North Korea", KR: "South Korea", KW: "Kuwait",
        KY: "Cayman Islands", KZ: "Kazakhstan", LA: "Laos", LB: "Lebanon", LC: "Saint Lucia",
        LI: "Liechtenstein", LK: "Sri Lanka", LR: "Liberia", LS: "Lesotho", LT: "Lithuania",
        LU: "Luxembourg", LV: "Latvia", LY: "Libya", MA: "Morocco", MC: "Monaco",
        MD: "Moldova", ME: "Montenegro", MF: "Saint Martin", MG: "Madagascar",
        MH: "Marshall Islands", MK: "North Macedonia", ML: "Mali", MM: "Myanmar",
        MN: "Mongolia", MO: "Macao", MP: "Northern Mariana Islands", MQ: "Martinique",
        MR: "Mauritania", MS: "Montserrat", MT: "Malta", MU: "Mauritius", MV: "Maldives",
        MW: "Malawi", MX: "Mexico", MY: "Malaysia", MZ: "Mozambique", NA: "Namibia",
        NC: "New Caledonia", NE: "Niger", NF: "Norfolk Island", NG: "Nigeria", NI: "Nicaragua",
        NL: "Netherlands", NO: "Norway", NP: "Nepal", NR: "Nauru", NU: "Niue",
        NZ: "New Zealand", OM: "Oman", PA: "Panama", PE: "Peru", PF: "French Polynesia",
        PG: "Papua New Guinea", PH: "Philippines", PK: "Pakistan", PL: "Poland",
        PM: "Saint Pierre and Miquelon", PN: "Pitcairn Islands", PR: "Puerto Rico",
        PS: "Palestine", PT: "Portugal", PW: "Palau", PY: "Paraguay", QA: "Qatar",
        RE: "Reunion", RO: "Romania", RS: "Serbia", RU: "Russia", RW: "Rwanda",
        SA: "Saudi Arabia", SB: "Solomon Islands", SC: "Seychelles", SD: "Sudan", SE: "Sweden",
        SG: "Singapore", SH: "Saint Helena", SI: "Slovenia", SJ: "Svalbard and Jan Mayen",
        SK: "Slovakia", SL: "Sierra Leone", SM: "San Marino", SN: "Senegal", SO: "Somalia",
        SR: "Suriname", SS: "South Sudan", ST: "Sao Tome and Principe", SV: "El Salvador",
        SX: "Sint Maarten", SY: "Syria", SZ: "Eswatini", TC: "Turks and Caicos Islands",
        TD: "Chad", TF: "French Southern Territories", TG: "Togo", TH: "Thailand",
        TJ: "Tajikistan", TK: "Tokelau", TL: "Timor-Leste", TM: "Turkmenistan", TN: "Tunisia",
        TO: "Tonga", TR: "Turkey", TT: "Trinidad and Tobago", TV: "Tuvalu", TW: "Taiwan",
        TZ: "Tanzania", UA: "Ukraine", UG: "Uganda", UM: "U.S. Outlying Islands",
        US: "United States", UY: "Uruguay", UZ: "Uzbekistan", VA: "Vatican City",
        VC: "Saint Vincent and the Grenadines", VE: "Venezuela", VG: "British Virgin Islands",
        VI: "U.S. Virgin Islands", VN: "Vietnam", VU: "Vanuatu", WF: "Wallis and Futuna",
        WS: "Samoa", XK: "Kosovo", YE: "Yemen", YT: "Mayotte", ZA: "South Africa",
        ZM: "Zambia", ZW: "Zimbabwe",
    });

    const DIAL_CODES = Object.freeze({
        AD: "376", AE: "971", AF: "93", AG: "1", AI: "1", AL: "355", AM: "374", AO: "244", AR: "54", AS: "1",
        AT: "43", AU: "61", AW: "297", AX: "358", AZ: "994", BA: "387", BB: "1", BD: "880", BE: "32", BF: "226",
        BG: "359", BH: "973", BI: "257", BJ: "229", BL: "590", BM: "1", BN: "673", BO: "591", BQ: "599", BR: "55",
        BS: "1", BT: "975", BW: "267", BY: "375", BZ: "501", CA: "1", CC: "61", CD: "243", CF: "236", CG: "242",
        CH: "41", CI: "225", CK: "682", CL: "56", CM: "237", CN: "86", CO: "57", CR: "506", CU: "53", CV: "238",
        CW: "599", CX: "61", CY: "357", CZ: "420", DE: "49", DJ: "253", DK: "45", DM: "1", DO: "1", DZ: "213",
        EC: "593", EE: "372", EG: "20", EH: "212", ER: "291", ES: "34", ET: "251", FI: "358", FJ: "679", FK: "500",
        FM: "691", FO: "298", FR: "33", GA: "241", GB: "44", GD: "1", GE: "995", GF: "594", GG: "44", GH: "233",
        GI: "350", GL: "299", GM: "220", GN: "224", GP: "590", GQ: "240", GR: "30", GT: "502", GU: "1", GW: "245",
        GY: "592", HK: "852", HN: "504", HR: "385", HT: "509", HU: "36", ID: "62", IE: "353", IL: "972", IM: "44",
        IN: "91", IO: "246", IQ: "964", IR: "98", IS: "354", IT: "39", JE: "44", JM: "1", JO: "962", JP: "81",
        KE: "254", KG: "996", KH: "855", KI: "686", KM: "269", KN: "1", KP: "850", KR: "82", KW: "965", KY: "1",
        KZ: "7", LA: "856", LB: "961", LC: "1", LI: "423", LK: "94", LR: "231", LS: "266", LT: "370", LU: "352",
        LV: "371", LY: "218", MA: "212", MC: "377", MD: "373", ME: "382", MF: "590", MG: "261", MH: "692", MK: "389",
        ML: "223", MM: "95", MN: "976", MO: "853", MP: "1", MQ: "596", MR: "222", MS: "1", MT: "356", MU: "230",
        MV: "960", MW: "265", MX: "52", MY: "60", MZ: "258", NA: "264", NC: "687", NE: "227", NF: "672", NG: "234",
        NI: "505", NL: "31", NO: "47", NP: "977", NR: "674", NU: "683", NZ: "64", OM: "968", PA: "507", PE: "51",
        PF: "689", PG: "675", PH: "63", PK: "92", PL: "48", PM: "508", PR: "1", PS: "970", PT: "351", PW: "680",
        PY: "595", QA: "974", RE: "262", RO: "40", RS: "381", RU: "7", RW: "250", SA: "966", SB: "677", SC: "248",
        SD: "249", SE: "46", SG: "65", SH: "290", SI: "386", SJ: "47", SK: "421", SL: "232", SM: "378", SN: "221",
        SO: "252", SR: "597", SS: "211", ST: "239", SV: "503", SX: "1", SY: "963", SZ: "268", TC: "1", TD: "235",
        TG: "228", TH: "66", TJ: "992", TK: "690", TL: "670", TM: "993", TN: "216", TO: "676", TR: "90", TT: "1",
        TV: "688", TW: "886", TZ: "255", UA: "380", UG: "256", US: "1", UY: "598", UZ: "998", VA: "39", VC: "1",
        VE: "58", VG: "1", VI: "1", VN: "84", VU: "678", WF: "681", WS: "685", XK: "383", YE: "967", YT: "262",
        ZA: "27", ZM: "260", ZW: "263",
    });

    const ALIASES = Object.freeze({
        austria: "AT", osterreich: "AT", belgia: "BE", belgium: "BE", bulgaria: "BG", canada: "CA", kanada: "CA",
        switzerland: "CH", szwajcaria: "CH", schweiz: "CH", china: "CN", chiny: "CN", cyprus: "CY", cypr: "CY",
        czechia: "CZ", "czech republic": "CZ", czechy: "CZ", cesko: "CZ", germany: "DE", deutschland: "DE",
        niemcy: "DE", denmark: "DK", dania: "DK", estonia: "EE", spain: "ES", hiszpania: "ES", espana: "ES",
        finland: "FI", finlandia: "FI", france: "FR", francja: "FR", "united kingdom": "GB", "great britain": "GB",
        uk: "GB", "wielka brytania": "GB", greece: "GR", grecja: "GR", el: "GR", croatia: "HR", chorwacja: "HR",
        hungary: "HU", wegry: "HU", ireland: "IE", irlandia: "IE", iceland: "IS", islandia: "IS", italy: "IT",
        wlochy: "IT", italia: "IT", japan: "JP", japonia: "JP", "south korea": "KR", "korea poludniowa": "KR",
        lithuania: "LT", litwa: "LT", luxembourg: "LU", luksemburg: "LU", latvia: "LV", lotwa: "LV", malta: "MT",
        netherlands: "NL", holandia: "NL", niderlandy: "NL", nederland: "NL", norway: "NO", norwegia: "NO",
        poland: "PL", polska: "PL", polen: "PL", "rzeczpospolita polska": "PL", pol: "PL", deu: "DE", gbr: "GB",
        fra: "FR", esp: "ES", ita: "IT", nld: "NL", cze: "CZ", svk: "SK", ukr: "UA", che: "CH", aut: "AT",
        swe: "SE", nor: "NO", dnk: "DK", bel: "BE", hun: "HU", rou: "RO", bgr: "BG", hrv: "HR", svn: "SI",
        ltu: "LT", lva: "LV", est: "EE", irl: "IE", portugal: "PT", portugalia: "PT", romania: "RO", rumunia: "RO",
        sweden: "SE", szwecja: "SE", slovenia: "SI", slowenia: "SI", slovakia: "SK", slowacja: "SK", turkey: "TR",
        turkiye: "TR", turcja: "TR", ukraine: "UA", ukraina: "UA", uae: "AE", "united arab emirates": "AE",
        "zjednoczone emiraty arabskie": "AE", "united states": "US", "united states of america": "US", usa: "US",
        "stany zjednoczone": "US",
    });

    const displayNamesCache = new Map();
    const optionsCache = new Map();
    const localizedNameLookupCache = new Map();

    function foldKey(raw) {
        return String(raw ?? "")
            .trim()
            .toLowerCase()
            .replaceAll("\u0142", "l")
            .normalize("NFD")
            .replace(/[\u0300-\u036f]/g, "")
            .replace(/[^a-z0-9]+/g, " ")
            .trim();
    }

    function resolveActiveLocale(explicitLocale) {
        const raw = explicitLocale
            || (typeof document !== "undefined" ? document.documentElement?.lang : "")
            || "en";
        const clean = String(raw).trim().toLowerCase().slice(0, 2);
        return /^[a-z]{2}$/.test(clean) ? clean : "en";
    }

    function getIntlDisplayNames(locale) {
        if (displayNamesCache.has(locale)) {
            return displayNamesCache.get(locale);
        }
        let instance = null;
        if (typeof Intl !== "undefined" && typeof Intl.DisplayNames === "function") {
            try {
                instance = new Intl.DisplayNames([locale], { type: "region" });
            } catch {
                instance = null;
            }
        }
        displayNamesCache.set(locale, instance);
        return instance;
    }

    function buildLocalizedReverseMap(locale) {
        if (localizedNameLookupCache.has(locale)) {
            return localizedNameLookupCache.get(locale);
        }
        const map = new Map();
        Object.entries(ENGLISH_NAMES).forEach(([iso, enName]) => {
            map.set(foldKey(enName), iso);
        });
        const dn = getIntlDisplayNames(locale);
        if (dn) {
            Object.keys(ENGLISH_NAMES).forEach((iso) => {
                try {
                    const label = dn.of(iso);
                    if (label) map.set(foldKey(label), iso);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            });
        }
        localizedNameLookupCache.set(locale, map);
        return map;
    }

    function isValidCode(raw) {
        const upper = String(raw ?? "").trim().toUpperCase();
        return Boolean(ENGLISH_NAMES[upper]);
    }

    function normalizeCode(raw, locale) {
        const clean = String(raw ?? "").trim();
        if (clean === "") return "";
        const parenMatch = clean.match(/^([A-Za-z]{2})\s*[(\[]/) || clean.match(/[(\[]([A-Za-z]{2})[)\]]$/);
        if (parenMatch && ENGLISH_NAMES[parenMatch[1].toUpperCase()]) {
            return parenMatch[1].toUpperCase();
        }
        const upper = clean.toUpperCase();
        if (ENGLISH_NAMES[upper]) return upper;
        const folded = foldKey(clean);
        if (!folded) return "";
        if (ALIASES[folded]) return ALIASES[folded];
        const activeLocale = resolveActiveLocale(locale);
        return buildLocalizedReverseMap(activeLocale).get(folded)
            || (activeLocale !== "pl" ? buildLocalizedReverseMap("pl").get(folded) : "")
            || "";
    }

    function getDisplayName(codeOrName, locale) {
        const clean = String(codeOrName ?? "").trim();
        if (clean === "") return "";
        const iso = normalizeCode(clean, locale);
        if (!iso) return clean;
        const activeLocale = resolveActiveLocale(locale);
        const dn = getIntlDisplayNames(activeLocale);
        if (dn) {
            try {
                const localized = dn.of(iso);
                if (localized && localized.toUpperCase() !== iso) {
                    return localized;
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return ENGLISH_NAMES[iso] || iso;
    }

    function getFlagUrl(codeOrName) {
        const iso = normalizeCode(codeOrName);
        return iso ? `/assets/images/flags/${iso.toLowerCase()}.svg` : "";
    }

    function getDialCode(codeOrName) {
        const iso = normalizeCode(codeOrName);
        return iso ? (DIAL_CODES[iso] || "") : "";
    }

    function getOptions(locale) {
        const activeLocale = resolveActiveLocale(locale);
        if (optionsCache.has(activeLocale)) {
            return optionsCache.get(activeLocale);
        }
        const items = Object.keys(ENGLISH_NAMES).map((iso) => ({
            value: iso,
            label: getDisplayName(iso, activeLocale),
            english: ENGLISH_NAMES[iso],
            flagUrl: `/assets/images/flags/${iso.toLowerCase()}.svg`,
            dial: DIAL_CODES[iso] || "",
        }));
        const collator = (typeof Intl !== "undefined" && typeof Intl.Collator === "function")
            ? new Intl.Collator(activeLocale)
            : null;
        items.sort((a, b) => (collator ? collator.compare(a.label, b.label) : a.label.localeCompare(b.label)));
        const frozen = Object.freeze(items);
        optionsCache.set(activeLocale, frozen);
        return frozen;
    }

    function createFlagElement(codeOrName, extraClass = "") {
        if (typeof document === "undefined") return null;
        const url = getFlagUrl(codeOrName);
        if (!url) return null;
        const img = document.createElement("img");
        img.src = url;
        img.alt = "";
        img.width = 18;
        img.height = 14;
        img.loading = "lazy";
        img.decoding = "async";
        img.setAttribute("aria-hidden", "true");
        img.className = extraClass ? `am-country-flag ${extraClass}` : "am-country-flag";
        return img;
    }

    function buildTomSelectRenderers() {
        return {
            option: (data, escape) => {
                const iso = normalizeCode(data.value);
                if (!iso) {
                    return `<div class="px-2 py-1 text-secondary">${escape(data.text || data.label || "")}</div>`;
                }
                const flag = escape(getFlagUrl(iso));
                const name = escape(getDisplayName(iso));
                return `<div class="d-flex align-items-center gap-2 py-1 px-2">`
                    + `<img src="${flag}" alt="" width="18" height="14" loading="lazy" class="am-country-flag">`
                    + `<span class="text-truncate flex-grow-1">${name}</span>`
                    + `<span class="text-body-secondary font-monospace extra-small">${escape(iso)}</span></div>`;
            },
            item: (data, escape) => {
                const iso = normalizeCode(data.value);
                if (!iso) return `<div>${escape(data.text || data.label || "")}</div>`;
                const flag = escape(getFlagUrl(iso));
                const name = escape(getDisplayName(iso));
                return `<div class="d-inline-flex align-items-center gap-1.5 text-truncate">`
                    + `<img src="${flag}" alt="" width="18" height="14" class="am-country-flag">`
                    + `<span class="text-truncate">${name}</span>`
                    + `<span class="text-body-secondary font-monospace extra-small">(${escape(iso)})</span></div>`;
            },
        };
    }

    function mountTomSelect(el) {
        if (!el || typeof globalThis.TomSelect === "undefined") return null;
        if (el.tomselect || el.classList?.contains("tomselected") || el.dataset?.tsInitialized === "1") {
            return el.tomselect || null;
        }
        el.dataset.tsInitialized = "1";
        const isRequired = Boolean(el.required || el.hasAttribute("required") || el.dataset.required === "1");
        const isDisabled = Boolean(el.disabled || el.hasAttribute("disabled"));
        const opts = getOptions().map((o) => ({
            value: o.value,
            text: `${o.label} (${o.value})`,
            label: o.label,
            english: o.english,
        }));
        const allowed = new Set(Array.from(el.options || []).map((o) => o.value).filter(Boolean));
        const effectiveOpts = allowed.size > 0 && allowed.size < opts.length
            ? opts.filter((o) => allowed.has(o.value))
            : opts;
        const ts = new globalThis.TomSelect(el, {
            options: effectiveOpts,
            valueField: "value",
            labelField: "text",
            searchField: ["label", "english", "value", "text"],
            maxOptions: 260,
            maxItems: 1,
            create: false,
            allowEmptyOption: !isRequired,
            placeholder: el.dataset.placeholder || "",
            render: buildTomSelectRenderers(),
        });
        if (isDisabled) ts.disable();
        el._ammonlyTomSelect = ts;
        return ts;
    }

    function initCountryTomSelects(scope) {
        let root = null;
        if (scope && typeof scope.querySelectorAll === "function") {
            root = scope;
        } else if (typeof document !== "undefined") {
            root = document;
        }
        if (!root || typeof globalThis.TomSelect === "undefined") return;
        root.querySelectorAll("select.engine-country-select:not([data-ts-initialized])").forEach((el) => {
            const isCountry = el.classList?.contains("engine-country-select")
                || el.dataset?.uitype === "country_picker";
            if (!isCountry || (el.disabled && el.classList?.contains("engine-bulk-input"))) return;
            try {
                mountTomSelect(el);
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
    }

    function renderGridCell(rawVal) {
        if (typeof document === "undefined") return null;
        const raw = String(rawVal ?? "").trim();
        if (raw === "" || raw === "-") return document.createTextNode("-");
        const iso = normalizeCode(raw);
        if (!iso) {
            const fallback = document.createElement("span");
            fallback.className = "text-truncate";
            fallback.textContent = raw;
            fallback.title = raw;
            return fallback;
        }
        const name = getDisplayName(iso);
        const wrap = document.createElement("span");
        wrap.className = "d-inline-flex align-items-center gap-1.5 text-truncate";
        wrap.title = `${name} (${iso})`;
        const flagEl = createFlagElement(iso);
        if (flagEl) wrap.appendChild(flagEl);
        const nameEl = document.createElement("span");
        nameEl.className = "text-truncate";
        nameEl.textContent = name;
        const codeEl = document.createElement("span");
        codeEl.className = "text-body-secondary font-monospace extra-small";
        codeEl.textContent = `(${iso})`;
        wrap.append(nameEl, codeEl);
        return wrap;
    }

    const CODES = Object.freeze(Object.keys(ENGLISH_NAMES));
    globalThis.AmmonlyCountryCatalog = Object.freeze({
        CODES, ENGLISH_NAMES, DIAL_CODES, allCodes: () => CODES,
        isValidCode, normalizeCode, getDisplayName, getCountryName: getDisplayName, getFlagUrl, getDialCode,
        getOptions, createFlagElement, renderGridCell, mountTomSelect, initCountryTomSelects,
    });
})();
