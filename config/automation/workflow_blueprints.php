<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative 1-click workflow blueprints catalog (`#65 Workflows`).
 *
 * Runtime workflows live in `{prefix}mod_workflows_records`; these declarative definitions
 * back the 1-click Workflow Blueprint Wizard and pre-DB unit tests.
 *
 * @return array<string, array<string, mixed>>
 */
$catSync = 'Cross-Tier Synchronization';
$fmtSpec = 'AmmonlyWorkflowSpec';
$verSpec = '2.0';
$modTickets = 'tickets';
$trigCreate = 'after_create';
$trigUpdate = 'after_update';
$trigSave = 'after_save';
$freqAlways = 'always';
$out1 = 'output_1';
$in1 = 'input_1';
$typeRecEvent = 'trigger_record_event';
$dirBidirectional = 'bidirectional';
$resCrmWins = 'crm_wins';
$tierCrm = 'crm';
$tierHelpdesk = 'helpdesk';
$mkNode = static fn(string $id, string $type, string $label, array $pos, array $params = []): array => [
    'id' => $id, 'type' => $type, 'label' => $label, 'position' => $pos, 'parameters' => $params,
];

return [
    'bidirectional_crm_helpdesk_sync' => [
        'key'           => 'bidirectional_crm_helpdesk_sync',
        'title'         => 'Bidirectional CRM <-> Helpdesk Synchronization (Full Suite)',
        'category'      => $catSync,
        'icon'          => 'bi bi-arrow-left-right',
        'badge'         => 'Sync + SHA-256 Outbox',
        'description'   => 'Synchronizes Companies with SLA contracts, Service Tickets (with Contact -> '
            . 'Co-Owner conversion), and public Comments across CRM and Helpdesk.',
        'target_module' => $modTickets,
        'trigger_type'  => $trigCreate,
        'wizard_preset' => [
            'name'                  => 'Bidirectional CRM <-> Helpdesk Synchronization (Full Suite)',
            'source_tier'           => $tierCrm,
            'target_tier'           => $tierHelpdesk,
            'direction'             => $dirBidirectional,
            'conflict_resolution'   => $resCrmWins,
            'scripts'               => [
                'CompanyAndContractSyncScript',
                'TicketCrossTierSyncScript',
                'CommentCrossTierSyncScript',
            ],
            'watermark_mode'        => 'new_only',
            'trigger_type'          => $trigCreate,
            'execution_frequency'   => $freqAlways,
            'sync_interval_minutes' => 5,
        ],
    ],
    'bidirectional_crm_shop_sync' => [
        'key'           => 'bidirectional_crm_shop_sync',
        'title'         => 'CRM <-> Shop E-Commerce Catalog & Orders Synchronization',
        'category'      => $catSync,
        'icon'          => 'bi bi-shop',
        'badge'         => 'CRM <-> Shop Sync',
        'description'   => 'Synchronizes suppliers, categories, products, services, customers, and orders '
            . 'between CRM and Shop using declarative tier.module.field > tier.module.field mappings.',
        'target_module' => 'products',
        'trigger_type'  => $trigSave,
        'wizard_preset' => [
            'name'                  => 'CRM <-> Shop Cross-Tier Synchronization',
            'target_module'         => 'products',
            'source_tier'           => $tierCrm,
            'target_tier'           => 'shop',
            'direction'             => $dirBidirectional,
            'conflict_resolution'   => $resCrmWins,
            'scripts'               => ['ShopCatalogSyncScript', 'ShopCustomerAndOrderSyncScript'],
            'declarative_rules'     => [
                'crm.suppliers.name > shop.suppliers.name',
                'crm.categories.category_name > shop.categories.category_name',
                'crm.products.product_name > shop.products.product_name',
                'crm.products.sales_price > shop.products.sales_price_gross | @gross_from_tax_rate',
                'crm.services.service_name > shop.services.service_name',
                'shop.orders.order_number > crm.orders.order_number',
            ],
            'watermark_mode'        => 'all_historical',
            'trigger_type'          => $trigSave,
            'execution_frequency'   => $freqAlways,
            'sync_interval_minutes' => 5,
        ],
    ],
    'vip_sla_priority_switch_escalation' => [
        'key'           => 'vip_sla_priority_switch_escalation',
        'title'         => 'n8n Switch Router: Urgent SLA Escalation, Edit Fields & Round-Robin',
        'category'      => 'Helpdesk & SLA Automation',
        'icon'          => 'bi bi-signpost-split',
        'badge'         => 'Switch + Expressions',
        'description'   => 'Uses a multi-branch n8n Switch router on ticket priority, computes dynamic '
            . 'expressions ({{ $json.subject | upper }}), assigns Round-Robin agent, and alerts owner.',
        'target_module' => $modTickets,
        'trigger_type'  => $trigCreate,
        'spec'          => [
            'schema_version' => $verSpec,
            'format'         => $fmtSpec,
            'meta'           => [
                'name'                => 'n8n Switch Router: Urgent SLA Escalation & Round-Robin',
                'description'         => 'Multi-branch priority Switch with dynamic expression enrichment.',
                'target_module'       => $modTickets,
                'trigger_type'        => $trigCreate,
                'execution_frequency' => $freqAlways,
                'is_active'           => true,
            ],
            'settings' => [
                'execution_order' => 'v1_topological',
                'save_run_traces' => true,
                'transactional'   => true,
            ],
            'nodes' => [
                $mkNode('1', $typeRecEvent, 'Trigger: Ticket Created', [80, 180], [
                    'module' => $modTickets, 'trigger_type' => $trigCreate,
                ]),
                $mkNode('2', 'condition_switch', 'Switch: Priority Router', [360, 180], [
                    'field_key' => 'priority',
                    'cases' => ['urgent' => $out1, 'high' => $out1, 'low' => 'output_2'],
                    'fallback_output' => $out1,
                ]),
                $mkNode('3', 'action_edit_fields', 'Edit Fields (Set SLA Tag)', [660, 140], [
                    'fields' => [
                        'sla_status' => 'escalated',
                        'escalation_note' => 'VIP SLA Alert: {{ $json.subject | upper }}',
                    ],
                ]),
                $mkNode('4', 'action_assign_round_robin', 'Assign Round-Robin Agent', [960, 140], [
                    'strategy' => 'least_loaded', 'on_error' => 'continue',
                ]),
                $mkNode('5', 'action_send_notification', 'Notify Agent', [1240, 140], [
                    'title' => 'Urgent Ticket Escalated',
                    'message' => 'Ticket {{ $json.subject }} requires immediate SLA response.',
                ]),
            ],
            'connections' => [
                '1' => [$out1 => [['node' => '2', 'input' => $in1]]],
                '2' => [$out1 => [['node' => '3', 'input' => $in1]]],
                '3' => [$out1 => [['node' => '4', 'input' => $in1]]],
                '4' => [$out1 => [['node' => '5', 'input' => $in1]]],
            ],
        ],
    ],
    'email_to_ticket_pipeline' => [
        'key'           => 'email_to_ticket_pipeline',
        'title'         => 'Webmail Inbound E-mail -> Contact Lookup -> Ticket & Auto-Reply',
        'category'      => 'Webmail & Omnichannel',
        'icon'          => 'bi bi-envelope-check',
        'badge'         => 'Omnichannel DAG',
        'description'   => 'Filters incoming Helpdesk emails, resolves sender Contact/Company, checks '
            . 'existing ticket prefix, creates new ticket, and sends confirmation template.',
        'target_module' => 'emails',
        'trigger_type'  => $trigCreate,
        'spec'          => [
            'schema_version' => $verSpec,
            'format'         => $fmtSpec,
            'meta'           => [
                'name'                => 'Webmail Inbound E-mail to Helpdesk Ticket Pipeline',
                'description'         => 'Automated email-to-ticket conversion with prefix deduplication.',
                'target_module'       => 'emails',
                'trigger_type'        => $trigCreate,
                'execution_frequency' => $freqAlways,
                'is_active'           => true,
            ],
            'nodes' => [
                [
                    'id'         => '1',
                    'type'       => 'trigger_email',
                    'label'      => 'Inbound Email Received',
                    'position'   => [80, 180],
                    'parameters' => ['module' => 'emails', 'trigger_type' => $trigCreate],
                ],
                [
                    'id'         => '2',
                    'type'       => 'condition_filter_gate',
                    'label'      => 'Filter Gate: Inbound Only',
                    'position'   => [360, 180],
                    'parameters' => ['field_key' => 'direction', 'operator' => 'equals', 'value' => 'inbound'],
                ],
                [
                    'id'         => '3',
                    'type'       => 'action_lookup_contact',
                    'label'      => 'Lookup Contact & Company',
                    'position'   => [640, 180],
                    'parameters' => ['source_field' => 'from_email'],
                ],
                [
                    'id'         => '4',
                    'type'       => 'action_create_ticket',
                    'label'      => 'Create Helpdesk Ticket',
                    'position'   => [920, 180],
                    'parameters' => ['target_module' => $modTickets],
                ],
            ],
            'connections' => [
                '1' => [$out1 => [['node' => '2', 'input' => $in1]]],
                '2' => [$out1 => [['node' => '3', 'input' => $in1]]],
                '3' => [$out1 => [['node' => '4', 'input' => $in1]]],
            ],
        ],
    ],
    'pdf_generation_and_archive_pipeline' => [
        'key'           => 'pdf_generation_and_archive_pipeline',
        'title'         => 'Automated PDF Generation, SHA-256 Checksum & Document Archive',
        'category'      => 'Documents & Compliance',
        'icon'          => 'bi bi-file-earmark-pdf',
        'badge'         => 'PDF + Transform',
        'description'   => 'When a ticket or quote is closed, computes a payload SHA-256 signature, '
            . 'renders a PDF protocol, and archives it in the Documents repository.',
        'target_module' => $modTickets,
        'trigger_type'  => $trigUpdate,
        'spec'          => [
            'schema_version' => $verSpec,
            'format'         => $fmtSpec,
            'meta'           => [
                'name'                => 'Automated Closure PDF Protocol & Archive Pipeline',
                'description'         => 'Generates and archives PDF protocol upon ticket closure.',
                'target_module'       => $modTickets,
                'trigger_type'        => $trigUpdate,
                'execution_frequency' => 'once_per_record',
                'is_active'           => true,
            ],
            'nodes' => [
                [
                    'id'         => '1',
                    'type'       => $typeRecEvent,
                    'label'      => 'Trigger: Ticket Updated',
                    'position'   => [80, 180],
                    'parameters' => ['module' => $modTickets, 'trigger_type' => $trigUpdate],
                ],
                [
                    'id'         => '2',
                    'type'       => 'action_code_transform',
                    'label'      => 'Code Transform: SHA-256 & Meta',
                    'position'   => [380, 180],
                    'parameters' => [
                        'compute_checksum' => true,
                        'computed_fields'  => [
                            'archive_title' => 'Protocol: {{ $json.subject | default("Ticket") }}',
                        ],
                    ],
                ],
                [
                    'id'         => '3',
                    'type'       => 'action_generate_pdf',
                    'label'      => 'Generate PDF Document',
                    'position'   => [680, 180],
                    'parameters' => ['template_id' => 1, 'on_error' => 'continue'],
                ],
            ],
            'connections' => [
                '1' => [$out1 => [['node' => '2', 'input' => $in1]]],
                '2' => [$out1 => [['node' => '3', 'input' => $in1]]],
            ],
        ],
    ],
    'vip_companies_one_way_portal_publish' => [
        'key'           => 'vip_companies_one_way_portal_publish',
        'title'         => 'One-Way CRM -> Helpdesk VIP Contractor & SLA Publisher',
        'category'      => $catSync,
        'icon'          => 'bi bi-building-check',
        'badge'         => 'One-Way CRM -> HD',
        'description'   => 'Publishes contractor companies with active SLA contracts from CRM to '
            . 'Helpdesk portal without back-propagating portal edits to CRM.',
        'target_module' => 'companies',
        'trigger_type'  => $trigSave,
        'wizard_preset' => [
            'name'                  => 'One-Way CRM -> Helpdesk VIP Contractor Publisher',
            'target_module'         => 'companies',
            'source_tier'           => $tierCrm,
            'target_tier'           => $tierHelpdesk,
            'direction'             => 'crm_to_helpdesk',
            'conflict_resolution'   => $resCrmWins,
            'scripts'               => ['CompanyAndContractSyncScript'],
            'watermark_mode'        => 'all_historical',
            'trigger_type'          => $trigSave,
            'execution_frequency'   => $freqAlways,
            'sync_interval_minutes' => 10,
        ],
    ],
    'cms_form_to_crm_lead_pipeline' => [
        'key'           => 'cms_form_to_crm_lead_pipeline',
        'title'         => 'CMS Form Submission -> CRM Lead / Contact / Inquiry + Round-Robin',
        'category'      => 'CMS Forms & Lead Routing',
        'icon'          => 'bi bi-ui-checks-grid',
        'badge'         => 'CMS Form -> CRM',
        'description'   => 'Materializes incoming Forms (#145) records into deduplicated Contact, Company/Partner '
            . 'lead, Campaign M:M link, and Inquiry, then assigns owner via Round-Robin.',
        'target_module' => 'forms',
        'trigger_type'  => $trigCreate,
        'spec'          => [
            'schema_version' => $verSpec,
            'format'         => $fmtSpec,
            'meta'           => [
                'name'                => 'CMS Form Submission to CRM Lead & Round-Robin Pipeline',
                'description'         => 'Decoupled materialization of CMS form submissions into CRM entities.',
                'target_module'       => 'forms',
                'trigger_type'        => $trigCreate,
                'execution_frequency' => $freqAlways,
                'is_active'           => true,
            ],
            'nodes' => [
                $mkNode('1', $typeRecEvent, 'Trigger: Form Submission Created', [80, 180], [
                    'module' => 'forms', 'trigger_type' => $trigCreate,
                ]),
                $mkNode('2', 'action_materialize_form_submission', 'Materialize Lead / Contact / Inquiry', [380, 180], [
                    'target_mode' => 'auto',
                ]),
                $mkNode('3', 'assign_round_robin', 'Assign Owner (Round-Robin)', [680, 180], [
                    'module' => 'inquiries',
                ]),
            ],
            'connections' => [
                '1' => [$out1 => [['node' => '2', 'input' => $in1]]],
                '2' => [$out1 => [['node' => '3', 'input' => $in1]]],
            ],
        ],
    ],
    'cms_form_to_support_ticket_pipeline' => [
        'key'           => 'cms_form_to_support_ticket_pipeline',
        'title'         => 'CMS Support Form -> Service Ticket + SLA Clock + Helpdesk Sync',
        'category'      => 'CMS Forms & Lead Routing',
        'icon'          => 'bi bi-life-preserver',
        'badge'         => 'CMS Form -> Ticket',
        'description'   => 'Routes support form submissions into Service Tickets with category/priority, '
            . 'starts SLA clock, and auto-enqueues Helpdesk portal sync for eligible companies.',
        'target_module' => 'forms',
        'trigger_type'  => $trigCreate,
        'spec'          => [
            'schema_version' => $verSpec,
            'format'         => $fmtSpec,
            'meta'           => [
                'name'                => 'CMS Support Form to Service Ticket & SLA Pipeline',
                'description'         => 'Creates CRM/Helpdesk support tickets from declarative CMS forms.',
                'target_module'       => 'forms',
                'trigger_type'        => $trigCreate,
                'execution_frequency' => $freqAlways,
                'is_active'           => true,
            ],
            'nodes' => [
                $mkNode('1', $typeRecEvent, 'Trigger: Form Submission Created', [80, 180], [
                    'module' => 'forms', 'trigger_type' => $trigCreate,
                ]),
                $mkNode('2', 'condition_filter_gate', 'Filter Gate: Ticket Forms Only', [380, 180], [
                    'field_key' => 'form_type', 'operator' => 'equals', 'value' => 'ticket',
                ]),
                $mkNode('3', 'action_materialize_form_submission', 'Create Ticket & Helpdesk Outbox', [680, 180], [
                    'target_mode' => 'ticket',
                ]),
            ],
            'connections' => [
                '1' => [$out1 => [['node' => '2', 'input' => $in1]]],
                '2' => [$out1 => [['node' => '3', 'input' => $in1]]],
            ],
        ],
    ],
];
