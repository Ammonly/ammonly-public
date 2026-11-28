<?php

declare(strict_types=1);

/**
 * Instance cryptographic master key, key rotation ring, and tier signing secrets.
 *
 * Copy or generate via `php bin/install` into `config/settings/security.php`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));

return [
    // 256-bit (64 hex chars) master secret used via HKDF-SHA256 for AES-256-GCM field encryption,
    // MFA tickets, audit HMAC chains, Gatekeeper links, RSVP, cart, and order tokens (env: APP_KEY).
    'app_key' => '',

    // Ordered list of retired 'app_key' values accepted during decryption for zero-downtime rotation
    // while new writes re-encrypt under 'app_key' (env override: comma-separated APP_PREVIOUS_KEYS).
    'previous_keys' => [],

    // Optional explicit HMAC-SHA256 inter-tier signing secrets keyed by tier ('panel', 'helpdesk',
    // 'crm', 'shop'). When empty, isolated subkeys are derived via HKDF-SHA256 (env: AMMONLY_TIER_KEY_*).
    'tier_keys' => [],
];
