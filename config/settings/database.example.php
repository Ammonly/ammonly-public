<?php

declare(strict_types=1);

/**
 * Database connection settings and optional per-tier SQL accounts.
 *
 * Copy or generate via `php bin/install` into `config/settings/database.php`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));

return [
    'db' => [
        // MariaDB/MySQL server hostname or IP address (env override: DB_HOST).
        'host' => 'localhost',
        // MariaDB/MySQL TCP port number (env override: DB_PORT).
        'port' => 3306,
        // Unified single-database schema name shared across tiers (env override: DB_NAME).
        'dbname' => 'ammonly_dev',
        // Primary SQL username for the active tier on this node (env override: DB_USER).
        'username' => 'root',
        // Password for the primary SQL username (env override: DB_PASS).
        'password' => '',
        // Connection character set; must remain 'utf8mb4' (collation: utf8mb4_unicode_ci).
        'charset' => 'utf8mb4',
        // Default table prefix for this instance ('p_', 'h_', 'c_', or 's_'; env: TABLE_PREFIX).
        'table_prefix' => 'p_',
        // Optional per-tier least-privilege SQL accounts ('panel', 'helpdesk', 'crm', 'shop')
        // used when multiple tiers share one installation directory on a single server.
        'tiers' => [],
    ],
];
