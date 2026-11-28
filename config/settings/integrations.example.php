<?php

declare(strict_types=1);

/**
 * Bootstrap external integration endpoints (Maps, Mail IMAP/SMTP, Updater).
 *
 * Copy or generate via `php bin/install` into `config/settings/integrations.php`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));

return [
    'maps' => [
        // Raster/vector map tile URL template; '' disables map tiles with zero outbound calls.
        'tile_url' => '',
        // Forward and reverse geocoding service base URL; '' disables geocoding safely.
        'geocoding_url' => '',
        // Ammonly Maps API base URL (env override: AMMONLY_MAP_API_URL).
        'api_url' => '',
        // Private API authentication key for Ammonly Maps (env override: AMMONLY_MAP_API_KEY).
        'api_key' => '',
    ],
    'mail' => [
        'server' => [
            // Default mail server hostname for initial mailbox provisioning.
            'host' => '',
            // Default IMAP port (standard 993 for implicit SSL/TLS).
            'imap_port' => 993,
            // Default IMAP transport security ('ssl', 'tls', or '').
            'imap_encryption' => 'ssl',
            // Default SMTP submission port (standard 465 for SSL/TLS or 587 for STARTTLS).
            'smtp_port' => 465,
            // Default SMTP transport security ('ssl', 'tls', or '').
            'smtp_encryption' => 'ssl',
        ],
        // Optional bootstrap password encrypted via AES-256-GCM during initial setup.
        'default_password' => '',
        // Optional list of initial mailbox definitions to provision during installation.
        'accounts' => [],
    ],
    'updater' => [
        // Optional Ed25519 public key override when keyring.json is not used (env: AMMONLY_UPDATE_PUBLIC_KEY).
        'public_key' => '',
    ],
];
