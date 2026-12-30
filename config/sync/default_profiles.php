<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback catalog for `#1061 sync_profiles`
 * (`t1_mod_sync_profiles_records`, `t1_core_sync_profile_modules`, `t1_core_sync_profile_fields`).
 *
 * Primary source of truth at runtime is the Panel database `#1061` synchronization tables.
 *
 * @return array<string, mixed>
 */
$badges = require __DIR__ . '/default_profile_badges.php';

return [
    'uitype_category_badges'    => $badges['uitype_category_badges'],
    'uitype_name_badges'        => $badges['uitype_name_badges'],
    'uitype_id_fallback_badges' => $badges['uitype_id_fallback_badges'],
    'synchronized_lifecycle_modules' => [
        'companies', 'contacts', 'tickets', 'comments', 'documents',
        'work_time', 'emails', 'sold_items', 'knowledge_base', 'inquiries', 'carts', 'newsletter', 'reviews', 'forms',
    ],
    'audit_tab_modules' => [
        'tickets', 'companies', 'contacts', 'contracts',
        'sold_items', 'knowledge_base', 'inquiries', 'carts', 'reviews',
    ],
    'profiles' => [
        2 => [
            'id'                    => 2,
            'name'                  => 'Default Synchronization Workspace <-> CMS',
            'source_tier'           => 'workspace',
            'target_tier'           => 'cms',
            'direction'             => 'bidirectional',
            'conflict_resolution'   => 'workspace_wins',
            'special_access'        => 1,
            'sync_interval_minutes' => 15,
            'modules'               => [
                'products' => [
                    'source_module'   => 'products',
                    'target_module'   => 'cms_products',
                    'direction'       => 'workspace_to_cms',
                    'copy_fields'     => [
                        'product_name', 'sku', 'sales_price', 'barcode', 'unit', 'is_for_sale',
                        'supplier_id', 'sales_start_date', 'sales_end_date', 'short_description', 'full_description',
                    ],
                    'filter_criteria' => ['default_unit' => 'pcs', 'oversize_weight_kg' => 25.0],
                    'metadata'        => ['default_unit' => 'pcs', 'oversize_weight_kg' => 25.0],
                    'picklist_maps'   => [],
                ],
                'services' => [
                    'source_module'   => 'services',
                    'target_module'   => 'cms_services',
                    'direction'       => 'workspace_to_cms',
                    'copy_fields'     => [
                        'service_name', 'sku', 'sales_price', 'unit', 'is_for_sale',
                        'supplier_id', 'sales_start_date', 'sales_end_date', 'short_description', 'full_description',
                    ],
                    'filter_criteria' => ['default_unit' => 'h'],
                    'metadata'        => ['default_unit' => 'h'],
                    'picklist_maps'   => [],
                ],
                'orders' => [
                    'source_module' => 'orders',
                    'target_module' => 'cms_orders',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'order_number', 'order_status', 'subtotal', 'tax_total', 'grand_total', 'currency',
                    ],
                    'metadata' => [
                        'valid_target_statuses'       => [
                            'new', 'confirmed', 'paid', 'processing', 'shipped', 'delivered', 'cancelled',
                        ],
                        'preserve_target_when_source' => ['created' => ['confirmed', 'paid', 'cancelled']],
                        'paid_payment_workspace_status' => 'in_progress',
                        'default_workspace_status'      => 'created',
                        'default_cms_status'            => 'new',
                        'deleted_cms_status'            => 'cancelled',
                    ],
                    'picklist_maps' => [
                        'order_status' => [
                            'source_to_target' => [
                                'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'delivered' => 'delivered',
                                'completed' => 'delivered', 'shipped' => 'shipped', 'sent' => 'shipped',
                                'in_progress' => 'processing', 'processing' => 'processing', 'paid' => 'paid',
                                'confirmed' => 'confirmed', 'created' => 'new',
                            ],
                            'target_to_source' => [
                                'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'delivered' => 'delivered',
                                'shipped' => 'shipped', 'processing' => 'in_progress', 'paid' => 'in_progress',
                                'confirmed' => 'in_progress', 'new' => 'created',
                            ],
                        ],
                    ],
                ],
                'inquiries' => [
                    'source_module' => 'inquiries',
                    'target_module' => 'cms_inquiries',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'inquiry_number', 'subject', 'inquiry_status', 'question_body',
                        'public_answer', 'is_public_faq', 'requester_email',
                    ],
                    'metadata' => [
                        'default_source'           => 'shop_pdp',
                        'default_priority'         => 'medium',
                        'default_workspace_status' => 'new',
                        'default_cms_status'       => 'open',
                        'customer_reopen_from' => ['waiting_customer', 'answered'],
                        'customer_reopen_to'   => 'in_progress',
                    ],
                    'picklist_maps' => [
                        'inquiry_status' => [
                            'source_to_target' => [
                                'closed' => 'closed', 'converted' => 'closed', 'answered' => 'answered',
                                'waiting_customer' => 'answered', 'new' => 'open', 'in_progress' => 'open',
                            ],
                            'target_to_source' => [
                                'closed' => 'closed', 'answered' => 'answered', 'open' => 'new',
                            ],
                        ],
                    ],
                ],
                'carts' => [
                    'source_module' => 'carts',
                    'target_module' => 'cms_cart',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'cart_number', 'cart_status', 'currency', 'subtotal',
                        'discount_total', 'tax_total', 'grand_total',
                    ],
                    'picklist_maps' => [],
                ],
                'cms_complaints' => [
                    'source_module' => 'tickets',
                    'target_module' => 'cms_complaints',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => ['ticket_no', 'subject', 'ticket_status', 'resolution_comment', 'description'],
                    'metadata'      => ['default_complaint_status' => 'in_verification'],
                    'picklist_maps' => [
                        'ticket_status' => [
                            'source_to_target' => [
                                'new' => 'new', 'resolved' => 'accepted', 'accepted' => 'accepted',
                                'rejected' => 'rejected', 'cancelled' => 'rejected', 'closed' => 'closed',
                                'verification' => 'in_verification', 'in_progress' => 'in_verification',
                            ],
                            'target_to_source' => [
                                'new' => 'verification', 'in_verification' => 'verification',
                                'accepted' => 'resolved', 'rejected' => 'rejected', 'closed' => 'closed',
                            ],
                        ],
                    ],
                ],
                'cms_tickets' => [
                    'source_module' => 'tickets',
                    'target_module' => 'cms_tickets',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'ticket_no', 'subject', 'description', 'ticket_type', 'ticket_status',
                        'priority', 'category', 'sla_status', 'resolution_code', 'resolution_comment',
                    ],
                    'metadata' => [
                        'default_ticket_status' => 'verification',
                        'default_priority'      => 'p3_medium',
                        'default_channel'       => 'portal',
                    ],
                    'picklist_maps' => [],
                ],
                'cms_invoices' => [
                    'source_module' => 'invoices',
                    'target_module' => 'cms_invoices',
                    'direction'     => 'workspace_to_cms',
                    'copy_fields'   => [
                        'invoice_number', 'invoice_kind', 'invoice_status', 'issue_date',
                        'payment_due_date', 'payment_status', 'currency', 'subtotal',
                        'tax_total', 'grand_total', 'ksef_number',
                    ],
                    'picklist_maps' => [],
                ],
                'newsletter' => [
                    'source_module' => 'forms',
                    'target_module' => 'cms_forms',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'event_uuid', 'form_key', 'form_type', 'campaign_public_name', 'email', 'first_name',
                        'last_name', 'submission_status', 'requested_action', 'source', 'language_code',
                        'consent_version', 'occurred_at', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'reviews' => [
                    'source_module' => 'reviews',
                    'target_module' => 'cms_reviews',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'review_number', 'title', 'review_status', 'rating', 'author_name',
                        'content', 'pros', 'cons', 'seller_reply', 'seller_reply_at', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'forms' => [
                    'source_module' => 'cms_forms',
                    'target_module' => 'forms',
                    'direction'     => 'cms_to_workspace',
                    'copy_fields'   => [
                        'event_uuid', 'form_key', 'form_type', 'campaign_public_name', 'company_name',
                        'first_name', 'last_name', 'email', 'phone', 'submission_status', 'requested_action',
                        'occurred_at', 'ip_address', 'user_agent', 'source', 'source_url', 'language_code',
                        'consent_version', 'consents_json', 'payload_json', 'context_json', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
            ],
        ],
    ],
    'script_manifests' => require __DIR__ . '/script_manifests.php',
];
