<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'vault_hydration_pending_title'   => 'Loading your secure workspace...',
    'vault_hydration_pending_desc'    =>
        'Your data is fetched on demand and cleared automatically after your session ends.',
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
];
