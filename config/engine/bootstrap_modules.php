<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB bootstrap module & projection fallback definitions.
 *
 * Runtime services resolve module ownership, tier allowances, Kanban/Calendar configs, and route
 * aliases directly from `*_core_module_records` and `*_core_field_records`. This configuration
 * acts strictly as the declarative fallback when `$pdo === null` or minimal SQLite schemas omit
 * catalog tables in isolated unit tests.
 *
 * @return array<string, mixed>
 */
$cpTier = \App\Core\Tier\Domain\Model\AppTier::controlPlane();
$wsTier = \App\Core\Tier\Domain\Model\AppTier::workspace();
$cmsTier = \App\Core\Tier\Domain\Model\AppTier::cms();
$cpId = $cpTier->tierId();
$wsId = $wsTier->tierId();
$cmsId = $cmsTier->tierId();
$allTierIds = array_values(array_unique(array_map(
    static fn(\App\Core\Tier\Domain\Model\TierDescriptor $d): int => $d->id,
    array_values(\App\Core\Tier\Domain\Service\TierRegistry::all())
)));

return [
    'common_modules' => [
        'dashboard', 'calendar', 'webmail',
    ],
    'geocoding_modules' => [
        'companies', 'partners', 'contacts', 'warehouses', 'places',
    ],
    'control_plane_only' => [
        'server_instances', 'sso_providers', 'sync_profiles',
        'system_api', 'system_debugging', 'system_record_views', 'system_sharing', 'system_updates',
    ],
    'workload_system_modules' => [
        'account_lockouts', 'automation_cron', 'automation_queue',
        'logs_api', 'logs_cron', 'mail_queue', 'mail_servers', 'mail_smtp',
        'sync_monitor', 'user_password_resets', 'workflows',
    ],
    'configuration_modules' => [
        'about_libraries', 'about_licenses', 'about_requirements',
        'access', 'account_lockouts', 'actions', 'automation_cron', 'automation_queue',
        'checklist', 'cron', 'currencies', 'data_mapping', 'discounts', 'fields', 'filters',
        'impersonation', 'instances', 'integrations', 'ksef_sync_logs', 'layout_widgets',
        'logs_ai_chat', 'logs_api', 'logs_audit_actions', 'logs_audit_create', 'logs_audit_delete',
        'logs_audit_guest', 'logs_audit_read', 'logs_audit_update', 'logs_auth', 'logs_cron', 'logs_sessions',
        'mail_queue', 'mail_reputation', 'mail_reputation_events', 'mail_servers', 'mail_smtp', 'mail_templates',
        'menu', 'modules',
        'pdf_templates', 'picklists', 'prefixes', 'profiles', 'queue',
        'relations_1m', 'relations_grid', 'relations_mm', 'sections',
        'server_dns', 'server_instances', 'settings', 'settings_parameters',
        'cms_payment_methods', 'cms_shipping_methods', 'sso_providers', 'structure',
        'sync_monitor', 'sync_profiles',
        'system_access', 'system_actions', 'system_api', 'system_debugging', 'system_fields',
        'system_filters', 'system_languages', 'system_menu', 'system_modules', 'system_picklists',
        'system_prefixes', 'system_profiles', 'system_record_views', 'system_relations_1m',
        'system_relations_grid', 'system_relations_mm', 'system_sections', 'system_sharing',
        'system_structure', 'system_tags', 'system_uitypes', 'system_updates', 'system_users',
        'system_view_templates', 'system_widgets', 'system_widgets_layout',
        'tags', 'taxes', 'uitypes', 'user_password_resets', 'users', 'view_templates',
        'widgets', 'workflows',
    ],
    'multi_tier_modules' => [
        'companies'              => [$wsId],
        'tickets'                => [$wsId],
        'contracts'              => [$wsId],
        'work_time'              => [$wsId],
        'documents'              => [$wsId],
        'comments'               => [$wsId],
        'sold_items'             => [$wsId],
        'knowledge_base'         => [$wsId],
        'process_targets'        => [$wsId],
        'emails'                 => [$wsId],
        'maps'                   => [$cpId, $wsId],
        'categories'             => $allTierIds,
        'carts'                  => [$wsId],
        'inquiries'              => [$wsId],
        'reviews'                => [$wsId],
        'campaigns'              => [$wsId],
        'warehouses'             => [$wsId],
        'goods_receipts'         => [$wsId],
        'goods_issues'           => [$wsId],
        'internal_receipts'      => [$wsId],
        'internal_issues'        => [$wsId],
        'warehouse_returns'      => [$wsId],
        'warehouse_transfers_out' => [$wsId],
        'warehouse_transfers_in' => [$wsId],
        'purchase_orders'        => [$wsId],
        'orders'                 => [$wsId, $cmsId],
        'order'                  => [$wsId, $cmsId],
        'cms_categories'         => [$cpId, $cmsId],
        'cms_payment_methods'    => [$cpId, $cmsId],
        'cms_shipping_methods'   => [$cpId, $cmsId],
        'cms_pages'              => $allTierIds,
        'pages'                  => $allTierIds,
        'notifications'          => $allTierIds,
        'mail_reputation'        => [$cpId],
        'mail_reputation_events' => [$cpId],
        'ksef_sync_logs'         => [$cpId],
    ],
    'tier_modules' => [
        'panel' => [
            'about', 'about_licenses', 'about_libraries', 'server_instances', 'serverinstances',
            'system_instances', 'system_logs', 'systemlogs', 'platform_settings',
            'system_debugging', 'maps', 'ksef_sync_logs',
        ],
        'workspace' => [
            'companies', 'contacts', 'opportunities', 'quotes', 'orders', 'order', 'contracts', 'projects',
            'project_stages', 'project_tasks', 'tickets', 'products', 'services',
            'digitals', 'sold_items', 'knowledge_base', 'categories', 'forms', 'suppliers',
            'calendar', 'webmail', 'emails', 'work_time', 'comments', 'dav', 'documents', 'partners',
            'mailboxes', 'mailbox', 'user_mailboxes', 'usermailboxes', 'line_items', 'pricing_lookup',
            'carts', 'inquiries', 'reviews', 'campaigns', 'process_targets', 'accounts', 'invoices',
            'cost_invoices', 'proforma_invoices', 'invoice_payments', 'bank_accounts',
            'warehouses', 'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
            'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in', 'purchase_orders',
        ],
        'cms' => [
            'cart', 'checkout',
            'product_variants', 'product_attributes', 'product_media',
            'cms_orders', 'cms_products', 'cms_services', 'cms_categories',
            'cms_cart', 'cms_companies', 'cms_contacts', 'cms_catalog',
            'cms_settings', 'cms_banners', 'cms_pages', 'cms_reviews', 'cms_inquiries',
            'cms_payment_methods', 'cms_shipping_methods', 'cms_checkout', 'cms_returns',
            'cms_complaints', 'cms_quotes', 'cms_digital_deliveries', 'cms_invoices', 'cms_tickets',
            'cms_forms',
        ],
    ],
    'panel_managed_modules' => [
        'logs_auth', 'logs_sessions', 'logs_ai_chat', 'logs_audit_create', 'logs_audit_read', 'logs_audit_update',
        'logs_audit_delete', 'logs_audit_actions', 'logs_api', 'logs_cron', 'users', 'system_users',
        'structure', 'system_structure', 'system_modules', 'modules', 'system_fields', 'fields',
        'system_sections', 'sections', 'system_filters', 'filters', 'system_picklists', 'picklists',
        'system_tags', 'tags', 'system_uitypes', 'uitypes', 'system_prefixes', 'prefixes',
        'system_actions', 'actions', 'system_profiles', 'profiles', 'system_access', 'access',
        'system_relations_1m', 'relations_1m', 'system_relations_mm', 'relations_mm',
        'system_relations_grid', 'relations_grid', 'system_widgets', 'widgets',
        'settings_parameters', 'settings',
        'currencies', 'taxes', 'discounts', 'mail_templates', 'pdf_templates',
        'automation_cron', 'cron', 'automation_queue', 'queue', 'workflows', 'checklist', 'integrations',
        'notifications', 'categories', 'cms_categories',
        'cms_pages', 'pages', 'cms_payment_methods', 'cms_shipping_methods', 'view_templates',
        'system_view_templates',
        'layout_widgets', 'system_widgets_layout', 'system_menu', 'menu',
        'data_mapping', 'user_password_resets', 'account_lockouts',
        'mail_smtp', 'mail_queue', 'mail_servers', 'user_mailboxes',
        'mail_reputation', 'mail_reputation_events', 'ksef_sync_logs', 'sync_monitor',
    ],
    'route_aliases' => [
        'user_password_resets' => ['/logs/password-resets'],
        'users'                => [
            '/users', '/system/users', '/panel/users', '/workspace/users',
            '/cms/users', '/cms/customers',
        ],
        'system_users'         => [
            '/users', '/system/users', '/panel/users', '/workspace/users',
            '/cms/users', '/cms/customers',
        ],
        'system_profiles'      => ['/profiles', '/system/profiles'],
        'system_languages'     => ['/translations', '/system/translations'],
        'system_structure'     => ['/structure', '/system/structure'],
        'layout_widgets'       => ['/system/plugins', '/system/widgets-layout'],
        'notifications'        => ['/notifications', '/system/notifications'],
    ],
    'kanban_defaults' => [
        'tickets' => [
            'table'       => $wsTier->moduleTable('tickets'),
            'status_col'  => 'ticket_status',
            'name_col'    => 'subject',
            'picklist_id' => 61,
            'mod_id'      => 50,
        ],
        'projects' => [
            'table'       => $wsTier->moduleTable('projects'),
            'status_col'  => 'project_status',
            'name_col'    => 'project_name',
            'picklist_id' => 110,
            'mod_id'      => 75,
        ],
        'project_stages' => [
            'table'       => $wsTier->moduleTable('project_stages'),
            'status_col'  => 'stage_status',
            'name_col'    => 'stage_name',
            'picklist_id' => 113,
            'mod_id'      => 76,
        ],
        'project_tasks' => [
            'table'       => $wsTier->moduleTable('project_tasks'),
            'status_col'  => 'task_status',
            'name_col'    => 'task_name',
            'picklist_id' => 116,
            'mod_id'      => 77,
        ],
        'campaigns' => [
            'table'       => $wsTier->moduleTable('campaigns'),
            'status_col'  => 'campaign_status',
            'name_col'    => 'name',
            'picklist_id' => 1052,
            'mod_id'      => 105,
        ],
        'goods_receipts' => [
            'table' => $wsTier->moduleTable('goods_receipts'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 151,
        ],
        'goods_issues' => [
            'table' => $wsTier->moduleTable('goods_issues'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 152,
        ],
        'internal_receipts' => [
            'table' => $wsTier->moduleTable('internal_receipts'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 153,
        ],
        'internal_issues' => [
            'table' => $wsTier->moduleTable('internal_issues'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 154,
        ],
        'warehouse_returns' => [
            'table' => $wsTier->moduleTable('warehouse_returns'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 155,
        ],
        'warehouse_transfers_out' => [
            'table' => $wsTier->moduleTable('warehouse_transfers_out'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 156,
        ],
        'warehouse_transfers_in' => [
            'table' => $wsTier->moduleTable('warehouse_transfers_in'),
            'status_col' => 'document_status', 'name_col' => 'document_number', 'picklist_id' => 422, 'mod_id' => 157,
        ],
        'purchase_orders' => [
            'table' => $wsTier->moduleTable('purchase_orders'),
            'status_col' => 'po_status', 'name_col' => 'po_number', 'picklist_id' => 423, 'mod_id' => 158,
        ],
    ],
    'calendar_projection' => [
        'title_candidates' => [
            'subject', 'title', 'name', 'project_name', 'task_name', 'stage_name', 'order_number', 'quote_number',
        ],
        'start_candidates' => [
            'start_date', 'start_time', 'due_date', 'issue_date', 'order_date', 'valid_until', 'created_at',
        ],
        'end_candidates' => [
            'end_date', 'end_time', 'due_date', 'valid_until', 'expiration_date', 'start_date',
        ],
    ],
    'related_parent_fk_map' => [
        'companies'      => ['company_id', 'related_party_ref'],
        'partners'       => ['partner_id', 'related_party_ref'],
        'suppliers'      => ['supplier_id', 'related_party_ref'],
        'contacts'       => ['contact_id', 'contact_ref', 'related_party_ref'],
        'opportunities'  => ['opportunity_id', 'process_ref'],
        'projects'       => ['project_id', 'process_ref'],
        'contracts'      => ['contract_id', 'process_ref'],
        'campaigns'      => ['campaign_id', 'process_ref'],
        'project_stages' => ['stage_id', 'subprocess_ref'],
        'project_tasks'  => ['task_id', 'subprocess_ref'],
        'tickets'        => ['ticket_id', 'subprocess_ref'],
        'quotes'            => ['quote_id', 'subprocess_ref'],
        'orders'            => ['order_id', 'source_order_id', 'subprocess_ref'],
        'purchase_orders'   => ['purchase_order_id', 'subprocess_ref'],
        'proforma_invoices' => ['proforma_id', 'subprocess_ref'],
        'invoices'          => ['invoice_id', 'corrected_invoice_id', 'subprocess_ref'],
        'cost_invoices'     => ['cost_invoice_id', 'corrected_cost_invoice_id', 'subprocess_ref'],
        'bank_accounts'     => ['bank_account_id', 'seller_bank_account_id', 'supplier_bank_account_id'],
        'warehouses'        => ['warehouse_id', 'source_warehouse_id', 'target_warehouse_id', 'parent_id'],
        'warehouse_transfers_out' => ['paired_document_id'],
        'warehouse_transfers_in'  => ['paired_document_id'],
    ],
    'mm_primary_fields' => [
        'contacts'          => ['first_name', 'last_name', 'job_title', 'email', 'phone', 'address_city'],
        'companies'         => ['name', 'tax_identifier', 'email', 'phone', 'address_city', 'status'],
        'partners'          => ['name', 'tax_identifier', 'email', 'phone', 'address_city', 'status'],
        'tickets'           => ['ticket_no', 'subject', 'ticket_status', 'priority', 'resolution_due'],
        'contracts'         => ['contract_no', 'subject', 'contract_status', 'start_date', 'end_date'],
        'campaigns'         => ['campaign_no', 'name', 'public_name', 'campaign_category', 'campaign_status'],
        'invoices'          => ['invoice_number', 'invoice_kind', 'invoice_status', 'grand_total', 'currency'],
        'cost_invoices'     => ['internal_number', 'invoice_number', 'seller_name', 'grand_total', 'currency'],
        'proforma_invoices' => ['proforma_number', 'proforma_status', 'grand_total', 'currency', 'issue_date'],
        'invoice_payments'  => ['payment_number', 'title', 'payment_direction', 'amount', 'currency', 'payment_date'],
        'orders'            => ['order_number', 'subject', 'order_status', 'grand_total', 'currency'],
        'purchase_orders'   => ['po_number', 'subject', 'po_status', 'grand_total', 'currency'],
    ],
    'module_assets' => require __DIR__ . '/bootstrap_module_assets.php',
    'canonical_module_aliases' => ['system_users' => 'users'],
    'password_default_tier_map' => ['system_users' => 'workspace'],
    'contact_org_pivot_map' => [
        'companies' => ['table' => $wsTier->relationTable('companies_contacts_records'), 'fk' => 'company_id'],
        'partners'  => ['table' => $wsTier->relationTable('partners_contacts_records'), 'fk' => 'partner_id'],
    ],
    'email_link_columns' => [
        'tickets'   => 'ticket_id',
        'contacts'  => 'contact_id',
        'companies' => 'company_id',
    ],
    'module_capabilities' => [
        'identity'              => ['system_users', 'users'],
        'module_catalog'        => ['system_modules', 'modules'],
        'field_definition'      => ['system_fields'],
        'profile_matrix'        => ['profiles', 'system_profiles'],
        'structure_hierarchy'   => ['structure', 'system_structure'],
        'access_control'        => ['access', 'system_access'],
        'picklist_dictionary'   => ['system_picklists', 'picklists'],
        'tags_catalog'          => ['system_tags', 'tags'],
        'calendar_events'       => ['calendar'],
        'contact_person'        => ['contacts'],
        'cards_view'            => ['users', 'system_users', 'contacts', 'cms_contacts'],
        'integration_connector' => ['integrations'],
        'checklist_definition'  => ['checklist'],
        'cron_scheduler'        => ['automation_cron', 'cron'],
        'filter_definition'     => ['system_filters', 'filters'],
        'account_lockout'              => ['account_lockouts'],
        'marketing_campaign'           => ['campaigns'],
        'unified_forms_ledger'         => ['forms', 'cms_forms'],
        'newsletter_event_ledger'      => ['cms_newsletter', 'forms', 'cms_forms'],
        'cms_newsletter_ledger'        => ['cms_newsletter', 'cms_forms'],
        'catalog_item_ref'      => ['sold_items'],
        'single_relation_ref'   => ['documents'],
        'activity_polymorphic'  => ['calendar', 'work_time', 'emails'],
        'polymorphic_prefill'   => ['calendar', 'work_time', 'documents', 'emails'],
        'duration_autocalc'     => ['work_time'],
        'email_thread'          => ['tickets', 'contacts', 'companies'],
        'bulk_map'              => ['companies', 'partners', 'contacts', 'warehouses', 'leads', 'logs_auth'],
        'bulk_trip'             => ['companies', 'partners', 'contacts', 'warehouses', 'leads'],
        'cms_page'                  => ['cms_pages', 'pages'],
        'menu_navigation'           => ['system_menu', 'menu'],
        // Other tiers' records are managed only in the module board; there are no generic record pages for them.
        'board_managed_cross_tier'  => ['system_menu', 'menu'],
        'slug_from_label'           => [
            'system_widgets', 'widgets',
            'system_relations_grid', 'relations_grid', 'system_picklists', 'picklists',
        ],
        'widget_key_from_title'     => ['layout_widgets', 'system_widgets_layout'],
        'exclusive_default_by_type'    => ['view_templates', 'system_view_templates'],
        'exclusive_default_global'     => ['system_languages'],
        'exclusive_cms_default'        => ['structure', 'system_structure'],
        'document_actions'             => [
            'quotes', 'orders', 'purchase_orders', 'proforma_invoices', 'invoices', 'cost_invoices',
        ],
        'line_items'                   => [
            'quotes', 'orders', 'purchase_orders', 'proforma_invoices', 'invoices', 'cost_invoices',
            'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
            'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in',
        ],
        'quantitative_line_items'      => [
            'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
            'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in',
        ],
        'related_activities'           => [
            'companies', 'partners', 'contacts', 'projects', 'project_stages',
            'project_tasks', 'tickets', 'contracts', 'products', 'services', 'documents',
        ],
        'audit_timeline'               => [
            'system_modules', 'system_picklists', 'system_tags', 'system_structure', 'structure',
        ],
    ],
];
