-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_language_associations (Cross-Language Entity Association Registry)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_language_associations` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `context`         VARCHAR(64)     NOT NULL COMMENT 'Context: menu_items, shop_pages, shop_categories',
    `entity_id`       INT UNSIGNED    NOT NULL COMMENT 'Record ID in the target module table',
    `language_code`   VARCHAR(12)     NOT NULL COMMENT 'Language code (e.g. pl, en, de)',
    `association_key` VARCHAR(64)     NOT NULL COMMENT 'Shared translation group key across languages',
    `created_at`      DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`      DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_assoc_context_entity` (`context`, `entity_id`),
    UNIQUE KEY `uk_assoc_key_lang` (`context`, `association_key`, `language_code`),
    KEY `idx_assoc_key` (`context`, `association_key`),
    KEY `idx_assoc_lang` (`language_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_language_associations` LIKE `p_core_language_associations`;
CREATE TABLE IF NOT EXISTS `c_core_language_associations` LIKE `p_core_language_associations`;
CREATE TABLE IF NOT EXISTS `s_core_language_associations` LIKE `p_core_language_associations`;
