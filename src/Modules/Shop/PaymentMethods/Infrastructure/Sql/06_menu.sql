-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/PaymentMethods - Menu Activation (Module 136)
-- ============================================================================

UPDATE `p_core_menu_records`
SET `is_active` = 1
WHERE `module_name` = 'shop_payment_methods';
