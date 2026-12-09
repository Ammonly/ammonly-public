-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Required Baseline Data: Panel Picklist Values - stored-value parity
-- Options that shipped seeds and services already store; a stored value missing from its dictionary is
-- dropped by enum sanitization on a full-record save (guarded by SeededSingleSelectDictionaryIntegrityIntegrationTest).
-- ============================================================================
INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 4: menu_type
(40401, 4, 'header', 'Section Header', 40, 'secondary', 'bi bi-type-h3', 0, 1, 1, 1),
(40402, 4, 'link', 'External / Custom Link', 50, 'info', 'bi bi-link-45deg', 0, 1, 1, 1),
(40403, 4, 'divider', 'Horizontal Divider', 60, 'secondary', 'bi bi-hr', 0, 1, 1, 1),
-- Picklist 75: currency (canonical 5-currency baseline across all tiers including standalone shop)
(350, 75, 'PLN', 'PLN', 10, 'azure', 'bi bi-currency-dollar', 1, 1, 1, 1),
(351, 75, 'EUR', 'EUR (€)', 20, 'info', 'bi bi-currency-euro', 0, 1, 1, 1),
(352, 75, 'USD', 'USD ($)', 30, 'success', 'bi bi-currency-dollar', 0, 1, 1, 1),
(353, 75, 'GBP', 'GBP (£)', 40, 'purple', 'bi bi-currency-pound', 0, 1, 1, 1),
(354, 75, 'CHF', 'CHF', 50, 'warning', 'bi bi-cash-coin', 0, 1, 1, 1),
-- Picklist 5: uitype_category
(40501, 5, 'composite', 'Composite', 90, 'azure', 'bi bi-layers', 0, 1, 1, 1),
(40502, 5, 'security', 'Security', 100, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
-- Picklist 6: settings_category
(40601, 6, 'ai_assistant', 'AI Assistant', 60, 'purple', 'bi bi-stars', 0, 1, 1, 1),
(40602, 6, 'appearance', 'Appearance', 70, 'purple', 'bi bi-brush', 0, 1, 1, 1),
(40603, 6, 'audit', 'Audit', 80, 'warning', 'bi bi-journal-check', 0, 1, 1, 1),
(40604, 6, 'auth', 'Authentication', 90, 'danger', 'bi bi-key', 0, 1, 1, 1),
(40605, 6, 'cron', 'Background Tasks (CRON)', 100, 'secondary', 'bi bi-clock-history', 0, 1, 1, 1),
(40606, 6, 'debugging', 'Debugging', 110, 'dark', 'bi bi-bug', 0, 1, 1, 1),
(40607, 6, 'engine', 'Engine', 120, 'primary', 'bi bi-cpu', 0, 1, 1, 1),
(40608, 6, 'helpdesk', 'Helpdesk', 130, 'warning', 'bi bi-headset', 0, 1, 1, 1),
(40609, 6, 'legal', 'Legal & Compliance', 140, 'secondary', 'bi bi-bank', 0, 1, 1, 1),
(40610, 6, 'maps', 'Maps & Geocoding', 150, 'teal', 'bi bi-map', 0, 1, 1, 1),
(40611, 6, 'module', 'Module', 160, 'info', 'bi bi-box', 0, 1, 1, 1),
(40612, 6, 'seo', 'SEO', 170, 'success', 'bi bi-search', 0, 1, 1, 1),
(40613, 6, 'session', 'Session', 180, 'azure', 'bi bi-hourglass-split', 0, 1, 1, 1),
(40614, 6, 'shipping', 'Shipping', 190, 'info', 'bi bi-truck', 0, 1, 1, 1),
(40615, 6, 'storefront', 'Storefront', 200, 'success', 'bi bi-shop', 0, 1, 1, 1),
(40616, 6, 'sync', 'Synchronization', 210, 'primary', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(40617, 6, 'ui', 'User Interface', 220, 'purple', 'bi bi-window', 0, 1, 1, 1),
(40618, 6, 'newsletter', 'Newsletter', 230, 'teal', 'bi bi-envelope-paper', 0, 1, 1, 1),
-- Picklist 8: user_locale
(40801, 8, 'de', 'German (DE)', 30, 'warning', 'bi bi-translate', 0, 1, 1, 1),
(40802, 8, 'pl-PL', 'Polish (Poland)', 40, 'danger', 'bi bi-translate', 0, 1, 1, 1),
(40803, 8, 'en-US', 'English (United States)', 50, 'primary', 'bi bi-translate', 0, 1, 1, 1),
-- Picklist 150: action_category
(15001, 150, 'system', 'System', 50, 'dark', 'bi bi-gear', 0, 1, 1, 1),
(15002, 150, 'helpdesk', 'Helpdesk', 60, 'warning', 'bi bi-headset', 0, 1, 1, 1),
(15003, 150, 'storefront', 'Storefront', 70, 'success', 'bi bi-shop', 0, 1, 1, 1),
(15004, 150, 'webmail', 'Webmail', 80, 'info', 'bi bi-envelope', 0, 1, 1, 1),
(15005, 150, 'grid_widget', 'Grid & Dashboard Widgets', 90, 'primary', 'bi bi-grid-1x2', 0, 1, 1, 1),
-- Picklist 151: action_target_type
(15101, 151, 'global', 'Global (No Record)', 30, 'info', 'bi bi-globe', 0, 1, 1, 1),
-- Picklist 176: module_default_view
(17601, 176, 'tree', 'Tree View (Hierarchy)', 50, 'teal', 'bi bi-diagram-3', 0, 1, 1, 1),
(17602, 176, 'dashboard', 'Dashboard', 60, 'purple', 'bi bi-speedometer2', 0, 1, 1, 1),
-- Picklist 180: button_style_class
(18001, 180, 'btn-outline-success', 'Outline Success (Green)', 90, 'success', 'bi bi-square', 0, 1, 1, 1),
(18002, 180, 'btn-outline-danger', 'Outline Danger (Red)', 100, 'danger', 'bi bi-square', 0, 1, 1, 1),
(18003, 180, 'btn-outline-warning', 'Outline Warning (Yellow)', 110, 'warning', 'bi bi-square', 0, 1, 1, 1),
(18004, 180, 'btn-outline-info', 'Outline Info (Cyan)', 120, 'info', 'bi bi-square', 0, 1, 1, 1),
(18005, 180, 'btn-outline-dark', 'Outline Dark', 130, 'dark', 'bi bi-square', 0, 1, 1, 1),
(18006, 180, 'dropdown-item text-success', 'Dropdown Item (Green)', 140, 'success', 'bi bi-list', 0, 1, 1, 1),
(18007, 180, 'dropdown-item text-warning', 'Dropdown Item (Yellow)', 150, 'warning', 'bi bi-list', 0, 1, 1, 1),
-- Picklist 181: widget_category
(18104, 181, 'security', 'Security', 70, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
-- Picklist 65: ticket_category (CRM/Helpdesk license parity)
(252, 65, 'license', 'License', 30, 'purple', 'bi bi-key', 0, 1, 1, 1),
-- Picklist 72: sla_level
(7201, 72, 'no_sla',   'Hidden SLA (Standard / Best Effort)',   10, 'secondary', 'bi bi-dash-circle', 1, 1, 1, 1),
(7202, 72, 'bronze',   'Bronze (Business Days 8-16, NBD)',      20, 'warning',   'bi bi-award',       0, 1, 1, 1),
(7203, 72, 'silver',   'Silver (Business Days 7-19, 4h)',       30, 'info',      'bi bi-award-fill',  0, 1, 1, 1),
(7204, 72, 'gold',     'Gold (24/7 Support, 2h Response)',      40, 'yellow',    'bi bi-star-fill',   0, 1, 1, 1),
(324,  72, 'platinum', 'Platinum (24/7 Support, 15m Response)', 50, 'purple',    'bi bi-gem',         0, 1, 1, 1),
(325,  72, 'custom',   'Custom',                                60, 'azure',     'bi bi-sliders',     0, 1, 1, 1),
-- Picklist 73: support_hours
(7301, 73, 'none',          'No Guaranteed Window',        10, 'secondary', 'bi bi-dash',  1, 1, 1, 1),
(7302, 73, 'business_8_16', 'Business Days 8:00 - 16:00',  20, 'azure',     'bi bi-sun',   0, 1, 1, 1),
(7303, 73, 'extended_7_19', 'Business Days 7:00 - 19:00',  30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(333,  73, '24_7_365',      '24/7/365 Non-stop',           40, 'purple',    'bi bi-stars', 0, 1, 1, 1),
-- Picklist 74: billing_frequency
(340,  74, 'monthly',     'Monthly',       10, 'azure',     'bi bi-calendar-month', 1, 1, 1, 1),
(341,  74, 'quarterly',   'Quarterly',     20, 'info',      'bi bi-calendar3',      0, 1, 1, 1),
(7401, 74, 'semi_annual', 'Semi-annually', 30, 'purple',    'bi bi-calendar-range', 0, 1, 1, 1),
(342,  74, 'yearly',      'Annually',      35, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(343,  74, 'annual',      'Annually',      40, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(344,  74, 'one_time',    'One-time',      50, 'secondary', 'bi bi-cash',           0, 1, 1, 1),
-- Picklist 190: pdf_template_category
(19001, 190, 'crm', 'CRM', 60, 'success', 'bi bi-briefcase', 0, 1, 1, 1),
(19002, 190, 'offer', 'Offer', 70, 'info', 'bi bi-file-earmark-richtext', 0, 1, 1, 1),
(19003, 190, 'order', 'Order', 80, 'primary', 'bi bi-bag-check', 0, 1, 1, 1),
(19004, 190, 'pmo', 'Project Management', 90, 'purple', 'bi bi-kanban', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `sort_order` = VALUES(`sort_order`);
