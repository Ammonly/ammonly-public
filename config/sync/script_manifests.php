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
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '1. Companies, Contacts & SLA Contracts (Workspace <-> External Tier)',
        'source_module' => 'companies',
        'target_module' => 'companies',
        'description'   => 'Synchronizes active companies together '
            . 'with linked contacts and SLA contracts between Workspace and target tier.',
        'declarative_rules' => [
            'workspace.companies.name <-> cms.companies.name',
            'workspace.companies.tax_identifier <-> cms.companies.tax_identifier',
            'workspace.companies.email <-> cms.companies.email',
            'workspace.companies.phone <-> cms.companies.phone',
            'workspace.companies.website <-> cms.companies.website',
            'workspace.companies.status <-> cms.companies.status',
            'workspace.companies.special_access <-> cms.companies.special_access',
            'workspace.contacts.first_name <-> cms.contacts.first_name',
            'workspace.contacts.last_name <-> cms.contacts.last_name',
            'workspace.contacts.email <-> cms.contacts.email',
            'workspace.contacts.company_id > cms.contacts.company_id | @identity_map_lookup',
            'workspace.contracts.contract_number > cms.contracts.contract_number',
            'workspace.contracts.subject > cms.contracts.subject',
            'workspace.contracts.company_id > cms.contracts.company_id | @identity_map_lookup',
            'workspace.sold_items.sold_item_no > cms.sold_items.sold_item_no',
            'workspace.sold_items.sold_item_name > cms.sold_items.sold_item_name',
            'workspace.sold_items.company_id > cms.sold_items.company_id | @identity_map_lookup',
        ],
        'field_mappings' => [
            $mapField('workspace.companies.name <-> cms.companies.name', 'name', 'name', 'Full company name'),
            $mapField('workspace.companies.tax_identifier <-> cms.companies.tax_identifier', 'tax_identifier',
                'tax_identifier', 'Tax identification number (VAT / NIP)'),
            $mapField('workspace.companies.email <-> cms.companies.email', 'email', 'email', 'Corporate email'),
            $mapField('workspace.companies.phone <-> cms.companies.phone', 'phone', 'phone', 'HQ phone number'),
            $mapField('workspace.companies.special_access <-> cms.companies.special_access', 'special_access',
                'special_access', 'Lifecycle state (1=Available, 2=Archived, 3=Deleted)'),
        ],
        'special_mechanisms' => [
            $mechanism('contract_cascade_gate', 'Contract & Contact Cascade Gate (SLA Gate)',
                'Cascades linked contacts and active SLA contracts across synchronized tiers.'),
            $mechanism('sha256_delta_hash', 'SHA-256 Delta Hash & Anti-Loop Guard',
                'Compares payload checksum before writing to eliminate redundant updates and trigger loops.'),
        ],
    ],
    'TicketCrossTierSyncScript' => [
        'script_key'    => 'TicketCrossTierSyncScript',
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '2. Service Tickets & Contact -> Portal User Bridge (Workspace <-> External Tier)',
        'source_module' => 'tickets',
        'target_module' => 'tickets',
        'description'   => 'Bidirectional service ticket replication between Workspace and target tier '
            . 'with automatic Workspace contact to target user co-owner conversion.',
        'declarative_rules' => [
            'workspace.tickets.ticket_number <-> cms.tickets.ticket_number',
            'workspace.tickets.subject <-> cms.tickets.subject',
            'workspace.tickets.description <-> cms.tickets.description',
            'workspace.tickets.ticket_status <-> cms.tickets.ticket_status | @status_dictionary_map',
            'workspace.tickets.priority <-> cms.tickets.priority | @priority_dictionary_map',
            'workspace.tickets.category <-> cms.tickets.category',
            'workspace.tickets.channel <-> cms.tickets.channel',
            'workspace.tickets.company_id <-> cms.tickets.company_id | @identity_map_lookup',
            'workspace.tickets.contact_id > cms.tickets.co_owners | @contact_to_portal_user',
            'workspace.tickets.special_access <-> cms.tickets.special_access',
        ],
        'field_mappings' => [
            $mapField('workspace.tickets.subject <-> cms.tickets.subject', 'subject', 'subject', 'Subject'),
            $mapField(
                'workspace.tickets.description <-> cms.tickets.description',
                'description', 'description', 'Body'
            ),
            $mapField(
                'workspace.tickets.ticket_status <-> cms.tickets.ticket_status | @status_dictionary_map',
                'ticket_status', 'ticket_status', 'Ticket status dictionary mapping',
                'bidirectional', 'status_dictionary_map'
            ),
            $mapField(
                'workspace.tickets.priority <-> cms.tickets.priority | @priority_dictionary_map',
                'priority', 'priority', 'SLA priority mapping (low, normal, high, urgent)',
                'bidirectional', 'priority_dictionary_map'
            ),
            $mapField(
                'workspace.tickets.company_id <-> cms.tickets.company_id | @identity_map_lookup',
                'company_id', 'company_id', 'Company foreign key translation via t1_core_sync_identity_map',
                'bidirectional', 'identity_map_lookup'
            ),
            $mapField(
                'workspace.tickets.contact_id > cms.tickets.co_owners | @contact_to_portal_user',
                'contact_id', 'co_owners', 'Converts Workspace contact into target tier co-owner user',
                'workspace_to_cms', 'contact_to_portal_user'
            ),
        ],
        'special_mechanisms' => [
            $mechanism('contact_to_user_bridge', 'Identity Bridge: Workspace Contact <-> Target Tier User',
                'Assigns target tier user access in co_owners when a ticket is linked to a Workspace contact.'),
            $mechanism('parent_cascade_hydration', 'Parent Company Auto-Cascade',
                'Ensures the parent company is synchronized before replicating the child ticket.'),
            $mechanism('linked_emails_bridge', 'Linked Email Threads & Attachments Bridge',
                'Replicates associated email threads and document attachments linked to the ticket.'),
        ],
    ],
    'CommentCrossTierSyncScript' => [
        'script_key'    => 'CommentCrossTierSyncScript',
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '3. Ticket Comments, External Actors & Privacy Gate (Workspace <-> External Tier)',
        'source_module' => 'comments',
        'target_module' => 'comments',
        'description'   => 'Synchronizes public ticket replies across tiers while '
            . 'blocking internal team notes (is_internal = 1).',
        'declarative_rules' => [
            'workspace.comments.content <-> cms.comments.content',
            'workspace.comments.ticket_id <-> cms.comments.ticket_id | @identity_map_lookup',
            'workspace.comments.created_by <-> cms.comments.created_by | @sync_actor_bridge',
            'workspace.comments.is_internal <-> cms.comments.is_internal | @public_only_gate',
            'workspace.comments.special_access <-> cms.comments.special_access',
        ],
        'field_mappings' => [
            $mapField(
                'workspace.comments.content <-> cms.comments.content',
                'content',
                'content',
                'Comment message body in ticket thread'
            ),
            $mapField(
                'workspace.comments.ticket_id <-> cms.comments.ticket_id | @identity_map_lookup',
                'ticket_id',
                'ticket_id',
                'Parent ticket ID translation via t1_core_sync_identity_map',
                'bidirectional',
                'identity_map_lookup'
            ),
            $mapField(
                'workspace.comments.created_by <-> cms.comments.created_by | @sync_actor_bridge',
                'created_by',
                'created_by',
                'Author attribution mapping via t1_core_sync_actors registry',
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
                'Cross-Tier Actor Registry (t1_core_sync_actors)',
                'Preserves author full name, role, and avatar across tiers.'
            ),
        ],
    ],
    'ShopCatalogSyncScript' => [
        'script_key'    => 'ShopCatalogSyncScript',
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '4. E-Commerce Catalog: Suppliers, Categories, Products & Services (Workspace -> CMS)',
        'source_module' => 'products',
        'target_module' => 'products',
        'description'   => 'Publishes suppliers (is_public=1), categories (special_access=1), products, '
            . 'and services (is_for_sale=1) from Workspace to CMS catalog with dynamic tax calculation.',
        'declarative_rules' => [
            'workspace.suppliers.name > cms.suppliers.name',
            'workspace.suppliers.slug > cms.suppliers.slug',
            'workspace.categories.category_name > cms.categories.category_name',
            'workspace.categories.slug > cms.categories.slug',
            'workspace.categories.google_product_category > cms.categories.google_product_category',
            'workspace.products.product_name > cms.products.product_name',
            'workspace.products.sku > cms.products.sku',
            'workspace.products.sales_price > cms.products.sales_price_gross | @gross_from_tax_rate',
            'workspace.products.sales_price > cms.products.sales_price_net | @net_from_tax_rate',
            'workspace.products.supplier_id > cms.products.supplier_id | @identity_map_lookup',
            'workspace.products.category_id > cms.products.category_id | @identity_map_lookup',
            'workspace.services.service_name > cms.services.service_name',
            'workspace.services.sales_price > cms.services.sales_price_gross | @gross_from_tax_rate',
        ],
        'field_mappings' => [
            $mapField(
                'workspace.products.product_name > cms.products.product_name',
                'product_name',
                'product_name',
                'Commercial product title in CMS catalog',
                'workspace_to_cms'
            ),
            $mapField(
                'workspace.products.sales_price > cms.products.sales_price_gross | @gross_from_tax_rate',
                'sales_price',
                'sales_price_gross',
                'Gross CMS price resolved with product tax rate',
                'workspace_to_cms',
                'gross_from_tax_rate'
            ),
            $mapField(
                'workspace.products.sales_price > cms.products.sales_price_net | @net_from_tax_rate',
                'sales_price',
                'sales_price_net',
                'Calculated net price from catalog price using product tax rate',
                'workspace_to_cms',
                'net_from_tax_rate'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'for_sale_publication_gate',
                'Commercial Publication Gate (is_for_sale = 1 & special_access = 1)',
                'Synchronizes only active products and services marked for public sale.'
            ),
        ],
    ],
    'ShopCustomerAndOrderSyncScript' => [
        'script_key'    => 'ShopCustomerAndOrderSyncScript',
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '5. B2B/B2C Customers & CMS Orders (Workspace <-> CMS)',
        'source_module' => 'orders',
        'target_module' => 'cms_orders',
        'description'   => 'Bidirectional customer and contact synchronization, CMS -> Workspace order '
            . 'and line-item creation, and live Workspace -> CMS order status synchronization.',
        'declarative_rules' => [
            'workspace.companies.name <-> cms.companies.company_name',
            'workspace.companies.tax_identifier <-> cms.companies.vat_id',
            'workspace.contacts.email <-> cms.contacts.email',
            'cms.cms_orders.order_number > workspace.orders.order_number',
            'workspace.orders.order_status <-> cms.cms_orders.status | @status_dictionary_map',
            'cms.cms_orders.id > workspace.orders.order_source | @const("cms_sync")',
            'cms.cms_orders.total_net > workspace.orders.subtotal',
            'cms.cms_orders.total_tax > workspace.orders.tax_total',
            'cms.cms_orders.total_gross > workspace.orders.grand_total',
        ],
        'field_mappings' => [
            $mapField(
                'cms.cms_orders.order_number > workspace.orders.order_number',
                'order_number',
                'order_number',
                'CMS order number replicated to Workspace',
                'cms_to_workspace'
            ),
            $mapField(
                'workspace.orders.order_status <-> cms.cms_orders.status | @status_dictionary_map',
                'order_status',
                'status',
                'Bidirectional fulfillment status mapping between Workspace and CMS',
                'bidirectional',
                'status_dictionary_map'
            ),
            $mapField(
                'cms.cms_orders.total_gross > workspace.orders.grand_total',
                'grand_total',
                'total_gross',
                'Total gross order value from CMS checkout',
                'cms_to_workspace'
            ),
            $mapField(
                'cms.cms_orders.id > workspace.orders.order_source | @const("cms_sync")',
                'order_source',
                'id',
                'Assigns Online Store provenance in Workspace order_source picklist (#245)',
                'cms_to_workspace',
                'const_cms_sync'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'order_customer_deduplication',
                'Customer Tax ID & Email Deduplication on Order Sync',
                'Links incoming CMS orders to existing Workspace companies and contacts.'
            ),
            $mechanism(
                'order_line_items_and_status_bridge',
                'Order Line Items & Live Status Bridge',
                'Replicates order items into t2_mod_orders_line_items and syncs Workspace order_status to CMS.'
            ),
        ],
    ],
    'NewsletterCrossTierSyncScript' => [
        'script_key'    => 'NewsletterCrossTierSyncScript',
        'source_tier'   => 'workspace',
        'target_tier'   => 'cms',
        'title'         => '6. Multi-Category Newsletter & Preferences (Workspace <-> CMS)',
        'source_module' => 'forms',
        'target_module' => 'cms_forms',
        'description'   => 'Replicates newsletter_category (#221) dictionary values and merges per-category '
            . 'opt-in/opt-out states (CRDT LWW-Element-Set) across CMS and Workspace Forms (#145).',
        'declarative_rules' => [
            'panel.picklists.newsletter_category > cms.picklists.newsletter_category',
            'cms.cms_forms.email <-> workspace.forms.email',
            'cms.cms_forms.campaign_public_name <-> workspace.forms.campaign_public_name',
            'cms.cms_forms.submission_status <-> workspace.forms.submission_status | @category_status_invariant',
        ],
        'field_mappings' => [
            $mapField('cms.cms_forms.email <-> workspace.forms.email', 'email', 'email', 'Email'),
            $mapField(
                'cms.cms_forms.campaign_public_name <-> workspace.forms.campaign_public_name',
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
                'Merges multi-node category states and auto-links Workspace Contact/Company/Partner by email.'
            ),
        ],
    ],
    'FormSubmissionCrossTierSyncScript' => [
        'script_key'    => 'FormSubmissionCrossTierSyncScript',
        'source_tier'   => 'cms',
        'target_tier'   => 'workspace',
        'title'         => '7. Declarative CMS Form Submissions & GDPR Snapshots (CMS -> Workspace Forms)',
        'source_module' => 'cms_forms',
        'target_module' => 'forms',
        'description'   => 'Replicates Write-Only CMS form submissions and SHA-256 frozen GDPR consent '
            . 'snapshots to Workspace Forms (#145) with post-ACK PII eviction and #65 Workflow materialization.',
        'declarative_rules' => [
            'cms.cms_forms.event_uuid > workspace.forms.event_uuid',
            'cms.cms_forms.form_key > workspace.forms.form_key',
            'cms.cms_forms.form_type > workspace.forms.form_type',
            'cms.cms_forms.consents_json > workspace.forms.consents_json',
            'cms.cms_forms.payload_json > workspace.forms.payload_json',
            'cms.cms_forms.context_json > workspace.forms.context_json',
        ],
        'field_mappings' => [
            $mapField(
                'cms.cms_forms.form_key > workspace.forms.form_key',
                'form_key', 'form_key', 'Form key', 'cms_to_workspace'
            ),
            $mapField(
                'cms.cms_forms.email > workspace.forms.email',
                'email', 'email', 'Submitter email', 'cms_to_workspace'
            ),
            $mapField(
                'cms.cms_forms.consents_json > workspace.forms.consents_json',
                'consents_json', 'consents_json', 'Frozen SHA-256 GDPR consent wording snapshot', 'cms_to_workspace'
            ),
        ],
        'special_mechanisms' => [
            $mechanism(
                'post_ack_pii_eviction',
                'On-Demand Write-Only Post-ACK PII Eviction',
                'Purges PII from t3_mod_form_submissions_records after Workspace inbox acknowledgement.'
            ),
            $mechanism(
                'decoupled_workflow_materialization',
                'Decoupled #65 Workflow Entity Materialization',
                'Triggers Workspace Forms workflows to materialize Lead, Contact, Inquiry, or Ticket records.'
            ),
        ],
    ],
];
