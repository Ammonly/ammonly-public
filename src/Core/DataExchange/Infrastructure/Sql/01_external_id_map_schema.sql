-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_external_id_map (Vendor-Neutral External ID Registry)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_external_id_map` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `source_system`  VARCHAR(64)      NOT NULL,
    `source_entity`  VARCHAR(96)      NOT NULL,
    `source_id`      VARCHAR(128)     NOT NULL,
    `target_tier`    VARCHAR(16)      NOT NULL DEFAULT 'crm',
    `target_module`  VARCHAR(96)      NOT NULL,
    `target_id`      BIGINT UNSIGNED  NOT NULL,
    `payload_hash`   CHAR(64)         NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ext_id_map_source` (`source_system`, `source_entity`, `source_id`, `target_tier`),
    KEY `idx_ext_id_map_target` (`target_tier`, `target_module`, `target_id`),
    KEY `idx_ext_id_map_access` (`special_access`, `source_system`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_external_id_map` LIKE `p_core_external_id_map`;
CREATE TABLE IF NOT EXISTS `c_core_external_id_map` LIKE `p_core_external_id_map`;
CREATE TABLE IF NOT EXISTS `s_core_external_id_map` LIKE `p_core_external_id_map`;
