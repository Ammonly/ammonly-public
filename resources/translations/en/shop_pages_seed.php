<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'seed_page_terms_slug'    => 'terms',
    'seed_page_terms_title'   => 'Terms of Service',
    'seed_page_terms_excerpt' => 'General terms and conditions of online orders, payments, delivery, '
        . 'consumer withdrawal rights, and B2B transactions.',
    'seed_page_terms_content' => '<div class="shop-cms-legal">'
        . '<h2>1. Merchant Identification &amp; General Provisions</h2>'
        . '<p>These Terms of Service govern B2C retail purchases and B2B commercial orders placed via our online '
        . 'storefront. Seller details are maintained centrally and shown below:</p>'
        . '{{ plugin:store_identity }}'
        . '<h2>2. Placing Orders &amp; Contract Conclusion</h2>'
        . '<p>Orders may be placed 24/7 via the online shopping cart or B2B quick-order matrix. All catalog prices '
        . 'are displayed in gross and net amounts including statutory VAT. Before confirming an order, the buyer '
        . 'reviews the total product price, delivery cost, and accepts these Terms of Service.</p>'
        . '<h2>3. Payment &amp; Delivery Execution</h2>'
        . '<p>Available payment methods and carrier rates are presented transparently during checkout and on the '
        . '<a href="/shop/shipping-and-payments">Shipping &amp; Payments</a> page. VAT invoices are generated '
        . 'electronically and made available in the Customer Portal.</p>'
        . '<h2>4. Right of Withdrawal (14 Days — B2C Consumers)</h2>'
        . '<p>Consumers purchasing outside business operations may withdraw from a distance contract within '
        . '<strong>14 calendar days</strong> of receiving the shipment without stating a reason, using the online '
        . 'RMA wizard under <a href="/shop/returns-and-complaints">Returns &amp; Complaints</a>.</p>'
        . '<h2>5. Warranty, RMA Complaints &amp; B2B Provisions</h2>'
        . '<p>The Seller is liable for product conformity in accordance with applicable law. Complaints are reviewed '
        . 'within 14 calendar days of submission. For B2B corporate buyers, settlement terms and SLA schedules may '
        . 'be supplemented by individual commercial agreements.</p>'
        . '</div>',

    'seed_page_returns_slug'    => 'returns-and-complaints',
    'seed_page_returns_title'   => 'Returns & Complaints (RMA)',
    'seed_page_returns_excerpt' => 'Step-by-step instructions for 14-day consumer returns, warranty claims, '
        . 'and online RMA tracking.',
    'seed_page_returns_content' => '<div class="shop-cms-legal">'
        . '<h2>1. 14-Day Consumer Return Procedure</h2>'
        . '<ol>'
        . '<li>Send a cancellation or contract withdrawal e-mail referencing your order number to our customer '
        . 'support e-mail address listed below within 14 days of delivery.'
        . '</li>'
        . '<li>Pack the returned items securely together with the generated RMA reference number.</li>'
        . '<li>Refunds are issued within 14 calendar days using the original payment method.</li>'
        . '</ol>'
        . '<h2>2. Technical Warranty &amp; RMA Complaints</h2>'
        . '<p>If a delivered product exhibits a manufacturing defect or shipping damage, register a service ticket '
        . 'in <a href="/shop/account/complaints">Customer Account &rarr; Complaints</a>. Every claim is answered '
        . 'within 14 calendar days.</p>'
        . '<h2>3. Return Dispatch Address &amp; Support Desk</h2>'
        . '{{ plugin:store_identity }}'
        . '</div>',

    'seed_page_shipping_slug'    => 'shipping-and-payments',
    'seed_page_shipping_title'   => 'Shipping & Payment Methods',
    'seed_page_shipping_excerpt' => 'Current carrier rates, free-shipping threshold, dispatch lead times, '
        . 'and supported B2C/B2B payment channels.',
    'seed_page_shipping_content' => '<div class="shop-cms-legal">'
        . '<h2>Delivery Rates &amp; Supported Payment Channels</h2>'
        . '<p>All shipments are insured and tracked from dispatch to delivery. Current shipping fees and payment '
        . 'methods configured for our store are listed below:</p>'
        . '{{ plugin:shipping_payment_matrix }}'
        . '<h2>Order Dispatch &amp; B2B Logistics</h2>'
        . '<p>In-stock products ordered on business days are prepared for dispatch within 24 hours. Electronic VAT '
        . 'invoices (including EU VIES 0% intra-community supply verification) are issued automatically.</p>'
        . '</div>',

    'seed_page_about_slug'    => 'about-us',
    'seed_page_about_title'   => 'About Our Store',
    'seed_page_about_excerpt' => 'Learn about our commercial platform, quality standards, B2B capabilities, '
        . 'and customer service commitment.',
    'seed_page_about_content' => '<div class="shop-cms-legal">'
        . '<h2>Modern Commerce Integrated with CRM Operations</h2>'
        . '<p>Welcome to our official online storefront. Our platform connects real-time warehouse availability, '
        . 'automated VAT invoicing, B2C retail convenience, and wholesale B2B procurement in a single workspace.</p>'
        . '<ul>'
        . '<li><strong>Verified Catalog &amp; Transparent Pricing</strong> — live stock indicators and 30-day '
        . 'Omnibus lowest-price history on discounted offers.</li>'
        . '<li><strong>B2B Matrix Ordering</strong> — rapid multi-SKU ordering and automated EU VIES VAT '
        . 'verification for corporate accounts.</li>'
        . '<li><strong>Dedicated Aftersales Portal</strong> — instant PDF invoices, order tracking, and online RMA '
        . 'returns and warranty handling.</li>'
        . '</ul>'
        . '<h2>Merchant Details</h2>'
        . '{{ plugin:store_identity }}'
        . '</div>',

    'seed_page_contact_slug'    => 'contact',
    'seed_page_contact_title'   => 'Contact & Customer Support',
    'seed_page_contact_excerpt' => 'Direct customer service desk, company registration details, '
        . 'and interactive inquiry form.',
    'seed_page_contact_content' => '<div class="shop-cms-legal">'
        . '<p>Have questions regarding product specifications, an active order, or a tailored B2B quote? '
        . 'Reach our support team directly or send a message using the form below.</p>'
        . '{{ plugin:store_identity }}'
        . '<div class="mt-4">{{ plugin:contact_form }}</div>'
        . '</div>',

    'seed_page_faq_slug'    => 'faq',
    'seed_page_faq_title'   => 'Frequently Asked Questions (FAQ)',
    'seed_page_faq_excerpt' => 'Answers to common questions about ordering, VAT invoices, shipping times, '
        . 'B2B accounts, and returns.',
    'seed_page_faq_content' => '<div class="shop-cms-legal">'
        . '<h2>1. Do I need an account to place an order?</h2>'
        . '<p>No — you can complete checkout as a guest or optionally create a Customer Account in one click to '
        . 'track orders, download PDF VAT invoices, and submit RMA requests online.</p>'
        . '<h2>2. How do I receive a B2B VAT invoice?</h2>'
        . '<p>Select the <strong>B2B Company</strong> option during checkout and enter your Tax ID (NIP / EU VAT). '
        . 'Your VAT invoice is generated automatically and downloadable from your account.</p>'
        . '<h2>3. When does my order qualify for free shipping?</h2>'
        . '<p>Standard courier and parcel locker delivery are free once your cart reaches the free-shipping '
        . 'threshold shown in the cart bar and on <a href="/shop/shipping-and-payments">Shipping &amp; Payments</a>.'
        . '</p>'
        . '<h2>4. How can I return a product or file a warranty claim?</h2>'
        . '<p>Visit <a href="/shop/returns-and-complaints">Returns &amp; Complaints</a>: order cancellations and '
        . '14-day returns are submitted via e-mail, while defect claims are tracked in '
        . '<a href="/shop/account/complaints">Customer Account &rarr; Complaints</a>.</p>'
        . '</div>',

    'seed_widget_announcement_json' => '{"pill_text":"B2C & B2B","pill_icon":"bi bi-stars",'
        . '"message":"Free standard delivery on orders from 250 PLN","message_icon":"bi bi-truck",'
        . '"cta_label":"Explore Catalog","cta_url":"/shop/products"}',
    'seed_widget_hero_json' => '{"badge_lead":"Online Store & B2B Portal","badge_tag":"B2C & B2B",'
        . '"title_lead":"Products & Services","title_accent":"Integrated with CRM",'
        . '"subtitle":"Fast order fulfillment, automated VAT invoicing, real-time stock, and B2B pricing.",'
        . '"primary_cta_label":"Browse Products","primary_cta_url":"/shop/products",'
        . '"secondary_cta_label":"Categories","secondary_cta_url":"#categories",'
        . '"metrics":[{"value":"24h","label":"Fast Dispatch"},{"value":"B2B & B2C","label":"VAT Invoices"},'
        . '{"value":"14 days","label":"Online RMA"}]}',
    'seed_widget_pillars_json' => '{"columns":4,"pillars":['
        . '{"icon":"bi bi-truck","title":"Fast Fulfillment","description":"Tracked courier & locker dispatch"},'
        . '{"icon":"bi bi-receipt-cutoff","title":"Automated VAT Invoices","description":"Instant B2C & EU VIES B2B"},'
        . '{"icon":"bi bi-arrow-return-left","title":"14-Day Easy Returns","description":"Online RMA & warranty"},'
        . '{"icon":"bi bi-headset","title":"Dedicated Support","description":"Direct inquiry & product chat"}]}',
    'seed_widget_footer_about_json' => '{"html":"<p class=\\"small shop-text-muted lh-base mb-3\\">'
        . 'Modern B2C &amp; B2B online store powered by Ammonly CRM &amp; Commerce with automated invoicing, '
        . 'customer portal, and transparent RMA support.</p>"}',
];
