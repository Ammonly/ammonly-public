-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/PaymentMethods - Menu Activation (Module 136)
-- ============================================================================

UPDATE `t1_core_menu_records`
SET `is_active` = 1
WHERE `module_name` = 'cms_payment_methods';
