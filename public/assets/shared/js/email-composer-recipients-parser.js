/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-recipients-parser.js
 * @description Tokenizer and domain checks for Ammonly Email Composer.
 */

(function (root) {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let cachedOrgDomains = null;

    /**
     * Safely escapes strings for HTML insertion.
     *
     * @param {string} str Input string.
     * @return {string} Escaped HTML string.
     */
    function escapeHtml(str) {
        if (!str) {
            return "";
        }
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    /**
     * Extracts uppercase avatar initials from a recipient name or email.
     *
     * @param {string} name Display name or email.
     * @return {string} Two-character initials or single character.
     */
    function getInitials(name) {
        if (!name) {
            return "@";
        }
        const clean = name.trim().replaceAll(/[^a-zA-Z0-9\s]/g, "");
        const parts = clean.split(/\s+/).filter(Boolean);
        if (parts.length >= 2) {
            return (parts[0][0] + parts[1][0]).toUpperCase();
        }
        return clean.slice(0, 2).toUpperCase() || "@";
    }

    /**
     * Extracts canonical lowercase email address from a recipient string.
     *
     * @param {string} raw Raw recipient string.
     * @return {string} Canonical email in lowercase, or empty string.
     */
    function extractEmailAddress(raw) {
        if (!raw) {
            return "";
        }
        const str = String(raw).trim();
        const start = str.indexOf("<");
        const end = str.lastIndexOf(">");
        if (start !== -1 && end > start) {
            return str.slice(start + 1, end).trim().toLowerCase();
        }
        return str.toLowerCase();
    }

    function pushTrimmedToken(results, raw) {
        const token = raw.trim();
        if (token) {
            results.push(token);
        }
    }

    /**
     * Splits comma or semicolon separated recipient string with respect to quotes and angle brackets.
     *
     * @param {string} str Comma/semicolon separated recipients string.
     * @return {Array<string>} Array of separated tokens.
     */
    function splitRecipientString(str) {
        if (!str || typeof str !== "string") {
            return [];
        }
        const results = [];
        let current = "";
        let inAngle = false;
        let inQuotes = false;
        for (const char of str) {
            if (char === '"') {
                inQuotes = !inQuotes;
                current += char;
            } else if (char === "<") {
                inAngle = true;
                current += char;
            } else if (char === ">") {
                inAngle = false;
                current += char;
            } else if ((char === "," || char === ";" || char === "\n" || char === "\r") && !inAngle && !inQuotes) {
                pushTrimmedToken(results, current);
                current = "";
            } else {
                current += char;
            }
        }
        pushTrimmedToken(results, current);
        return results;
    }

    /**
     * Parses raw recipient token into structured object.
     *
     * @param {string} raw Raw recipient token string.
     * @return {Object|null} Structured recipient object.
     */
    function parseRecipientToken(raw) {
        if (!raw) {
            return null;
        }
        const trimmed = String(raw).trim();
        if (!trimmed) {
            return null;
        }
        const start = trimmed.indexOf("<");
        const end = trimmed.lastIndexOf(">");
        let name = "";
        let email = "";
        if (start !== -1 && end > start) {
            email = trimmed.slice(start + 1, end).trim().toLowerCase();
            name = trimmed.slice(0, start).replaceAll(/['"]/g, "").trim();
        } else {
            email = trimmed.toLowerCase();
        }
        const formatted = name ? (name + " <" + email + ">") : email;
        return { name, email, formatted, type: "contact" };
    }

    /**
     * Retrieves organization internal domains from cache or REST API endpoint.
     *
     * @return {Promise<Array<string>>} List of internal domain strings.
     */
    async function fetchOrganizationDomains() {
        if (cachedOrgDomains !== null) {
            return cachedOrgDomains;
        }
        try {
            const url = typeof globalThis.AmmonlyUtils?.prefixPath === "function"
                ? globalThis.AmmonlyUtils.prefixPath("/api/v1/mail/webmail/organization-domains")
                : "/api/v1/mail/webmail/organization-domains";
            const res = await fetch(url, {
                credentials: "same-origin",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    "Accept": "application/json",
                },
            });
            if (res.ok) {
                const json = await res.json();
                cachedOrgDomains = Array.isArray(json?.data?.domains) ? json.data.domains : [];
                return cachedOrgDomains;
            }
            return [];
        } catch (err) {
            console.error("Error fetching organization domains:", err);
            return [];
        }
    }

    /**
     * Checks if any recipient in To, CC, or BCC is outside organization domains.
     *
     * @param {HTMLElement} [container] Compose container or document.
     */
    async function updateExternalRecipientWarning(container) {
        const rootEl = container || document;
        const warningEl = rootEl.querySelector("#compose-external-warning");
        if (!warningEl) {
            return;
        }

        const domains = await fetchOrganizationDomains();
        if (!domains || domains.length === 0) {
            warningEl.classList.add("d-none");
            warningEl.classList.remove("d-flex");
            return;
        }

        const inputIds = ["compose-to", "compose-cc", "compose-bcc"];
        const emails = [];

        inputIds.forEach(function (id) {
            const hidden = rootEl.querySelector("#" + id);
            if (hidden?.value.trim()) {
                const parts = splitRecipientString(hidden.value);
                parts.forEach(function (p) {
                    const e = extractEmailAddress(p);
                    if (e && !emails.includes(e.toLowerCase())) {
                        emails.push(e.toLowerCase());
                    }
                });
            }
        });

        if (emails.length === 0) {
            warningEl.classList.add("d-none");
            warningEl.classList.remove("d-flex");
            return;
        }

        let hasExternal = false;
        emails.forEach(function (email) {
            const atPos = email.lastIndexOf("@");
            if (atPos !== -1) {
                const domain = email.slice(atPos + 1).toLowerCase();
                if (!domains.includes(domain)) {
                    hasExternal = true;
                }
            }
        });

        if (hasExternal) {
            warningEl.classList.remove("d-none");
            warningEl.classList.add("d-flex");
        } else {
            warningEl.classList.add("d-none");
            warningEl.classList.remove("d-flex");
        }
    }

    /**
     * Resolves visual classes and label for recipient item type.
     *
     * @param {string} type Recipient type (contact, company, user, partner).
     * @return {{chipClass: string, avatarClass: string, badgeClass: string, typeLabel: string}}
     */
    function resolveItemTypeDisplay(type) {
        if (type === "company" || type === "account") {
            return {
                chipClass: " is-company",
                avatarClass: "is-company",
                badgeClass: "bg-purple-lt text-purple",
                typeLabel: __t("Company"),
            };
        }
        if (type === "user") {
            return {
                chipClass: " is-user",
                avatarClass: "is-user",
                badgeClass: "bg-teal-lt text-teal",
                typeLabel: __t("User"),
            };
        }
        if (type === "partner") {
            return {
                chipClass: " is-partner",
                avatarClass: "is-partner",
                badgeClass: "bg-orange-lt text-orange",
                typeLabel: __t("Partner"),
            };
        }
        return {
            chipClass: "",
            avatarClass: "",
            badgeClass: "bg-blue-lt text-primary",
            typeLabel: __t("Contact"),
        };
    }

    root.AmmonlyEmailComposerRecipientsParser = {
        escapeHtml,
        getInitials,
        extractEmailAddress,
        splitRecipientString,
        parseRecipientToken,
        fetchOrganizationDomains,
        updateExternalRecipientWarning,
        resolveItemTypeDisplay,
    };
})(globalThis);
