-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_tiers (Shared Canonical Multi-Tier Registry)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_tiers` (
    `id`                   TINYINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `code`                 VARCHAR(32)       NOT NULL,
    `name`                 VARCHAR(64)       NOT NULL,
    `prefix`               VARCHAR(8)        NOT NULL,
    `subdomain_prefix`     VARCHAR(32)       NOT NULL,
    `environment`          VARCHAR(32)       NOT NULL DEFAULT 'production',
    `topology_mode`        VARCHAR(24)       NOT NULL DEFAULT 'local',
    `pairing_status`       VARCHAR(24)       NOT NULL DEFAULT 'local_active',
    `residency_mode`       VARCHAR(24)       NOT NULL DEFAULT 'persistent'
        COMMENT 'control_plane, persistent, on_demand',
    `web_url`              VARCHAR(255)      NOT NULL DEFAULT '',
    `api_base_url`         VARCHAR(255)      NOT NULL DEFAULT '',
    `api_doc_url`          VARCHAR(255)      DEFAULT NULL,
    `node_uuid`            CHAR(36)          DEFAULT NULL,
    `node_fingerprint`     VARCHAR(128)      DEFAULT NULL,
    `node_public_key`      TEXT              DEFAULT NULL,
    `tls_cert_fingerprint` VARCHAR(128)      DEFAULT NULL,
    `paired_at`            DATETIME          DEFAULT NULL,
    `last_heartbeat_at`    DATETIME          DEFAULT NULL,
    `description`          TEXT              DEFAULT NULL,
    `sort_order`           SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `is_search_indexable`  TINYINT(1)        NOT NULL DEFAULT 0
        COMMENT '0=Block search indexing (noindex), 1=Allow search indexing',
    `is_active`            TINYINT(1)        NOT NULL DEFAULT 1,
    `special_access`       TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    `created_at`           DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `owner` INT(11) UNSIGNED DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_core_tiers_code` (`code`),
    KEY `idx_core_tiers_active_sort` (`special_access`, `is_active`, `sort_order`),
    KEY `idx_p_core_tiers_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `p_core_tiers` (
    `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`,
    `topology_mode`, `pairing_status`, `residency_mode`, `web_url`, `api_base_url`, `api_doc_url`,
    `description`, `sort_order`, `is_active`, `special_access`
) VALUES
(
    1, 'panel', 'Panel', 'p_', 'panel', 'production',
    'local', 'local_active', 'control_plane', '/panel', '/api/v1/panel', '/panel/api',
    'Global Panel Management Console: administration, identity, and topology',
    10, 1, 1
),
(
    2, 'helpdesk', 'Helpdesk', 'h_', 'helpdesk', 'production',
    'local', 'local_active', 'persistent', '/helpdesk', '/api/v1/helpdesk', '/helpdesk/api',
    'Customer Service & Helpdesk Portal: ticketing, communication, and support',
    20, 1, 1
),
(
    3, 'crm', 'CRM', 'c_', 'crm', 'production',
    'local', 'local_active', 'persistent', '/crm', '/api/v1/crm', '/crm/api',
    'End-User SaaS CRM Business Application: sales, operations, and inventory',
    30, 1, 1
),
(
    4, 'shop', 'Shop', 's_', 'shop', 'production',
    'local', 'local_active', 'persistent', '/shop', '/api/v1/shop', '/shop/api',
    'Public Storefront & E-Commerce Application: products, services, cart, and orders',
    40, 1, 1
);

CREATE TABLE IF NOT EXISTS `h_core_tiers` LIKE `p_core_tiers`;
CREATE TABLE IF NOT EXISTS `c_core_tiers` LIKE `p_core_tiers`;
CREATE TABLE IF NOT EXISTS `s_core_tiers` LIKE `p_core_tiers`;

INSERT IGNORE INTO `h_core_tiers` (
    `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`,
    `topology_mode`, `pairing_status`, `web_url`, `api_base_url`, `api_doc_url`,
    `description`, `sort_order`, `is_search_indexable`, `is_active`, `special_access`
) VALUES (
    2, 'helpdesk', 'Helpdesk', 'h_', 'helpdesk', 'production',
    'local', 'local_active', '/helpdesk', '/api/v1/helpdesk', '/helpdesk/api',
    'Customer Service & Helpdesk Portal: ticketing, communication, and support',
    20, 0, 1, 1
);

INSERT IGNORE INTO `c_core_tiers` (
    `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`,
    `topology_mode`, `pairing_status`, `web_url`, `api_base_url`, `api_doc_url`,
    `description`, `sort_order`, `is_search_indexable`, `is_active`, `special_access`
) VALUES (
    3, 'crm', 'CRM', 'c_', 'crm', 'production',
    'local', 'local_active', '/crm', '/api/v1/crm', '/crm/api',
    'End-User SaaS CRM Business Application: sales, operations, and inventory',
    30, 0, 1, 1
);

INSERT IGNORE INTO `s_core_tiers` (
    `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`,
    `topology_mode`, `pairing_status`, `web_url`, `api_base_url`, `api_doc_url`,
    `description`, `sort_order`, `is_search_indexable`, `is_active`, `special_access`
) VALUES (
    4, 'shop', 'Shop', 's_', 'shop', 'production',
    'local', 'local_active', '/shop', '/api/v1/shop', '/shop/api',
    'Public Storefront & E-Commerce Application: products, services, cart, and orders',
    40, 0, 1, 1
);

-- ============================================================================
-- Table Structure: p_core_api_key_records (3-Plane API Accounts & Identity Bindings)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_api_key_records` (
    `id`                   INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `name`                 VARCHAR(100)      NOT NULL,
    `api_plane`            VARCHAR(16)       NOT NULL DEFAULT 'user' COMMENT 'system, user, guest',
    `bound_user_id`        INT UNSIGNED      NULL DEFAULT NULL,
    `profile_id`           INT UNSIGNED      NULL DEFAULT NULL,
    `access_id`            INT UNSIGNED      NULL DEFAULT NULL,
    `ownership_mode`       VARCHAR(24)       NOT NULL DEFAULT 'user' COMMENT 'user, ephemeral_token',
    `key_prefix`           VARCHAR(32)       NOT NULL DEFAULT '',
    `key_hash`             VARCHAR(128)      NOT NULL DEFAULT '',
    `secret_hash`          VARCHAR(255)      NULL DEFAULT NULL,
    `mtls_fingerprint`     VARCHAR(128)      NULL DEFAULT NULL,
    `allowed_ips_json`     JSON              NULL DEFAULT NULL,
    `scopes`               VARCHAR(4096)     NOT NULL DEFAULT '[]' COMMENT 'JSON array of granted scopes',
    `rate_limit`           INT UNSIGNED      NOT NULL DEFAULT 120,
    `max_records_per_hour` INT UNSIGNED      NOT NULL DEFAULT 10000,
    `expires_at`           DATETIME(6)       NULL DEFAULT NULL,
    `last_used_at`         DATETIME(6)       NULL DEFAULT NULL,
    `is_system_account`    TINYINT(1)        NOT NULL DEFAULT 0,
    `is_active`            TINYINT(1)        NOT NULL DEFAULT 1,
    `description`          TEXT              NULL DEFAULT NULL,
    `special_access`       TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
    `tier_id`              TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '1=Panel, 2=Helpdesk, 3=CRM, 4=Shop',
    `created_by`           INT UNSIGNED      NULL DEFAULT NULL,
    `owner`                INT UNSIGNED      NULL DEFAULT NULL,
    `created_at`           DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`           DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_api_key_access_tier_plane` (`special_access`, `tier_id`, `api_plane`, `is_active`),
    KEY `idx_api_key_tier_active`       (`tier_id`, `is_active`),
    KEY `idx_api_key_prefix_active`     (`key_prefix`, `is_active`),
    KEY `idx_api_key_bound_user`        (`tier_id`, `bound_user_id`),
    KEY `idx_api_key_active_expires`    (`is_active`, `expires_at`),
    KEY `idx_api_key_created_by`        (`created_by`),
    KEY `idx_api_key_owner`             (`owner`),
    CONSTRAINT `fk_api_key_tier` FOREIGN KEY (`tier_id`)
        REFERENCES `p_core_tiers` (`id`),
    CONSTRAINT `fk_api_key_created_by` FOREIGN KEY (`created_by`)
        REFERENCES `p_mod_users_records` (`id`),
    CONSTRAINT `fk_api_key_owner` FOREIGN KEY (`owner`)
        REFERENCES `p_mod_users_records` (`id`),
    KEY `idx_p_core_api_key_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_api_key_records` LIKE `p_core_api_key_records`;
CREATE TABLE IF NOT EXISTS `c_core_api_key_records` LIKE `p_core_api_key_records`;
CREATE TABLE IF NOT EXISTS `s_core_api_key_records` LIKE `p_core_api_key_records`;
