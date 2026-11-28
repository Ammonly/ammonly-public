-- @license For full copyright and license information, please see the LICENSE.md file.
-- Shop & CMS URL Redirects (Joomla 6 com_redirect) and Content Version History (com_contenthistory)

CREATE TABLE IF NOT EXISTS `s_core_redirect_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `old_url` VARCHAR(255) NOT NULL,
    `new_url` VARCHAR(255) DEFAULT NULL,
    `status_code` SMALLINT NOT NULL DEFAULT 301,
    `hits` INT NOT NULL DEFAULT 0,
    `comment` VARCHAR(255) DEFAULT NULL,
    `special_access` TINYINT(1) NOT NULL DEFAULT 1,
    `owner` INT DEFAULT 1,
    `co_owners` VARCHAR(255) DEFAULT NULL,
    `created_by` INT DEFAULT 1,
    `updated_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `idx_redirect_old_url` (`old_url`),
    KEY `idx_redirect_access` (`special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_core_redirect_records` LIKE `s_core_redirect_records`;
CREATE TABLE IF NOT EXISTS `h_core_redirect_records` LIKE `s_core_redirect_records`;
CREATE TABLE IF NOT EXISTS `c_core_redirect_records` LIKE `s_core_redirect_records`;

CREATE TABLE IF NOT EXISTS `s_core_content_versions` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `entity_type` VARCHAR(64) NOT NULL,
    `entity_id` INT NOT NULL,
    `version_number` INT NOT NULL DEFAULT 1,
    `version_note` VARCHAR(255) DEFAULT NULL,
    `sha1_hash` VARCHAR(40) NOT NULL,
    `snapshot_json` LONGTEXT NOT NULL,
    `keep_forever` TINYINT(1) NOT NULL DEFAULT 0,
    `special_access` TINYINT(1) NOT NULL DEFAULT 1,
    `owner` INT DEFAULT 1,
    `co_owners` VARCHAR(255) DEFAULT NULL,
    `created_by` INT DEFAULT 1,
    `updated_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_ver_entity` (`entity_type`, `entity_id`, `version_number`),
    KEY `idx_ver_hash` (`entity_type`, `entity_id`, `sha1_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_core_content_versions` LIKE `s_core_content_versions`;
CREATE TABLE IF NOT EXISTS `h_core_content_versions` LIKE `s_core_content_versions`;
CREATE TABLE IF NOT EXISTS `c_core_content_versions` LIKE `s_core_content_versions`;
