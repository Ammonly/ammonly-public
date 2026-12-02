-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Currencies - Schema (Part 1)
-- ============================================================================

-- Table: p_mod_currencies_records
CREATE TABLE IF NOT EXISTS `p_mod_currencies_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(3) NOT NULL,
  `name` varchar(128) NOT NULL,
  `symbol` varchar(8) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `rate_table_no` varchar(64) DEFAULT NULL,
  `effective_date` date DEFAULT NULL,
  `is_base` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_currency_code` (`code`),
  KEY `idx_currency_active` (`is_active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_mod_currency_rates_history
CREATE TABLE IF NOT EXISTS `p_mod_currency_rates_history` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `currency_code` varchar(16) NOT NULL,
  `exchange_rate` decimal(18,8) NOT NULL,
  `rate_table_no` varchar(64) NOT NULL,
  `effective_date` date NOT NULL,
  `source` varchar(32) NOT NULL DEFAULT 'MANUAL',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cur_date_table` (`currency_code`,`effective_date`,`rate_table_no`),
  KEY `idx_cur_code` (`currency_code`),
  KEY `idx_cur_eff_date` (`effective_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Currencies
CREATE TABLE IF NOT EXISTS `h_mod_currencies_records` LIKE `p_mod_currencies_records`;
CREATE TABLE IF NOT EXISTS `c_mod_currencies_records` LIKE `p_mod_currencies_records`;
CREATE TABLE IF NOT EXISTS `s_mod_currencies_records` LIKE `p_mod_currencies_records`;

-- Physical Per-Tier Tables for Currency Rates History
CREATE TABLE IF NOT EXISTS `h_mod_currency_rates_history` LIKE `p_mod_currency_rates_history`;
CREATE TABLE IF NOT EXISTS `c_mod_currency_rates_history` LIKE `p_mod_currency_rates_history`;
CREATE TABLE IF NOT EXISTS `s_mod_currency_rates_history` LIKE `p_mod_currency_rates_history`;
