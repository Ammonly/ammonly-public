-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/ShippingMethods - Menu Activation (Module 135)
-- ============================================================================

UPDATE `t1_core_menu_records`
SET `is_active` = 1
WHERE `module_name` = 'cms_shipping_methods';
