-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/ShippingMethods - Menu Activation (Module 135)
-- ============================================================================

UPDATE `p_core_menu_records`
SET `is_active` = 1
WHERE `module_name` = 'shop_shipping_methods';
