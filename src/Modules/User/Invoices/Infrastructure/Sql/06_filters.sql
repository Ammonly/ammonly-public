-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - System Filters (#70, #72, #2070, #141)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
-- Module 70: CRM Sales Invoices
(70, 'all', 'All Invoices', 'bi bi-receipt-cutoff',
 CONCAT('["invoice_number","invoice_kind","invoice_status","buyer_entity_type",',
   '"company_id","order_id","grand_total","currency","ksef_sync_status","is_shared","issue_date"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(70, 'drafts', 'Drafts & In Verification', 'bi bi-pencil',
 CONCAT('["invoice_number","invoice_kind","invoice_status","buyer_entity_type",',
   '"company_id","order_id","grand_total","currency","issue_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"invoice_status","operator":"equals","value":"draft"}]', 1, 1),
(70, 'pending_approval', 'Pending Approval', 'bi bi-hourglass-split',
 CONCAT('["invoice_number","invoice_kind","invoice_status","buyer_entity_type",',
   '"company_id","order_id","grand_total","currency","issue_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"invoice_status","operator":"equals","value":"pending_approval"}]', 1, 1),
(70, 'accepted', 'Accepted Invoices', 'bi bi-check-circle',
 CONCAT('["invoice_number","invoice_kind","buyer_entity_type","company_id",',
   '"grand_total","currency","payment_status","ksef_number","is_shared","issue_date"]'),
 'issue_date', 'DESC', 15, 0, 1, 'public',
 '[{"field":"invoice_status","operator":"equals","value":"accepted"}]', 1, 1),
(70, 'named_b2c', 'Named Consumer Invoices (PERS)', 'bi bi-person',
 CONCAT('["invoice_number","invoice_kind","invoice_status","contact_id",',
   '"order_id","grand_total","currency","is_shared","issue_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"buyer_entity_type","operator":"equals","value":"person"}]', 1, 1),

-- Module 72: CRM Purchase / Cost Invoices
(72, 'all', 'All Purchase Invoices', 'bi bi-file-earmark-arrow-down',
 CONCAT('["internal_number","invoice_number","ksef_number","seller_name","seller_nip",',
   '"grand_total","currency","payment_status","invoice_status","issue_date"]'),
 'issue_date', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),

-- Module 2070: Helpdesk Portal Invoices
(2070, 'all', 'All Invoices', 'bi bi-receipt-cutoff',
 CONCAT('["invoice_number","invoice_kind","issue_date","payment_due_date",',
   '"payment_status","grand_total","currency","ksef_number"]'),
 'issue_date', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),

-- Module 141: Shop Customer Invoices
(141, 'all', 'My Invoices', 'bi bi-receipt-cutoff',
 CONCAT('["invoice_number","invoice_kind","issue_date","payment_status",',
   '"grand_total","currency","ksef_number"]'),
 'issue_date', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
