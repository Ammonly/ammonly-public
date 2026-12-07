<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'reg_email_verify_cta'             => 'Confirm my e-mail address',
    'reg_email_verify_intro'           =>
        'Thank you for registering at {shop}. Please confirm that this e-mail address belongs to you. Until then, '
        . 'orders and support tickets linked to this address are not shown in the account.',
    'reg_email_verify_security_note'   =>
        'The link is valid for {hours} hours and works only while you are signed in to the new account. If you did '
        . 'not create this account, do not confirm it: use "Forgot password" in the store to take the account over, '
        . 'or ignore this message.',
    'reg_email_verify_subject'         => '[{shop}] Confirm your e-mail address',
    'verify_email_back_to_account'     => 'Back to my account',
    'verify_email_banner_body'         =>
        'We sent a confirmation link to {email}. Until you confirm it, orders placed as a guest and support tickets '
        . 'linked to this address are not shown here.',
    'verify_email_banner_title'        => 'Confirm your e-mail address',
    'verify_email_cta'                 => 'Confirm e-mail address',
    'verify_email_eyebrow'             => 'Account security',
    'verify_email_heading'             => 'E-mail address confirmation',
    'verify_email_login_cta'           => 'Sign in',
    'verify_email_resend_cta'          => 'Send the link again',
    'verify_email_state_confirm'       => 'Confirm that the e-mail address of this account belongs to you.',
    'verify_email_state_done'          => 'The e-mail address of this account is confirmed.',
    'verify_email_state_invalid'       =>
        'This confirmation link is invalid, has expired or was issued for a different account.',
    'verify_email_state_login_required' =>
        'Sign in to the account you registered and open the link again to finish the confirmation. If you did not '
        . 'register this account, reset its password to take it over.',
    'verify_email_state_resend_wait'   =>
        'A link was sent a moment ago. Check your inbox and try again in a few minutes.',
    'verify_email_state_resent'        => 'A new confirmation link has been sent to your e-mail address.',
    'verify_email_takeover_cta'        => 'I did not register this account',
    'published_at'                     => 'Published:',
    'shop_price_net_plus_vat'          => 'net + VAT',
];
