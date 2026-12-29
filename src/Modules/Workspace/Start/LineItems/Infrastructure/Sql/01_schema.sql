-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_core_line_item_field_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL COMMENT 'Target module ID (e.g. Quotes)',
    `field_key`      VARCHAR(64)      NOT NULL COMMENT 'Column name in the inventory table',
    `label`          VARCHAR(128)     NOT NULL COMMENT 'Translation key or raw label',
    `uitype_id`      INT UNSIGNED     NOT NULL COMMENT 'Reference to UI Type',
    `is_mandatory`   TINYINT(1)       NOT NULL DEFAULT 0,
    `is_readonly`    TINYINT(1)       NOT NULL DEFAULT 0,
    `is_system`      TINYINT(1)       NOT NULL DEFAULT 0 COMMENT '1 = System reserved field (cannot delete)',
    `sort_order`     INT UNSIGNED     NOT NULL DEFAULT 10,
    `picklist_id`    INT UNSIGNED     NULL DEFAULT NULL COMMENT 'Reference to picklist if applicable',
    `input_pattern`  VARCHAR(512)     NULL DEFAULT NULL COMMENT 'Axis 1: Extended regex / <:fn:> pattern',
    `ui_widget`      VARCHAR(64)      NULL DEFAULT NULL COMMENT 'Axis 2: Visual UI/UX widget key',
    `validation_rules` JSON           NULL DEFAULT NULL COMMENT 'Declarative numeric/temporal field rules (#410)',
    `status`         VARCHAR(32)      NOT NULL DEFAULT 'active',
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL,
    `owner`          INT UNSIGNED     NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_inv_mod_field` (`module_id`, `field_key`),
    KEY `idx_inv_field_module` (`module_id`),
    KEY `idx_inv_field_uitype` (`uitype_id`),
    KEY `idx_inv_field_created_by` (`created_by`),
    KEY `idx_inv_field_owner` (`owner`),
    KEY `idx_t2_core_line_item_field_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_core_line_item_field_records` LIKE `t2_core_line_item_field_records`;

CREATE TABLE IF NOT EXISTS `t3_core_line_item_field_records` LIKE `t2_core_line_item_field_records`;
