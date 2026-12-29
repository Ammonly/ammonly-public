-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: t1_core_external_id_map (Vendor-Neutral External ID Registry)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_external_id_map` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `source_system`  VARCHAR(64)      NOT NULL,
    `source_entity`  VARCHAR(96)      NOT NULL,
    `source_id`      VARCHAR(128)     NOT NULL,
    `target_tier`    VARCHAR(16)      NOT NULL DEFAULT 'workspace',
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
CREATE TABLE IF NOT EXISTS `t2_core_external_id_map` LIKE `t1_core_external_id_map`;
CREATE TABLE IF NOT EXISTS `t3_core_external_id_map` LIKE `t1_core_external_id_map`;
