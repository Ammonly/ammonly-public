-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Map - Schema (Part 1)
-- Description: Persistent caching tables for geocoding and IP geolocation
-- ============================================================================

-- Table: c_core_geocode_cache
CREATE TABLE IF NOT EXISTS `c_core_geocode_cache` (
    `query_hash` VARCHAR(64) NOT NULL PRIMARY KEY COMMENT 'SHA-256 or MD5 hash of normalized query',
    `query_text` VARCHAR(255) NOT NULL COMMENT 'Normalized address search query string',
    `latitude` DECIMAL(10, 7) NOT NULL COMMENT 'Geographical latitude (WGS-84)',
    `longitude` DECIMAL(10, 7) NOT NULL COMMENT 'Geographical longitude (WGS-84)',
    `display_name` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Resolved full address or display name',
    `raw_payload` JSON NULL DEFAULT NULL COMMENT 'Detailed Nominatim address components JSON',
    `hits` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Number of cache hits for frequency analysis',
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) COMMENT 'Creation timestamp',
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) COMMENT 'Last hit',
    INDEX `idx_geocode_cache_hits` (`hits`),
    INDEX `idx_geocode_cache_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_core_ip_geo_cache
CREATE TABLE IF NOT EXISTS `c_core_ip_geo_cache` (
    `ip_address`   VARCHAR(45) NOT NULL PRIMARY KEY COMMENT 'IPv4 or IPv6 address string',
    `country_code` VARCHAR(8) NULL DEFAULT NULL COMMENT 'ISO 3166-1 alpha-2 country code',
    `country_name` VARCHAR(100) NULL DEFAULT NULL COMMENT 'Resolved country name',
    `city_name`    VARCHAR(100) NULL DEFAULT NULL COMMENT 'Resolved city name',
    `latitude`     DECIMAL(10, 7) NULL DEFAULT NULL COMMENT 'Geographical latitude (WGS-84)',
    `longitude`    DECIMAL(10, 7) NULL DEFAULT NULL COMMENT 'Geographical longitude (WGS-84)',
    `timezone`     VARCHAR(64) NULL DEFAULT NULL COMMENT 'Timezone name',
    `hits`         INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Number of cache hits',
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) COMMENT 'Creation timestamp',
    `updated_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) COMMENT 'Last hit',
    INDEX `idx_ip_geo_cache_country` (`country_code`),
    INDEX `idx_ip_geo_cache_hits` (`hits`),
    INDEX `idx_ip_geo_cache_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_core_geocode_cache` LIKE `c_core_geocode_cache`;
CREATE TABLE IF NOT EXISTS `h_core_geocode_cache` LIKE `c_core_geocode_cache`;
CREATE TABLE IF NOT EXISTS `s_core_geocode_cache` LIKE `c_core_geocode_cache`;

CREATE TABLE IF NOT EXISTS `p_core_ip_geo_cache` LIKE `c_core_ip_geo_cache`;
CREATE TABLE IF NOT EXISTS `h_core_ip_geo_cache` LIKE `c_core_ip_geo_cache`;
CREATE TABLE IF NOT EXISTS `s_core_ip_geo_cache` LIKE `c_core_ip_geo_cache`;

-- Cleanup legacy tables and views
