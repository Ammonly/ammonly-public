-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Universal Schema (Password Reset Tokens)
-- Centralized Single Table with Actor Tier Differentiation
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_user_password_resets_records` (
    `id`             INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`        INT(10) UNSIGNED NOT NULL,
    `actor_tier_id`  TINYINT(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=Platform, 2=Helpdesk, 3=User, 4=Shop',
    `user_type`      VARCHAR(32) NOT NULL DEFAULT 'administrator' COMMENT 'administrator, customer, user',
    `token_hash`     VARCHAR(64) NOT NULL COMMENT 'Cryptographic SHA-256 hash of token',
    `expires_at`     DATETIME(6) NOT NULL COMMENT 'Expiration timestamp (strict 15 min window)',
    `used_at`        DATETIME(6) DEFAULT NULL COMMENT 'Timestamp when consumed',
    `ip_address`     VARCHAR(45) NOT NULL,
    `user_agent`     VARCHAR(512) NOT NULL,
    `special_access` TINYINT(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=System, 1=Active, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `owner`          INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `co_owners`      LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_p_pw_reset_token_hash` (`token_hash`),
    KEY `idx_p_pw_reset_actor_tier` (`actor_tier_id`, `created_at` DESC),
    KEY `idx_p_pw_reset_user_expires` (`user_id`, `expires_at`),
    KEY `idx_p_pw_reset_type_user` (`user_type`, `user_id`),
    KEY `idx_p_pw_reset_created_by` (`created_by`),
    KEY `idx_p_pw_reset_owner` (`owner`),
    KEY `idx_p_pw_reset_status` (`special_access`),
    CONSTRAINT `fk_p_pw_reset_tier` FOREIGN KEY (`actor_tier_id`)
        REFERENCES `p_core_tiers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for Password Resets
CREATE TABLE IF NOT EXISTS `h_mod_user_password_resets_records` LIKE `p_mod_user_password_resets_records`;
CREATE TABLE IF NOT EXISTS `c_mod_user_password_resets_records` LIKE `p_mod_user_password_resets_records`;
CREATE TABLE IF NOT EXISTS `s_mod_user_password_resets_records` LIKE `p_mod_user_password_resets_records`;
