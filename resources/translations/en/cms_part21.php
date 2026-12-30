<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'vault_hydration_pending_title'   => 'Loading your secure workspace...',
    'vault_hydration_pending_desc'    =>
        'Your data is fetched on demand and cleared automatically after your session ends. '
        . 'Synchronization may take 1–3 minutes.',
    'vault_hydration_denied_title'    => 'Temporary access unavailable',
    'vault_hydration_denied_desc'     =>
        'This on-demand request could not be completed or reached the temporary rate limit. Please retry.',
    'vault_shared_resource_title'     => 'Secure Shared Document',
    'vault_password_unlock_title'     => 'Protected Shared Resource',
    'vault_password_unlock_desc'      =>
        'Enter the access password provided with your link to load this document on demand.',
    'vault_password_invalid'          => 'Invalid access password.',
    'vault_password_label'            => 'Access password',
    'vault_unlock_button'             => 'Unlock resource',
    'vault_submission_received_title' => 'Confirmation recorded',
    'vault_submission_received_desc'  =>
        'Your response has been queued securely and temporary data has been cleared.',
    'vault_download_file'             => 'Download file',
    'vault_signer_name'               => 'Full name of signatory',
    'vault_accept_quote'              => 'Accept & sign quote',
    'vault_reject_quote'              => 'Decline quote',
    'vault_submitter_name'            => 'Your name',
    'vault_form_response'             => 'Response',
    'vault_submit_form'               => 'Submit form',
    'vault_grant_locked'              =>
        'Access to this link has been temporarily locked after too many failed password attempts.',
    'vault_grant_unavailable'         =>
        'This shared link is invalid, expired, or has already been completed.',
    'vault_newsletter_confirm_desc'   => 'Confirm your newsletter subscription for:',
    'vault_newsletter_confirm_btn'    => 'Confirm subscription',
    'vault_newsletter_manage_desc'    => 'Manage active newsletter subscriptions for:',
    'vault_newsletter_save_prefs'     => 'Save selected',
    'vault_newsletter_unsub_all'      => 'Unsubscribe from all',
    'vault_inquiry_reply_label'       => 'Your reply',
    'vault_inquiry_reply_btn'         => 'Send reply',
    'account_access_denied_title'     => 'Access Restricted',
    'account_access_denied_desc'      =>
        'Your current customer profile does not have permission to view this section.',
    'account_invoices_nav'            => 'Invoices',
    'account_invoices_title'          => 'Invoices & Tax Documents',
    'account_invoices_subtitle'       =>
        'Download VAT invoices and KSeF structured e-invoice documents issued for your orders.',
    'account_invoices_empty_title'    => 'No invoices issued yet',
    'account_invoices_empty_desc'     =>
        'VAT invoices appear here automatically once an order is invoiced.',
    'account_invoice_no_col'          => 'Invoice No.',
    'account_invoice_date_col'        => 'Issue Date',
    'account_no_orders_title'         => 'No orders placed yet',
    'portal_appt_subject_placeholder' => 'Onboarding / Technical Audit',
    'b2b_matrix_hint'                 =>
        'Enter quantities across multiple SKUs and add selected rows in one click.',
    'b2b_bulk_add_btn'                => 'Add Entered Quantities to Cart',
    'search_box_placeholder'          => 'Search products, SKU, articles...',
    'attr_shipyard_package'           => 'Shipyard Equipment Package',
    'tickets_mobile_filters_btn'      => 'Filter tickets',
    'privacy_auth_status_success'     => 'Success',
    'privacy_auth_status_failed'      => 'Failed',
    'privacy_auth_reason_0'           => 'IP address blocked',
    'privacy_auth_reason_1'           => 'Invalid login or user not found',
    'privacy_auth_reason_2'           => 'Invalid password',
    'privacy_auth_reason_3'           => 'Invalid MFA code',
    'privacy_auth_reason_4'           => 'Account locked (failed attempts)',
    'privacy_auth_reason_5'           => 'SSO authentication denied',
    'privacy_auth_reason_6'           => 'MFA enrollment required',
    'privacy_auth_reason_9'           => 'Logged in successfully',
    'privacy_auth_reason_10'          => 'Registered & logged in',
    'privacy_auth_reason_11'          => 'Logged out',
    'privacy_auth_reason_12'          => 'Session expired',
    'b2b_load_approved_cart_btn'      => 'Load Approved Cart',
    'order_cancel_or_return_email_only' =>
        'To cancel a placed order or submit a contract withdrawal, please contact us by e-mail',
    'ticket_cat_software'             => 'Software',
];
