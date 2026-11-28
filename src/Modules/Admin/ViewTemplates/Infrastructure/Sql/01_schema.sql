-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/ViewTemplates - Empty CRUD Table Schema (Module 1080)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_view_template_records` (
    `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `code`                    VARCHAR(64)  NOT NULL,
    `name`                    VARCHAR(128) NOT NULL,
    `package_code`            VARCHAR(64)  NOT NULL DEFAULT 'custom',
    `version`                 VARCHAR(32)  NOT NULL DEFAULT '1.0.0',
    `view_type`               VARCHAR(32)  NOT NULL DEFAULT 'list'
        COMMENT 'tier_shell, storefront_theme, list, detail, form, tree, dashboard, single_article, shop_*',
    `target_scope`            VARCHAR(64)  NOT NULL DEFAULT 'universal',
    `layout_mode`             VARCHAR(32)  NOT NULL DEFAULT 'full_width'
        COMMENT 'full_width, two_columns_8_4, sidebar_left, three_columns, centered_narrow, distraction_free',
    `header_variant`          VARCHAR(32)  NOT NULL DEFAULT 'standard'
        COMMENT 'standard, sticky, minimal_checkout, editorial_split, floating_pill',
    `container_width`         VARCHAR(32)  NOT NULL DEFAULT 'container-xl'
        COMMENT 'container-xl, container-fluid, container-lg',
    `sticky_header`           TINYINT(1)   NOT NULL DEFAULT 1
        COMMENT 'Joomla 6 stickyHeader option (1=sticky, 0=static)',
    `fluid_container`         TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT 'Joomla 6 fluidContainer option (1=fluid, 0=boxed)',
    `color_primary`           VARCHAR(32)  NULL DEFAULT NULL,
    `color_accent`            VARCHAR(32)  NULL DEFAULT NULL,
    `color_header_bg`         VARCHAR(32)  NULL DEFAULT NULL,
    `color_body_bg`           VARCHAR(32)  NULL DEFAULT NULL,
    `font_family`             VARCHAR(64)  NULL DEFAULT NULL,
    `logo_url`                VARCHAR(255) NULL DEFAULT NULL,
    `twig_template`           VARCHAR(128) NULL DEFAULT NULL
        COMMENT 'Main physical Twig template path (index.php equivalent)',
    `login_twig_template`     VARCHAR(128) NULL DEFAULT NULL
        COMMENT 'Optional dedicated guest login shell Twig path (falls back to twig_template)',
    `component_twig_template` VARCHAR(128) NULL DEFAULT NULL
        COMMENT 'Optional popup/modal/print chromeless shell Twig path (component.php equivalent)',
    `error_twig_template`     VARCHAR(128) NULL DEFAULT NULL
        COMMENT 'Optional error shell Twig path (error.php equivalent)',
    `style_config_json`       LONGTEXT     NULL DEFAULT NULL
        COMMENT 'Style preset configuration JSON (theme_mode, container_size, show_breadcrumbs, columns)',
    `params_schema_json`      LONGTEXT     NULL DEFAULT NULL
        COMMENT 'Declarative parameter field schema imported from Joomla 6 templateDetails.xml',
    `widgets_enabled`         TINYINT(1)   NOT NULL DEFAULT 1,
    `wysiwyg_html`            LONGTEXT     NULL DEFAULT NULL,
    `layout_json`             LONGTEXT     NULL DEFAULT NULL,
    `css_classes`             VARCHAR(255) NULL DEFAULT NULL,
    `description`             TEXT         NULL DEFAULT NULL,
    `is_default`              TINYINT(1)   NOT NULL DEFAULT 0,
    `is_active`               TINYINT(1)   NOT NULL DEFAULT 1,
    `status`                  VARCHAR(32)  NOT NULL DEFAULT 'active',
    `special_access`          TINYINT UNSIGNED NOT NULL DEFAULT 1
        COMMENT '0=System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`              DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`              DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`              INT UNSIGNED NOT NULL DEFAULT 1,
    `owner`                   INT UNSIGNED NOT NULL DEFAULT 1,
    `co_owners`               LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`co_owners`)),
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_view_tpl_code` (`code`),
    KEY `idx_view_tpl_package` (`package_code`, `is_active`),
    KEY `idx_view_tpl_type` (`view_type`, `is_active`),
    KEY `idx_view_tpl_status` (`special_access`, `status`),
    KEY `idx_p_core_view_template_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_view_template_records` LIKE `p_core_view_template_records`;
CREATE TABLE IF NOT EXISTS `c_core_view_template_records` LIKE `p_core_view_template_records`;
CREATE TABLE IF NOT EXISTS `s_core_view_template_records` LIKE `p_core_view_template_records`;
