/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file global-search-i18n.js
 * @description Internationalization dictionary and string match highlighting for global search.
 * @module GlobalSearch/I18n
 */

(function () {
    const EN_I18N = {
        searching: "Searching...",
        ready: "Ready to search",
        foundResults: "Found: {count} results",
        foundResults_one: "Found: {count} result",
        foundResults_few: "Found: {count} results",
        foundResults_many: "Found: {count} results",
        foundOne: "Found: 1 result",
        noResultsTitle: 'No results found for "{term}"',
        noResultsHint: "Try changing the query or using different keywords.",
        searchError: "Search error: {msg}",
        loadingModules: "Loading modules...",
        loadingSettingsError: "Loading settings error: {msg}",
        advancedSearch: "Advanced search...",
        allModules: "All",
        modeSmart: "Smart",
        modeWordsAnd: "All words (AND)",
        modeWordsOr: "Any word (OR)",
        modeExactPhrase: "Exact phrase",
        modePartial: "Partial (prefix)",
        assignedToMe: "Assigned to me",
        otherRecords: "Other records",
        noAccess: "No access",
        recentSearches: "Recent searches",
        clearRecent: "Clear",
        quickModuleJump: "Quick jump to module",
        askAi: "Ask AI Assistant",
        askAiWithQuery: 'Ask AI Assistant about "{term}"',
    };

    const EN_MODULES = {
        calendar: "Calendar",
        contacts: "Contacts",
        companies: "Companies",
        opportunities: "Opportunities",
        quotes: "Quotes",
        orders: "Orders",
        projects: "Projects",
        project_stages: "Project Stages",
        "project-stages": "Project Stages",
        project_tasks: "Project Tasks",
        "project-tasks": "Project Tasks",
        tickets: "Tickets",
        contracts: "Contracts",
        documents: "Documents",
        products: "Products",
        services: "Services",
        digitals: "Digitals",
        sold_items: "Sold Items",
        "sold-items": "Sold Items",
        emails: "Emails",
        work_time: "Work Time",
        "work-time": "Work Time",
        dashboard: "Dashboard",
        partners: "Partners",
        comments: "Comments",
        users: "Users",
        system_users: "Users",
        structure: "Structure",
        system_structure: "Structure",
        profiles: "Profiles",
        system_profiles: "Profiles",
        access: "Access Rules",
        system_access: "Access Rules",
        impersonation: "Impersonation",
        system_impersonation: "Impersonation",
        mailboxes: "Mailboxes",
        user_mailboxes: "Mailboxes",
        mail_templates: "Email Templates",
        user_mail_templates: "Email Templates",
        pdf_templates: "PDF Templates",
        taxes: "Taxes & VAT",
        discounts: "Discounts",
        currencies: "Currencies",
        automation_cron: "CRON Automation",
        cron: "CRON Automation",
        automation_queue: "Task Queue",
        queue: "Task Queue",
        task_queue: "Task Queue",
        workflows: "Workflows",
        system_administrators: "Administrators",
        administrators: "Administrators",
        system_modules: "Modules",
        modules: "Modules",
        system_uitypes: "UiTypes",
        uitypes: "UiTypes",
        system_fields: "Fields",
        fields: "Fields",
        system_sections: "Sections",
        sections: "Sections",
        system_picklists: "Picklists",
        picklists: "Picklists",
        system_tags: "Tags",
        tags: "Tags",
        system_prefixes: "Prefixes",
        prefixes: "Prefixes",
        system_menu: "Menu",
        menu: "Menu",
        system_languages: "Languages & Translations",
        languages: "Languages & Translations",
        system_translations: "Languages & Translations",
        translations: "Languages & Translations",
        system_filters: "Filters - List",
        filters: "Filters",
        system_widgets: "Widgets - Grid",
        widgets: "Widgets - Grid",
        system_widgets_record: "Widgets - Record",
        widgets_record: "Widgets - Record",
        system_actions: "System Actions",
        actions: "System Actions",
        system_relations_1m: "1:M Relations",
        system_relations_mm: "M:M Relations",
        system_relations_grid: "Grid Relations",
        system_instances: "Client Instances",
        instances: "Client Instances",
        settings_parameters: "Parameters",
        parameters: "Parameters",
        integrations: "Integrations",
        server_dns: "DNS Servers",
        dns_servers: "DNS Servers",
        server_ntp: "NTP Servers",
        ntp_servers: "NTP Servers",
        mail_servers: "Mail Servers",
        mail_smtp: "SMTP Servers",
        smtp_servers: "SMTP Servers",
        webmail: "Webmail",
        mail_queue: "Mail Queue",
        about_requirements: "Requirements",
        about_licenses: "Licenses",
        logs_auth: "Auth Logs",
        logs_sessions: "User Sessions",
        logs_cron: "CRON Logs",
        logs_api: "API Logs",
        logs_audit_create: "Audit Create",
        logs_audit_read: "Audit Read",
        logs_audit_update: "Audit Update",
        logs_audit_delete: "Audit Delete",
        user_password_resets: "Password Resets",
    };

    function getLocale() {
        const lang = document.documentElement.lang || "en";
        return lang.toLowerCase().startsWith("pl") ? "pl" : "en";
    }

    function tr(key, fallback = null, params = null) {
        const fn = globalThis.AmmonlyUtils?.t || globalThis.t;
        if (typeof fn === "function") {
            return fn(key, fallback ?? key, params);
        }
        let msg = fallback ?? key;
        if (params) {
            for (const [k, v] of Object.entries(params)) {
                msg = msg.replaceAll(`{${k}}`, String(v));
            }
        }
        return msg;
    }

    function getModuleLabel(moduleName, fallback = "") {
        const cleanName = String(moduleName || "").toLowerCase().trim().replace(/[\s-]/g, "_");
        const stripped = cleanName.replace(/^(system_|client_|mod_)/, "");
        const enLabel = EN_MODULES[cleanName] || EN_MODULES[stripped] || fallback || moduleName || "";
        return tr(`module.${cleanName}`, tr(enLabel, enLabel));
    }

    function resolvePluralSuffix(count) {
        if (typeof globalThis.AmmonlyUtils?.resolvePluralSuffix === "function") {
            return globalThis.AmmonlyUtils.resolvePluralSuffix(count, getLocale());
        }
        const num = Number(count);
        if (!Number.isFinite(num) || !Number.isInteger(num)) return "many";
        const abs = Math.abs(num);
        if (abs === 1) return "one";
        if (getLocale() === "pl") {
            const mod10 = abs % 10;
            const mod100 = abs % 100;
            if (mod10 >= 2 && mod10 <= 4 && !(mod100 >= 12 && mod100 <= 14)) return "few";
        }
        return "many";
    }

    function tp(key, count, params = {}) {
        const merged = { count, ...(params || {}) };
        if (typeof globalThis.AmmonlyUtils?.tp === "function") {
            const suffix = resolvePluralSuffix(count);
            const fb = EN_I18N[`${key}_${suffix}`] || EN_I18N[key] || key;
            return globalThis.AmmonlyUtils.tp(`search.${key}`, count, merged, fb);
        }
        const suffix = resolvePluralSuffix(count);
        const suffixedKey = `${key}_${suffix}`;
        const defaultFallback = EN_I18N[suffixedKey] || EN_I18N[key] || key;
        return tr(`search.${suffixedKey}`, tr(defaultFallback, defaultFallback, merged), merged);
    }

    function t(key, params = {}) {
        if (key === "foundResults" && params && params.count !== undefined) {
            return tp("foundResults", params.count, params);
        }
        const defaultFallback = EN_I18N[key] || key;
        return tr(`search.${key}`, tr(defaultFallback, defaultFallback, params), params);
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function highlightMatch(text, term) {
        if (!term || !text) {
            return escapeHtml(text || "");
        }
        const words = String(term)
            .replace(/[+\-"']/g, " ")
            .trim()
            .split(/\s+/)
            .filter((w) => w.length >= 2 || /^\d+$/.test(w));

        if (words.length === 0) {
            return escapeHtml(text);
        }

        const escapedWords = words.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, String.raw`\$&`));
        const regex = new RegExp(`(${escapedWords.join("|")})`, "gi");
        return escapeHtml(text).replace(regex, '<mark class="search-highlight">$1</mark>');
    }

    globalThis.AmmonlySearchI18n = {
        getLocale,
        getModuleLabel,
        resolvePluralSuffix,
        t,
        tp,
        escapeHtml,
        highlightMatch,
    };
})();
