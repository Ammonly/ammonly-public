/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-studio-snippets.js
 * @description Curated HTML layout snippets, live storefront merge tokens (`{{ store.* }}`),
 *   and CMS content shortcodes (`{{ plugin:... }}`) for the 8/12 Visual CMS & Plugin Studio.
 */
(function () {
    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const SNIPPETS = [
        {
            id: "footer_company",
            icon: "bi bi-building-check",
            label: "Store Footer Info & Contact",
            desc: "Editable intro paragraph + dynamic company address, NIP, phone & email",
            html: '<p class="small shop-text-muted lh-base mb-3">'
                + "Authorized B2C &amp; B2B online store with fast shipping, automated VAT invoices, "
                + "and dedicated customer support.</p>\n{{ store.contact_block }}",
        },
        {
            id: "two_columns",
            icon: "bi bi-layout-split",
            label: "Two-Column Section",
            desc: "Responsive 50/50 side-by-side content grid",
            html: '<div class="row g-3 my-3">'
                + '<div class="col-12 col-md-6"><h3>Column 1</h3>'
                + "<p>Describe key product or service benefits.</p></div>"
                + '<div class="col-12 col-md-6"><h3>Column 2</h3>'
                + "<p>Add specifications, SLA terms, or details.</p></div>"
                + "</div>",
        },
        {
            id: "info_callout",
            icon: "bi bi-info-square",
            label: "Info Highlight Box",
            desc: "Emphasized notice or announcement callout",
            html: '<div class="alert alert-info my-3"><strong>Important notice:</strong> '
                + "Add shipping schedules, B2B discounts, or warranty terms here.</div>",
        },
        {
            id: "feature_list",
            icon: "bi bi-check2-circle",
            label: "Benefits Checklist",
            desc: "Clean bulleted list with strong lead-ins",
            html: "<ul>"
                + "<li><strong>Fast 24h dispatch</strong> — tracked courier and parcel locker delivery.</li>"
                + "<li><strong>Automated VAT invoices</strong> — instant PDF downloads for B2C and B2B.</li>"
                + "<li><strong>14-day easy returns</strong> — online RMA wizard in the Customer Portal.</li>"
                + "</ul>",
        },
        {
            id: "cta_banner",
            icon: "bi bi-megaphone",
            label: "Call-to-Action Card",
            desc: "Highlighted card with heading, summary, and action button",
            get html() {
                const cmsBase = globalThis.AmmonlyUtils?.resolveTierBasePath?.("cms", "") || "";
                const href = `${cmsBase}/contact`;
                return '<section class="card p-4 my-3 bg-body-tertiary border">'
                    + '<h3 class="h4 mb-2">Need a custom B2B quote?</h3>'
                    + '<p class="text-secondary mb-3">Contact our specialists for volume pricing and SLA options.</p>'
                    + `<a href="${href}" class="btn btn-primary">Contact Sales</a></section>`;
            },
        },
        {
            id: "faq_item",
            icon: "bi bi-question-circle",
            label: "FAQ Question & Answer",
            desc: "Structured H3 question paired with clear answer paragraph",
            html: "<h3>How quickly do you ship orders?</h3>"
                + "<p>All in-stock items ordered before 14:00 are dispatched on the same business day.</p>",
        },
        {
            id: "spec_table",
            icon: "bi bi-table",
            label: "Specification Table",
            desc: "2-column responsive Bootstrap data table",
            html: '<table class="table table-bordered my-3"><thead><tr><th>Parameter</th><th>Value</th></tr></thead>'
                + "<tbody><tr><td>Delivery time</td><td>24 hours</td></tr>"
                + "<tr><td>Warranty</td><td>24 months</td></tr></tbody></table>",
        },
        {
            id: "console_commands",
            icon: "bi bi-terminal",
            label: "Console / Terminal Commands",
            desc: "Terminal commands block with $ prompt stripping on 1-click Copy",
            html: '<pre class="cms-code-pre" data-code-lang="console" data-code-title="Terminal" '
                + 'data-code-prompt="$"><code class="language-console">'
                + "$ composer install --no-dev --optimize-autoloader\n"
                + "$ php bin/install --profile=shop</code></pre><p><br></p>",
        },
        {
            id: "code_snippet",
            icon: "bi bi-file-earmark-code",
            label: "Source Code Block",
            desc: "Syntax-highlighted code block with language badge and Copy button",
            html: '<pre class="cms-code-pre" data-code-lang="php" data-code-title="config/example.php">'
                + '<code class="language-php">&lt;?php\n\ndeclare(strict_types=1);\n\n'
                + "return ['enabled' =&gt; true];</code></pre><p><br></p>",
        },
    ];

    const STORE_TOKENS = [
        { token: "{{ store.contact_block }}", icon: "bi bi-person-vcard", label: "Full Store Contact Block" },
        { token: "{{ store.company_name }}", icon: "bi bi-building", label: "Company Name" },
        { token: "{{ store.address }}", icon: "bi bi-geo-alt", label: "Company Address" },
        { token: "{{ store.nip }}", icon: "bi bi-receipt", label: "Tax ID (NIP)" },
        { token: "{{ store.phone_link }}", icon: "bi bi-telephone", label: "Phone (Clickable Link)" },
        { token: "{{ store.email_link }}", icon: "bi bi-envelope", label: "Email (Clickable Link)" },
        { token: "{{ store.hours }}", icon: "bi bi-clock", label: "Support Hours" },
        { token: "{{ store.iban }}", icon: "bi bi-bank", label: "Bank Account (IBAN)" },
    ];

    const CMS_PLUGINS = [
        { token: "{{ plugin:store_identity }}", icon: "bi bi-patch-check", label: "Plugin: Merchant Legal Card" },
        { token: "{{ plugin:contact_form }}", icon: "bi bi-chat-square-text", label: "Plugin: Contact Form" },
        { token: "{{ plugin:shipping_payment_matrix }}", icon: "bi bi-truck", label: "Plugin: Shipping & Payments" },
        { token: "{{ plugin:newsletter }}", icon: "bi bi-envelope-paper", label: "Plugin: Newsletter Form" },
        { token: "{{ widget:featured_products limit=4 }}", icon: "bi bi-bag-star", label: "Widget: Featured Products" },
        { token: "{{ widget:latest_articles limit=4 }}", icon: "bi bi-journal-text", label: "Widget: Latest Articles" },
        {
            token: '{{ video:youtube id="dQw4w9WgXcQ" title="Tutorial Video" }}',
            icon: "bi bi-play-btn",
            label: "Video: YouTube Lite Facade",
        },
    ];

    function buildMenuItem(iconCls, title, subtitle, onClick) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "dropdown-item d-flex align-items-start gap-2 py-1.5";
        const icon = document.createElement("i");
        icon.className = `${iconCls} text-primary mt-0.5 flex-shrink-0`;
        icon.setAttribute("aria-hidden", "true");
        const body = document.createElement("span");
        body.className = "d-flex flex-column min-w-0";
        const strong = document.createElement("span");
        strong.className = "small fw-semibold text-body";
        strong.textContent = title;
        body.appendChild(strong);
        if (subtitle) {
            const sub = document.createElement("span");
            sub.className = "extra-small text-secondary text-truncate";
            sub.textContent = subtitle;
            body.appendChild(sub);
        }
        btn.append(icon, body);
        btn.addEventListener("click", onClick);
        return btn;
    }

    function populateMenus(root, onInsertHtml, onInsertToken) {
        const snippetMenu = root.querySelector(".js-studio-snippets-menu");
        if (snippetMenu && snippetMenu.dataset.populated !== "1") {
            snippetMenu.dataset.populated = "1";
            SNIPPETS.forEach((s) => {
                snippetMenu.appendChild(buildMenuItem(
                    s.icon, t(s.label, s.label), t(s.desc, s.desc), () => onInsertHtml(s.html)
                ));
            });
        }

        const tokenMenu = root.querySelector(".js-studio-tokens-menu");
        if (tokenMenu && tokenMenu.dataset.populated !== "1") {
            tokenMenu.dataset.populated = "1";
            STORE_TOKENS.forEach((item) => {
                tokenMenu.appendChild(buildMenuItem(
                    item.icon, t(item.label, item.label), item.token, () => onInsertToken(item.token)
                ));
            });
            const divider = document.createElement("div");
            divider.className = "dropdown-divider";
            tokenMenu.appendChild(divider);
            CMS_PLUGINS.forEach((item) => {
                tokenMenu.appendChild(buildMenuItem(
                    item.icon, t(item.label, item.label), item.token, () => onInsertToken(item.token)
                ));
            });
        }
    }

    globalThis.AmmonlyCmsStudioSnippets = { SNIPPETS, STORE_TOKENS, CMS_PLUGINS, populateMenus };
})();
