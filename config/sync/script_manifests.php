<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback manifests for Cross-Tier Workflow Synchronization Scripts.
 *
 * Uses dynamic tax transformations (`@gross_from_tax_rate` / `@net_from_tax_rate`) rather than hardcoded VAT rates.
 *
 * @return array<string, array<string, mixed>>
 */
$mapField = static fn(
    string $expr, string $src, string $dst, string $desc, string $dir = 'bidirectional', string $tr = 'direct'
): array => [
    'expression' => $expr, 'source_field' => $src, 'target_field' => $dst,
    'direction' => $dir, 'transform' => $tr, 'description' => $desc,
];

$mechanism = static fn(string $key, string $title, string $description): array => [
    'key' => $key, 'title' => $title, 'description' => $description, 'default_enabled' => true,
];

return [
    'CompanyAndContractSyncScript' => [
        'script_key'    => 'CompanyAndContractSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'helpdesk',
        'title'         => '1. Companies, Contacts & SLA Contracts (CRM <-> Helpdesk)',
        'source_module' => 'companies',
        'target_module' => 'companies',
        'description'   => 'Synchronizes companies with active is_helpdesk_enabled flag together '
            . 'with linked contacts and SLA contracts between CRM and Helpdesk.',
        'declarative_rules' => [
            'crm.companies.name <-> helpdesk.companies.name',
            'crm.companies.tax_identifier <-> helpdesk.companies.tax_identifier',
            'crm.companies.email <-> helpdesk.companies.email',
            'crm.companies.phone <-> helpdesk.companies.phone',
            'crm.companies.website <-> helpdesk.companies.website',
            'crm.companies.status <-> helpdesk.companies.status',
            'crm.companies.special_access <-> helpdesk.companies.special_access',
            'crm.contacts.first_name <-> helpdesk.contacts.first_name',
            'crm.contacts.last_name <-> helpdesk.contacts.last_name',
            'crm.contacts.email <-> helpdesk.contacts.email',
            'crm.contacts.company_id > helpdesk.contacts.company_id | @identity_map_lookup',
            'crm.contracts.contract_number > helpdesk.contracts.contract_number',
            'crm.contracts.subject > helpdesk.contracts.subject',
            'crm.contracts.company_id > helpdesk.contracts.company_id | @identity_map_lookup',
            'crm.sold_items.sold_item_no > helpdesk.sold_items.sold_item_no',
            'crm.sold_items.sold_item_name > helpdesk.sold_items.sold_item_name',
            'crm.sold_items.company_id > helpdesk.sold_items.company_id | @identity_map_lookup',
        ],
        'field_mappings' => [
            $mapField('crm.companies.name <-> helpdesk.companies.name', 'name', 'name', 'Full company name'),
            $mapField(
                'crm.companies.tax_identifier <-> helpdesk.companies.tax_identifier',
                'tax_identifier', 'tax_identifier', 'Tax identification number (VAT / NIP)'
            ),
            $mapField('crm.companies.email <-> helpdesk.companies.email', 'email', 'email', 'Corporate email'),
            $mapField('crm.companies.phone <-> helpdesk.companies.phone', 'phone', 'phone', 'HQ phone number'),
            $mapField(
                'crm.companies.special_access <-> helpdesk.companies.special_access',
                'special_access', 'special_access', 'Lifecycle state (1=Available, 2=Archived, 3=Deleted)'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'contract_cascade_gate',
                'Contract & Contact Cascade Gate (SLA Gate)',
                'Verifies active is_helpdesk_enabled flag and cascades linked contacts and SLA contracts.'
            ),
            $mechanism(
                'sha256_delta_hash',
                'SHA-256 Delta Hash & Anti-Loop Guard',
                'Compares payload checksum before writing to eliminate redundant updates and trigger loops.'
            ),
        ],
    ],
    'TicketCrossTierSyncScript' => [
        'script_key'    => 'TicketCrossTierSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'helpdesk',
        'title'         => '2. Service Tickets & Contact -> Portal User Bridge (CRM <-> Helpdesk)',
        'source_module' => 'tickets',
        'target_module' => 'tickets',
        'description'   => 'Bidirectional service ticket replication between CRM and Helpdesk '
            . 'with automatic CRM contact to Helpdesk portal user co-owner conversion.',
        'declarative_rules' => [
            'crm.tickets.ticket_number <-> helpdesk.tickets.ticket_number',
            'crm.tickets.subject <-> helpdesk.tickets.subject',
            'crm.tickets.description <-> helpdesk.tickets.description',
            'crm.tickets.ticket_status <-> helpdesk.tickets.ticket_status | @status_dictionary_map',
            'crm.tickets.priority <-> helpdesk.tickets.priority | @priority_dictionary_map',
            'crm.tickets.category <-> helpdesk.tickets.category',
            'crm.tickets.channel <-> helpdesk.tickets.channel',
            'crm.tickets.company_id <-> helpdesk.tickets.company_id | @identity_map_lookup',
            'crm.tickets.contact_id > helpdesk.tickets.co_owners | @contact_to_helpdesk_user',
            'crm.tickets.special_access <-> helpdesk.tickets.special_access',
        ],
        'field_mappings' => [
            $mapField('crm.tickets.subject <-> helpdesk.tickets.subject', 'subject', 'subject', 'Subject'),
            $mapField('crm.tickets.description <-> helpdesk.tickets.description', 'description', 'description', 'Body'),
            $mapField(
                'crm.tickets.ticket_status <-> helpdesk.tickets.ticket_status | @status_dictionary_map',
                'ticket_status', 'ticket_status', 'Ticket status dictionary mapping',
                'bidirectional', 'status_dictionary_map'
            ),
            $mapField(
                'crm.tickets.priority <-> helpdesk.tickets.priority | @priority_dictionary_map',
                'priority', 'priority', 'SLA priority mapping (low, normal, high, urgent)',
                'bidirectional', 'priority_dictionary_map'
            ),
            $mapField(
                'crm.tickets.company_id <-> helpdesk.tickets.company_id | @identity_map_lookup',
                'company_id', 'company_id', 'Company foreign key translation via p_core_sync_identity_map',
                'bidirectional', 'identity_map_lookup'
            ),
            $mapField(
                'crm.tickets.contact_id > helpdesk.tickets.co_owners | @contact_to_helpdesk_user',
                'contact_id', 'co_owners', 'Converts CRM contact into Helpdesk portal co-owner user',
                'crm_to_helpdesk', 'contact_to_helpdesk_user'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'contact_to_user_bridge',
                'Identity Bridge: CRM Contact <-> Helpdesk Portal User',
                'Assigns Helpdesk portal user access in co_owners when a ticket is linked to a CRM contact.'
            ),
            $mechanism(
                'parent_cascade_hydration',
                'Parent Company Auto-Cascade',
                'Ensures the parent company is synchronized before replicating the child ticket.'
            ),
            $mechanism(
                'linked_emails_bridge',
                'Linked Email Threads & Attachments Bridge',
                'Replicates associated email threads and document attachments linked to the ticket.'
            ),
        ],
    ],
    'CommentCrossTierSyncScript' => [
        'script_key'    => 'CommentCrossTierSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'helpdesk',
        'title'         => '3. Ticket Comments, External Actors & Privacy Gate (CRM <-> Helpdesk)',
        'source_module' => 'comments',
        'target_module' => 'comments',
        'description'   => 'Synchronizes public ticket replies between CRM and Helpdesk while '
            . 'blocking internal team notes (is_internal = 1).',
        'declarative_rules' => [
            'crm.comments.content <-> helpdesk.comments.content',
            'crm.comments.ticket_id <-> helpdesk.comments.ticket_id | @identity_map_lookup',
            'crm.comments.created_by <-> helpdesk.comments.created_by | @sync_actor_bridge',
            'crm.comments.is_internal <-> helpdesk.comments.is_internal | @public_only_gate',
            'crm.comments.special_access <-> helpdesk.comments.special_access',
        ],
        'field_mappings' => [
            $mapField(
                'crm.comments.content <-> helpdesk.comments.content',
                'content',
                'content',
                'Comment message body in ticket thread'
            ),
            $mapField(
                'crm.comments.ticket_id <-> helpdesk.comments.ticket_id | @identity_map_lookup',
                'ticket_id',
                'ticket_id',
                'Parent ticket ID translation via p_core_sync_identity_map',
                'bidirectional',
                'identity_map_lookup'
            ),
            $mapField(
                'crm.comments.created_by <-> helpdesk.comments.created_by | @sync_actor_bridge',
                'created_by',
                'created_by',
                'Author attribution mapping via p_core_sync_actors registry',
                'bidirectional',
                'sync_actor_bridge'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'privacy_internal_gate',
                'Internal Notes Privacy Gate (is_internal = 0)',
                'Blocks synchronization of internal agent notes (is_internal = 1) across tiers.'
            ),
            $mechanism(
                'actor_authorship_bridge',
                'Cross-Tier Actor Registry (p_core_sync_actors)',
                'Preserves author full name, role, and avatar across tiers.'
            ),
        ],
    ],
    'ShopCatalogSyncScript' => [
        'script_key'    => 'ShopCatalogSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'shop',
        'title'         => '4. E-Commerce Catalog: Suppliers, Categories, Products & Services (CRM -> Shop)',
        'source_module' => 'products',
        'target_module' => 'products',
        'description'   => 'Publishes suppliers (is_public=1), categories (is_active=1), products, '
            . 'and services (is_for_sale=1) from CRM to Shop storefront with dynamic tax calculation.',
        'declarative_rules' => [
            'crm.suppliers.name > shop.suppliers.name',
            'crm.suppliers.slug > shop.suppliers.slug',
            'crm.categories.category_name > shop.categories.category_name',
            'crm.categories.slug > shop.categories.slug',
            'crm.categories.google_product_category > shop.categories.google_product_category',
            'crm.products.product_name > shop.products.product_name',
            'crm.products.sku > shop.products.sku',
            'crm.products.sales_price > shop.products.sales_price_gross | @gross_from_tax_rate',
            'crm.products.sales_price > shop.products.sales_price_net | @net_from_tax_rate',
            'crm.products.supplier_id > shop.products.supplier_id | @identity_map_lookup',
            'crm.products.category_id > shop.products.category_id | @identity_map_lookup',
            'crm.services.service_name > shop.services.service_name',
            'crm.services.sales_price > shop.services.sales_price_gross | @gross_from_tax_rate',
        ],
        'field_mappings' => [
            $mapField(
                'crm.products.product_name > shop.products.product_name',
                'product_name',
                'product_name',
                'Commercial product title in storefront catalog',
                'crm_to_shop'
            ),
            $mapField(
                'crm.products.sales_price > shop.products.sales_price_gross | @gross_from_tax_rate',
                'sales_price',
                'sales_price_gross',
                'Gross storefront price resolved with product tax rate',
                'crm_to_shop',
                'gross_from_tax_rate'
            ),
            $mapField(
                'crm.products.sales_price > shop.products.sales_price_net | @net_from_tax_rate',
                'sales_price',
                'sales_price_net',
                'Calculated net price from catalog price using product tax rate',
                'crm_to_shop',
                'net_from_tax_rate'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'for_sale_publication_gate',
                'Commercial Publication Gate (is_for_sale = 1 & special_access = 1)',
                'Synchronizes only active products and services marked for storefront sale.'
            ),
        ],
    ],
    'ShopCustomerAndOrderSyncScript' => [
        'script_key'    => 'ShopCustomerAndOrderSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'shop',
        'title'         => '5. B2B/B2C Customers & Storefront Orders (CRM <-> Shop)',
        'source_module' => 'orders',
        'target_module' => 'shop_orders',
        'description'   => 'Bidirectional customer and contact synchronization, Shop -> CRM order '
            . 'and inventory line-item creation, and live CRM -> Shop order status synchronization.',
        'declarative_rules' => [
            'crm.companies.name <-> shop.companies.company_name',
            'crm.companies.tax_identifier <-> shop.companies.vat_id',
            'crm.contacts.email <-> shop.contacts.email',
            'shop.shop_orders.order_number > crm.orders.order_number',
            'crm.orders.order_status <-> shop.shop_orders.status | @status_dictionary_map',
            'shop.shop_orders.id > crm.orders.order_source | @const("shop_sync")',
            'shop.shop_orders.total_net > crm.orders.subtotal',
            'shop.shop_orders.total_tax > crm.orders.tax_total',
            'shop.shop_orders.total_gross > crm.orders.grand_total',
        ],
        'field_mappings' => [
            $mapField(
                'shop.shop_orders.order_number > crm.orders.order_number',
                'order_number',
                'order_number',
                'Storefront order number replicated to CRM',
                'shop_to_crm'
            ),
            $mapField(
                'crm.orders.order_status <-> shop.shop_orders.status | @status_dictionary_map',
                'order_status',
                'status',
                'Bidirectional fulfillment status mapping between CRM and Storefront',
                'bidirectional',
                'status_dictionary_map'
            ),
            $mapField(
                'shop.shop_orders.total_gross > crm.orders.grand_total',
                'grand_total',
                'total_gross',
                'Total gross order value from storefront checkout',
                'shop_to_crm'
            ),
            $mapField(
                'shop.shop_orders.id > crm.orders.order_source | @const("shop_sync")',
                'order_source',
                'id',
                'Assigns Online Store provenance in CRM order_source picklist (#245)',
                'shop_to_crm',
                'const_shop_sync'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'order_customer_deduplication',
                'Customer Tax ID & Email Deduplication on Order Sync',
                'Links incoming storefront orders to existing CRM companies and contacts.'
            ),
            $mechanism(
                'order_inventory_and_status_bridge',
                'Inventory Line Items & Live Status Bridge',
                'Replicates order items into c_mod_orders_inventory and syncs CRM order_status to Shop.'
            ),
        ],
    ],
    'NewsletterCrossTierSyncScript' => [
        'script_key'    => 'NewsletterCrossTierSyncScript',
        'source_tier'   => 'crm',
        'target_tier'   => 'shop',
        'title'         => '6. Multi-Category Newsletter & Preferences (CRM <-> Shop)',
        'source_module' => 'forms',
        'target_module' => 'shop_forms',
        'description'   => 'Replicates newsletter_category (#221) dictionary values and merges per-category '
            . 'opt-in/opt-out states (CRDT LWW-Element-Set) across Storefronts and CRM Forms (#145).',
        'declarative_rules' => [
            'panel.picklists.newsletter_category > shop.picklists.newsletter_category',
            'shop.shop_forms.email <-> crm.forms.email',
            'shop.shop_forms.campaign_public_name <-> crm.forms.campaign_public_name',
            'shop.shop_forms.submission_status <-> crm.forms.submission_status | @category_status_invariant',
        ],
        'field_mappings' => [
            $mapField('shop.shop_forms.email <-> crm.forms.email', 'email', 'email', 'Email'),
            $mapField(
                'shop.shop_forms.campaign_public_name <-> crm.forms.campaign_public_name',
                'campaign_public_name',
                'campaign_public_name',
                'Selected newsletter campaign public name',
                'bidirectional',
                'direct'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'crdt_category_opt_out_safety',
                'CRDT Per-Category Merge & Opt-Out Safety',
                'Merges multi-node category states and auto-links CRM Contact/Company/Partner by email.'
            ),
        ],
    ],
    'FormSubmissionCrossTierSyncScript' => [
        'script_key'    => 'FormSubmissionCrossTierSyncScript',
        'source_tier'   => 'shop',
        'target_tier'   => 'crm',
        'title'         => '7. Declarative CMS Form Submissions & GDPR Snapshots (Shop -> CRM Forms)',
        'source_module' => 'shop_forms',
        'target_module' => 'forms',
        'description'   => 'Replicates Write-Only CMS form submissions and SHA-256 frozen GDPR consent '
            . 'snapshots to CRM Forms (#145) with post-ACK PII eviction and decoupled #65 Workflow materialization.',
        'declarative_rules' => [
            'shop.shop_forms.event_uuid > crm.forms.event_uuid',
            'shop.shop_forms.form_key > crm.forms.form_key',
            'shop.shop_forms.form_type > crm.forms.form_type',
            'shop.shop_forms.consents_json > crm.forms.consents_json',
            'shop.shop_forms.payload_json > crm.forms.payload_json',
            'shop.shop_forms.context_json > crm.forms.context_json',
        ],
        'field_mappings' => [
            $mapField(
                'shop.shop_forms.form_key > crm.forms.form_key',
                'form_key', 'form_key', 'Form key', 'shop_to_crm'
            ),
            $mapField('shop.shop_forms.email > crm.forms.email', 'email', 'email', 'Submitter email', 'shop_to_crm'),
            $mapField(
                'shop.shop_forms.consents_json > crm.forms.consents_json',
                'consents_json', 'consents_json', 'Frozen SHA-256 GDPR consent wording snapshot', 'shop_to_crm'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'post_ack_pii_eviction',
                'On-Demand Write-Only Post-ACK PII Eviction',
                'Purges PII from s_mod_form_submissions_records after CRM inbox acknowledgement.'
            ),
            $mechanism(
                'decoupled_workflow_materialization',
                'Decoupled #65 Workflow Entity Materialization',
                'Triggers CRM Forms workflows to materialize Lead, Contact, Inquiry, or Ticket records.'
            ),
        ],
    ],
];
