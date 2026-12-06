-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations - Metadata & Settings
-- ============================================================================
-- Profile Admin: Module 80 (Integrations / Integrations)
-- OWASP ASVS & NIST Compliant Third-Party Integration Management
-- ============================================================================

-- 2. Register Module 80 in p_core_module_records
INSERT INTO `p_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `tier`, `is_panel_managed`, `created_by`, `owner`)
VALUES
(80, 'crud', 'integrations', 'Integrations', '/automation/integrations',
 '/htmx/engine/integrations/list', 'bi bi-puzzle', '1.0.0', 1, 1, 1, 'list',
 'External integrations, API keys, and security webhook manager',
 'p_mod_integrations_records', 'integ', 'id', '[]', 'panel', 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `icon_class` = VALUES(`icon_class`),
  `table_name` = VALUES(`table_name`),
  `tier` = VALUES(`tier`),
  `is_panel_managed` = VALUES(`is_panel_managed`),
  `route_url` = VALUES(`route_url`);

-- 3. Register Picklists for Integrations (130: status, 131: type, 132: category, 133: test status, 134: setup status)
INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(130, 80, 'integration_status', 'Integration Status', 'Integration activity status', 1, 1, 1, 1),
(131, 80, 'integration_type', 'Integration Type', 'Integration protocol type', 1, 1, 1, 1),
(132, 80, 'integration_category', 'Integration Category', 'Integration Functional Area', 1, 1, 1, 1),
(133, 80, 'integration_test_status', 'Test Status', 'Latest connection test result', 1, 1, 1, 1),
(134, 80, 'integration_setup_status', 'Integration Stage', 'Integration setup and deployment stage', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

-- 4. Picklist Values
INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(650, 130, 'active',   'Active',          10, 'success',   'bi bi-check-circle',        0, 1, 1, 1),
(13001, 130, 'inactive', 'Inactive',       20, 'secondary', 'bi bi-dash-circle',         1, 1, 1, 1),
(13002, 130, 'testing',  'Sandbox / Demo Mode',30, 'warning',   'bi bi-cone-striped',        0, 1, 1, 1),
(13003, 130, 'error',    'Configuration Error',40, 'danger',    'bi bi-exclamation-triangle',0, 1, 1, 1),

(660, 131, 'api',      'REST API',         10, 'primary',   'bi bi-cloud-arrow-up',      1, 1, 1, 1),
(661, 131, 'webhook',  'Webhook',          20, 'info',      'bi bi-arrow-left-right',    0, 1, 1, 1),
(662, 131, 'sdk',      'SDK / Library', 30, 'purple',    'bi bi-box-seam',            0, 1, 1, 1),
(663, 131, 'oauth2',   'OAuth 2.0',        40, 'warning',   'bi bi-shield-lock',         0, 1, 1, 1),

(670, 132, 'security', 'Security',   10, 'danger',    'bi bi-shield-check',        1, 1, 1, 1),
(671, 132, 'email',    'Webmail / Email',  20, 'info',      'bi bi-envelope',            0, 1, 1, 1),
(672, 132, 'maps',     'Maps & Geo',       30, 'success',   'bi bi-geo-alt',             0, 1, 1, 1),
(673, 132, 'payments', 'Payments',        40, 'warning',   'bi bi-credit-card',         0, 1, 1, 1),
(674, 132, 'other',    'Other',             50, 'secondary', 'bi bi-puzzle',              0, 1, 1, 1),
(675, 132, 'company_registry', 'Company Registries', 45, 'teal', 'bi bi-building-check',  0, 1, 1, 1),
(676, 132, 'ai_llm',           'AI & Language Models (LLM)', 48, 'purple', 'bi bi-stars', 0, 1, 1, 1),
(677, 132, 'financial',        'Finance & Currencies', 42, 'success', 'bi bi-currency-exchange', 0, 1, 1, 1),
(678, 132, 'ecommerce',        'Storefront & Catalog Feeds', 44, 'primary', 'bi bi-bag-check', 0, 1, 1, 1),

(680, 133, 'success',  'No errors',      10, 'success',   'bi bi-check-circle-fill',   0, 1, 1, 1),
(681, 133, 'failure',  'Errors occurred', 20, 'danger',    'bi bi-x-circle-fill',       0, 1, 1, 1),
(682, 133, 'pending',  'Pending Test', 30, 'secondary', 'bi bi-clock',               1, 1, 1, 1),

(690, 134, 'requires_configuration', 'Requires Configuration', 10, 'warning', 'bi bi-wrench-adjustable', 1, 1, 1, 1),
(691, 134, 'configured',             'Configured',        20, 'success', 'bi bi-check2-circle',    0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `color` = VALUES(`color`), `icon_class` = VALUES(`icon_class`);

-- 5. Sections for Module 80
INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(180, 80, 'basic',       'Basic & Credentials', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(183, 80, 'guide',       'Setup Guide & Documentation',  'bi bi-book',        20, 0, 1, 1, 1, 1),
(184, 80, 'diagnostics', 'Connection Diagnostics',     'bi bi-activity',    30, 0, 1, 1, 1, 1),
(185, 80, 'system',      'System Information',       'bi bi-gear',        40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 6. Fields for Module 80
INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(80, 'name',                'integ.name',               'Name',     1001,1,1,1,0,0,0,10,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'e.g. AbuseIPDB',1,1),
(80, 'driver',              'integ.driver',             'Driver',   6001,1,1,1,0,0,0,20,182,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'abuseipdb',1,1),
(80, 'status',              'integ.status',             'Status',               6001,1,1,1,0,0,0,30,130,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'inactive',NULL,1,1),
(80, 'setup_status',        'integ.setup_status',       'Stage',      6001,1,1,1,0,0,0,35,134,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'requires_configuration',NULL,1,1),
(80, 'integration_type',    'integ.integration_type',   'Type',    6001,1,1,1,0,0,0,40,131,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'api',NULL,1,1),
(80, 'category',            'integ.category',           'Category',            6001,1,1,1,0,0,0,50,132,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'security',NULL,1,1),
(80, 'target_tiers',        'integ.target_tiers',       'Target Tiers',        1001,0,1,0,0,0,0,55,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'all','all or panel,shop',1,1),
(80, 'api_key',             'integ.api_key',            'API Key / Credentials', 1008,0,0,0,0,0,0,60,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'API Key or authorization token',1,1),
(80, 'api_url',             'integ.api_url',            'Endpoint URL',         1007,0,1,0,0,0,0,70,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'https://api.example.com/v1',1,1),
(80, 'config_parameters',   'integ.config_parameters',  'Parameters (JSON)',     8002,0,0,0,0,0,0,80,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'{}','{"timeout_seconds": 3}',1,1),
(80, 'documentation_url',   'integ.documentation_url',  'Official Documentation',1007,0,0,0,0,0,0,90,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'https://docs.example.com',1,1),
(80, 'setup_guide',         'integ.setup_guide',        'Setup Guide',1002,0,0,0,0,0,0,100,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'Instructions on generating the key...',1,1),
(80, 'last_tested_at',      'integ.last_tested_at',     'Last Tested At',         4002,1,1,0,0,0,1,110,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'last_test_status',    'integ.last_test_status',   'Test Status',         6001,1,1,0,0,0,1,120,133,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'pending',NULL,1,1),
(80, 'last_test_response',  'integ.last_test_response', 'Test Response',   1002,0,0,0,0,0,1,130,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'id',                  'integ.id',                 'ID',                   2001,1,1,0,0,1,1,900,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'owner',               'integ.owner',              'Owner',           7004,1,1,0,0,0,0,910,NULL,
 'system_users','p_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'co_owners',           'integ.co_owners',          'Co-owners',     7005,0,1,0,0,0,0,920,NULL,
 'system_users','p_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'created_by',          'integ.created_by',         'Created By',             7004,1,1,0,0,1,1,930,NULL,
 'system_users','p_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'created_at',          'integ.created_at',         'Created At',      4002,1,1,0,0,1,1,940,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'updated_at',          'integ.updated_at',         'Updated At',     4002,1,1,1,0,1,1,950,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(80, 'special_access', 'integ.special_access',      'Special Access', 6010,1,1,0,0,1,1,960,80,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'1',NULL,1,1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `uitype_id` = VALUES(`uitype_id`),
  `placeholder` = VALUES(`placeholder`),
  `sort_order` = VALUES(`sort_order`);

-- 7. Assign Fields to Sections
UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = 80 AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 80 AND f.field_key IN (
  'name', 'driver', 'status', 'setup_status', 'integration_type', 'category',
  'target_tiers', 'api_key', 'api_url', 'config_parameters'
);

UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = 80 AND s.name = 'guide'
SET f.section_id = s.id
WHERE f.module_id = 80 AND f.field_key IN ('documentation_url', 'setup_guide');

UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = 80 AND s.name = 'diagnostics'
SET f.section_id = s.id
WHERE f.module_id = 80 AND f.field_key IN ('last_tested_at', 'last_test_status', 'last_test_response');

UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = 80 AND s.name = 'system'
SET f.section_id = s.id
WHERE f.module_id = 80 AND f.field_key IN (
  'id', 'created_by', 'owner', 'co_owners', 'created_at', 'updated_at', 'special_access'
);

-- 8. Register Default Filter in p_core_filter_records
INSERT INTO `p_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(180, 80, 'all', 'All Integrations', 'bi bi-puzzle',
 '["name","driver","category","setup_status","status","last_test_status","last_tested_at","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `visible_fields` = VALUES(`visible_fields`);

-- 10. Seed Initial Reputable Free Security Integrations (with Demo/Mock Safety)
INSERT INTO `p_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(1, 'AbuseIPDB - IP Verification', 'abuseipdb', 'inactive', 'requires_configuration', 'api', 'security',
 NULL, 'https://api.abuseipdb.com/api/v2/check',
 '{"timeout_seconds": 3, "max_abuse_confidence_threshold": 25, "rate_limit_per_day": 1000, "mock_mode": true}',
 'https://www.abuseipdb.com/register',
 '### How to obtain a free AbuseIPDB API key:
1. Register a free account at https://www.abuseipdb.com/register (Free Webmaster / Individual plan).
2. Verify your email address and sign in to your account.
3. Navigate to: Account -> API -> Create Key.
4. Enter key name (e.g. Ammonly System) and click Create.
5. Copy the generated 80-character API key.
6. Paste the key in the "API Key" field above, set "mock_mode": false in parameters, and save the record.

Free limit: 1,000 queries per day.',
 NULL, 'pending', NULL, 1, 1),

(2, 'Google Safe Browsing - Link Scanner', 'google_safe_browsing',
 'inactive', 'requires_configuration', 'api', 'security',
 NULL, 'https://safebrowsing.googleapis.com/v4/threatMatches:find',
 '{"timeout_seconds": 3, "threat_types": ["MALWARE", "SOCIAL_ENGINEERING", "UNWANTED_SOFTWARE"], "mock_mode": true}',
 'https://developers.google.com/safe-browsing/v4/lookup-api',
 '### How to obtain a free Google Safe Browsing API key:
1. Sign in to Google Cloud Console: https://console.cloud.google.com/
2. Create a new project or select an existing one.
3. Navigate to: APIs & Services -> Library and search for "Safe Browsing API".
4. Click "Enable".
5. Go to: APIs & Services -> Credentials -> Create Credentials -> API key.
6. Restrict the key to Safe Browsing API.
7. Copy the API key, paste it into the "API Key" field above, and set "mock_mode": false.

Free tier: 10,000 queries per day at no cost.',
 NULL, 'pending', NULL, 1, 1),

(3, 'VirusTotal API v3 - Multi-Scanner', 'virustotal', 'inactive', 'requires_configuration', 'api', 'security',
 NULL, 'https://www.virustotal.com/api/v3',
 '{"timeout_seconds": 3, "max_malicious_engines_threshold": 1, "rate_limit_per_minute": 4, "mock_mode": true}',
 'https://www.virustotal.com/gui/join-us',
 '### How to obtain a free VirusTotal API key:
1. Register a free account at https://www.virustotal.com/gui/join-us
2. Confirm your registration via the activation link in your email.
3. Click your profile avatar in the upper right corner and select "API key".
4. Copy your 64-character API key.
5. Paste the key into the "API Key" field above and set "mock_mode": false.

Free tier: 500 queries per day, max 4 queries per minute.',
 NULL, 'pending', NULL, 1, 1),

(4, 'URLhaus API - Malware URL Checker', 'urlhaus', 'inactive', 'configured', 'api', 'security',
 NULL, 'https://urlhaus-api.abuse.ch/v1/',
 '{"timeout_seconds": 3, "threat_types": ["malware_download", "c2"], "mock_mode": true}',
 'https://urlhaus.abuse.ch/api/',
 '### How to use the free URLhaus API:
1. URLhaus provides an open API for security and malware protection purposes.
2. Documentation: https://urlhaus.abuse.ch/api/
3. The service does not require a paid subscription for verification queries.
4. An optional Auth-Key can be generated on the abuse.ch Auth platform.

Free tier: Unlimited for defensive purposes.',
 NULL, 'pending', NULL, 1, 1),

(5, 'National Bank of Poland (NBP) - Table A', 'nbp_rates_a', 'inactive', 'configured', 'api', 'financial',
  NULL, 'https://api.nbp.pl/api/exchangerates/tables/a/?format=json',
  '{"table":"A","format":"json","base_currency":"PLN","auto_sync":false}',
  'https://nbp.pl/statystyka-i-sprawozdawczosc/kursy/tabela-a/',
  '### National Bank of Poland (NBP) - Average Exchange Rates (Table A):
1. This integration does not require an API key (public access).
2. Fetches official daily average currency exchange rates from NBP.
3. Synchronization can be triggered automatically or manually once the integration is enabled.',
  NULL, 'pending', NULL, 1, 1),

(6, 'Have I Been Pwned - Pwned Passwords', 'haveibeenpwned', 'inactive', 'configured', 'api', 'security',
  NULL, 'https://api.pwnedpasswords.com/range/',
  '{"timeout_seconds": 3, "offline_fallback": true, "mock_mode": true}',
  'https://haveibeenpwned.com/API/v3#PwnedPasswords',
  '### Have I Been Pwned (HIBP) - Pwned Passwords:
1. Validates passwords against known breach datasets using k-Anonymity (SHA-1 prefix).
2. Protects user confidentiality: plaintext passwords are never transmitted over the network.
3. Does not require an API key for the range query endpoint.
4. Includes built-in offline fallback for popular breached passwords.',
  NULL, 'pending', NULL, 1, 1),

(7, 'Worldwide Address & City Geocoding (Nominatim / Photon)', 'osm_geocoding',
  'inactive', 'configured', 'api', 'maps',
  NULL, 'https://nominatim.openstreetmap.org',
  '{"timeout_seconds": 3, "country_codes": "", "default_language": "en", "cache_enabled": true}',
  'https://nominatim.org/release-docs/latest/api/Search/',
  '### Worldwide Address & City Autocomplete (Nominatim / Photon):
1. Disabled by default (zero external network traffic when inactive).
2. Uses the public Nominatim API or your self-hosted Nominatim / Photon instance.
3. Optional: set "country_codes": "pl,de,gb" in parameters, or leave "" for worldwide search.
4. Set Status to Active and save (automatically activated when demo data is loaded).',
  NULL, 'pending', NULL, 1, 1),

(8, 'EU VIES - VAT Registry Lookup', 'vies_vat', 'inactive', 'requires_configuration', 'api', 'company_registry',
  NULL, NULL,
  CONCAT('{"lookup_field":"tax_identifier","default_country":"",',
    '"target_modules":["companies","suppliers","partners","shop_companies"]}'),
  NULL,
  'Configure the VIES REST endpoint URL and field_mapping in JSON parameters, then set Status to Active.',
  NULL, 'pending', NULL, 1, 1),

(9, 'MF White List (VAT Taxpayers Registry)', 'mf_whitelist',
  'inactive', 'requires_configuration', 'api', 'company_registry',
  NULL, NULL,
  CONCAT('{"lookup_field":"tax_identifier",',
    '"target_modules":["companies","suppliers","partners","shop_companies"]}'),
  NULL,
  'Configure the MF White List API base URL in API URL, then set Status to Active.',
  NULL, 'pending', NULL, 1, 1),

(10, 'GUS BIR1 / REGON Statistical Registry', 'gus_bir1',
  'inactive', 'requires_configuration', 'api', 'company_registry',
  NULL, NULL,
  CONCAT('{"lookup_field":"tax_identifier",',
    '"target_modules":["companies","suppliers","partners","shop_companies"]}'),
  NULL,
  'Configure your GUS BIR1 gateway URL and API Key, then set Status to Active.',
  NULL, 'pending', NULL, 1, 1),

(11, 'KSeF 2.0 - National e-Invoicing System (FA(3))', 'ksef_v2',
  'inactive', 'requires_configuration', 'api', 'financial',
  NULL, NULL,
  CONCAT('{"environment":"disabled","send_person_invoices_to_ksef":false,',
    '"qr_base_url":"","offline24_enabled":true,"inbound_subject2_enabled":false,',
    '"timeout_seconds":10,"mock_mode":true}'),
  NULL,
  CONCAT('Disabled by default (zero external traffic). Configure a non-production KSeF 2.0 API URL, ',
    'QR verification base URL, and KSeF authorization token or certificate before activating.'),
  NULL, 'pending', NULL, 1, 1),

(12, 'CERT Polska - Phishing Domain Warning List v2', 'cert_pl_warnings',
  'inactive', 'requires_configuration', 'api', 'security',
  NULL, NULL,
  '{"timeout_seconds":10,"format":"domains_txt","retention_days":180}',
  NULL,
  CONCAT('Disabled by default (zero external traffic). Configure the official CERT Polska v2 feed URL ',
    'in Endpoint URL, set Status to Active, and optionally enable CRON job #17 or upload an offline feed.'),
  NULL, 'pending', NULL, 1, 1),

(13, 'DNS RBL & Domain Blocklist (DNSBL / DBL)', 'dns_rbl',
  'inactive', 'requires_configuration', 'api', 'security',
  NULL, NULL,
  '{"ip_zones":[],"domain_zones":[]}',
  NULL,
  CONCAT('Disabled by default. Configure authorized DNSBL zones in JSON parameters ',
    '("ip_zones" and "domain_zones") and set Status to Active.'),
  NULL, 'pending', NULL, 1, 1),

(14, 'Corporate Mail OAuth 2.0 Provider (XOAUTH2)', 'oauth2',
  'inactive', 'requires_configuration', 'oauth2', 'email',
  NULL, NULL,
  '{"client_id":"","authorize_url":"","scopes":"","redirect_uri":""}',
  NULL,
  CONCAT('Disabled by default. Configure token URL in Endpoint URL, client secret in API Key, ',
    'and client_id/authorize_url/scopes in JSON parameters before linking #53/#57 mailboxes.'),
  NULL, 'pending', NULL, 1, 1),

(15, 'European Central Bank (ECB) - Daily Reference Rates', 'ecb_rates',
  'inactive', 'configured', 'api', 'financial',
  NULL, 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml',
  '{"format":"xml","base_currency":"EUR","auto_sync":false}',
  'https://www.ecb.europa.eu/stats/policy_and_exchange_rates/euro_reference_exchange_rates/html/index.en.html',
  'Public keyless XML feed providing official daily ECB reference exchange rates. Disabled by default.',
  NULL, 'pending', NULL, 1, 1),

(16, 'IndexNow - Instant Search Engine Indexing', 'indexnow',
  'inactive', 'requires_configuration', 'api', 'ecommerce',
  NULL, 'https://api.indexnow.org/indexnow',
  '{"timeout_seconds":5}',
  'https://www.indexnow.org/documentation',
  'Disabled by default. Enter your 32-128 character hexadecimal IndexNow verification key in API Key and activate.',
  NULL, 'pending', NULL, 1, 1),

(17, 'Ceneo XML Product Catalog Feed', 'ceneo_feed',
  'inactive', 'configured', 'api', 'ecommerce',
  NULL, NULL,
  '{"endpoint":"/shop/feeds/ceneo.xml"}',
  NULL,
  'Disabled by default (returns HTTP 404). Activate on Shop tier to expose /shop/feeds/ceneo.xml.',
  NULL, 'pending', NULL, 1, 1),

(18, 'Google Merchant Center RSS 2.0 Feed', 'google_merchant_feed',
  'inactive', 'configured', 'api', 'ecommerce',
  NULL, NULL,
  '{"endpoint":"/shop/feeds/google-merchant.xml"}',
  NULL,
  'Disabled by default (returns HTTP 404). Activate on Shop tier to expose /shop/feeds/google-merchant.xml.',
  NULL, 'pending', NULL, 1, 1),

(19, 'AI Commerce Product Catalog JSON Feed', 'ai_commerce_feed',
  'inactive', 'configured', 'api', 'ecommerce',
  NULL, NULL,
  '{"endpoint":"/shop/feeds/ai-products.json"}',
  NULL,
  'Disabled by default (returns HTTP 404). Activate on Shop tier to expose /shop/feeds/ai-products.json.',
  NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `setup_status` = IF(`setup_status` = 'configured', 'configured', VALUES(`setup_status`)),
  `api_url` = COALESCE(`api_url`, VALUES(`api_url`)),
  `documentation_url` = COALESCE(`documentation_url`, VALUES(`documentation_url`));

UPDATE `p_mod_integrations_records`
SET `target_tiers` = 'panel,shop'
WHERE `driver` IN ('indexnow', 'ceneo_feed', 'google_merchant_feed', 'ai_commerce_feed');

