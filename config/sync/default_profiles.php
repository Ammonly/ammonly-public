<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback catalog for `#1061 sync_profiles`
 * (`p_mod_sync_profiles_records`, `p_core_sync_profile_modules`, `p_core_sync_profile_fields`).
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
        1 => [
            'id'                    => 1,
            'name'                  => 'Default Synchronization CRM <-> Helpdesk',
            'source_tier'           => 'crm',
            'target_tier'           => 'helpdesk',
            'direction'             => 'bidirectional',
            'conflict_resolution'   => 'crm_wins',
            'is_active'             => true,
            'sync_interval_minutes' => 15,
            'modules'               => [
                'companies' => [
                    'source_module' => 'companies',
                    'target_module' => 'companies',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'name', 'short_name', 'tax_identifier', 'registration_number', 'industry',
                        'company_type', 'company_size', 'email', 'phone', 'website', 'status', 'tier',
                        'annual_revenue', 'employees_count', 'address_street', 'address_building_no',
                        'address_apartment_no', 'address_postal_code', 'address_city', 'address_state',
                        'address_country', 'description', 'avatar_url', 'color', 'is_helpdesk_enabled',
                        'helpdesk_client_status', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'contacts' => [
                    'source_module' => 'contacts',
                    'target_module' => 'contacts',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'first_name', 'last_name', 'full_name', 'c_cn', 'job_title', 'department',
                        'decision_role', 'status', 'email', 'secondary_email', 'phone', 'mobile_phone',
                        'linkedin_url', 'preferred_contact_method', 'address_street', 'address_building_no',
                        'address_apartment_no', 'address_city', 'address_postal_code', 'address_country',
                        'notes', 'avatar_url', 'color', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'contracts' => [
                    'source_module' => 'contracts',
                    'target_module' => 'contracts',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'contract_no', 'contract_number', 'contract_name', 'subject', 'contract_type',
                        'contract_status', 'status', 'start_date', 'end_date', 'signed_date',
                        'billing_frequency', 'billing_cycle', 'contract_value_net', 'total_value',
                        'currency', 'sla_level', 'support_hours', 'holiday_calendar_code',
                        'response_time_p1', 'resolution_time_p1', 'response_time_std',
                        'resolution_time_std', 'response_time_hours', 'included_hours',
                        'included_hours_monthly', 'auto_renewal', 'auto_renew', 'scope_of_work',
                        'exclusions', 'description', 'is_active', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'sold_items' => [
                    'source_module' => 'sold_items',
                    'target_module' => 'sold_items',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'sold_item_no', 'sold_item_name', 'item_type', 'status', 'identifier', 'quantity',
                        'sold_date', 'expiry_date', 'short_description', 'full_description',
                        'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'tickets' => [
                    'source_module' => 'tickets',
                    'target_module' => 'tickets',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'ticket_no', 'ticket_number', 'subject', 'description', 'ticket_type',
                        'ticket_status', 'priority', 'urgency', 'impact', 'category', 'channel',
                        'sla_status', 'sla_deadline', 'first_response_due', 'first_response_at',
                        'resolution_due', 'resolved_at', 'closed_at', 'satisfaction_rating', 'csat_rating',
                        'resolution_notes', 'resolution_comment', 'is_sync_enabled', 'is_active',
                        'special_access',
                    ],
                    'picklist_maps' => [
                        'ticket_status' => [
                            'source_to_target' => [
                                'new' => 'open', 'in_progress' => 'in_progress', 'resolved' => 'closed',
                            ],
                            'target_to_source' => [
                                'open' => 'new', 'in_progress' => 'in_progress', 'closed' => 'resolved',
                            ],
                        ],
                        'priority' => [
                            'source_to_target' => [
                                'low' => 'low', 'medium' => 'normal', 'high' => 'urgent',
                            ],
                            'target_to_source' => [
                                'low' => 'low', 'normal' => 'medium', 'urgent' => 'high',
                            ],
                        ],
                    ],
                ],
                'comments' => [
                    'source_module' => 'comments',
                    'target_module' => 'comments',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'content', 'body', 'comment_text', 'target_module', 'is_internal',
                        'author_name', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'documents' => [
                    'source_module' => 'documents',
                    'target_module' => 'documents',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'document_name', 'document_type', 'document_status', 'description',
                        'current_version', 'expiry_date', 'is_active', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'work_time' => [
                    'source_module' => 'work_time',
                    'target_module' => 'work_time',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'work_time_no', 'subject', 'work_type', 'work_status', 'work_date',
                        'start_time', 'end_time', 'duration_minutes', 'billable_hours', 'description',
                    ],
                    'picklist_maps' => [],
                ],
                'emails' => [
                    'source_module' => 'emails',
                    'target_module' => 'emails',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'subject', 'from_name', 'from_email', 'to_email', 'body_html',
                        'body_text', 'direction', 'email_status', 'received_at', 'sent_at',
                    ],
                    'picklist_maps' => [],
                ],
                'knowledge_base' => [
                    'source_module' => 'knowledge_base',
                    'target_module' => 'knowledge_base',
                    'direction'     => 'crm_to_helpdesk',
                    'copy_fields'   => [
                        'article_no', 'title', 'category', 'article_status', 'visibility_scope',
                        'language_code', 'summary', 'symptom_description', 'solution_content',
                        'published_at', 'is_sync_enabled', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
            ],
        ],
        2 => [
            'id'                    => 2,
            'name'                  => 'Default Synchronization CRM <-> Store',
            'source_tier'           => 'crm',
            'target_tier'           => 'shop',
            'direction'             => 'bidirectional',
            'conflict_resolution'   => 'crm_wins',
            'is_active'             => true,
            'sync_interval_minutes' => 15,
            'modules'               => [
                'products' => [
                    'source_module'   => 'products',
                    'target_module'   => 'shop_products',
                    'direction'       => 'crm_to_shop',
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
                    'target_module'   => 'shop_services',
                    'direction'       => 'crm_to_shop',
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
                    'target_module' => 'shop_orders',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'order_number', 'order_status', 'subtotal', 'tax_total', 'grand_total', 'currency',
                    ],
                    'metadata' => [
                        'valid_target_statuses'       => [
                            'new', 'confirmed', 'paid', 'processing', 'shipped', 'delivered', 'cancelled',
                        ],
                        'preserve_target_when_source' => ['created' => ['confirmed', 'paid', 'cancelled']],
                        'paid_payment_crm_status'     => 'in_progress',
                        'default_crm_status'          => 'created',
                        'default_shop_status'         => 'new',
                        'deleted_shop_status'         => 'cancelled',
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
                    'target_module' => 'shop_inquiries',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'inquiry_number', 'subject', 'inquiry_status', 'question_body',
                        'public_answer', 'is_public_faq', 'requester_email',
                    ],
                    'metadata' => [
                        'default_source'          => 'shop_pdp',
                        'default_priority'        => 'medium',
                        'default_crm_status'      => 'new',
                        'default_shop_status'     => 'open',
                        'customer_reopen_from'    => ['waiting_customer', 'answered'],
                        'customer_reopen_to'      => 'in_progress',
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
                    'target_module' => 'shop_carts',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'cart_number', 'cart_status', 'currency', 'subtotal',
                        'discount_total', 'tax_total', 'grand_total',
                    ],
                    'picklist_maps' => [],
                ],
                'shop_complaints' => [
                    'source_module' => 'tickets',
                    'target_module' => 'shop_complaints',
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
                'shop_tickets' => [
                    'source_module' => 'tickets',
                    'target_module' => 'shop_tickets',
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
                'shop_invoices' => [
                    'source_module' => 'invoices',
                    'target_module' => 'shop_invoices',
                    'direction'     => 'crm_to_shop',
                    'copy_fields'   => [
                        'invoice_number', 'invoice_kind', 'invoice_status', 'issue_date',
                        'payment_due_date', 'payment_status', 'currency', 'subtotal',
                        'tax_total', 'grand_total', 'ksef_number',
                    ],
                    'picklist_maps' => [],
                ],
                'newsletter' => [
                    'source_module' => 'forms',
                    'target_module' => 'shop_forms',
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
                    'target_module' => 'shop_reviews',
                    'direction'     => 'bidirectional',
                    'copy_fields'   => [
                        'review_number', 'title', 'review_status', 'rating', 'author_name',
                        'content', 'pros', 'cons', 'seller_reply', 'seller_reply_at', 'special_access',
                    ],
                    'picklist_maps' => [],
                ],
                'forms' => [
                    'source_module' => 'shop_forms',
                    'target_module' => 'forms',
                    'direction'     => 'shop_to_crm',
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
