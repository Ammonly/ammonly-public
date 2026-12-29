-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Module: Prefixes - Friendly Short Prefix Seeds (T00001, CY00001, etc.)
-- ============================================================================

INSERT IGNORE INTO `t1_core_prefix_records`
(`module_id`, `field_id`, `name`, `prefix`, `postfix`, `pattern`,
 `leading_zeros`, `start_number`, `current_number`, `step`,
 `reset_frequency`, `is_active`, `status`, `special_access`, `created_by`, `owner`)
SELECT
    f.`module_id`,
    f.`id`,
    f.`label`,
    CASE m.`name`
        WHEN 'tickets' THEN 'T'
        WHEN 'contracts' THEN 'K'
        WHEN 'quotes' THEN 'O'
        WHEN 'orders' THEN 'Z'
        WHEN 'opportunities' THEN 'S'
        WHEN 'products' THEN 'PR'
        WHEN 'services' THEN 'US'
        WHEN 'digitals' THEN 'CY'
        WHEN 'sold_items' THEN 'SI'
        WHEN 'inquiries' THEN 'INQ'
        WHEN 'carts' THEN 'CRT'
        WHEN 'reviews' THEN 'REV'
        WHEN 'projects' THEN 'PJ'
        WHEN 'project_tasks' THEN 'ZD'
        WHEN 'documents' THEN 'D'
        WHEN 'companies' THEN 'F'
        WHEN 'contacts' THEN 'KT'
        WHEN 'partners' THEN 'PT'
        WHEN 'suppliers' THEN 'DS'
        WHEN 'work_time' THEN 'WT'
        WHEN 'knowledge_base' THEN 'KB'
        WHEN 'sales_orders' THEN 'ZS'
        WHEN 'purchase_orders' THEN 'ZZ'
        WHEN 'invoices' THEN 'FV'
        WHEN 'payments' THEN 'PL'
        WHEN 'campaigns' THEN 'KM'
        WHEN 'price_books' THEN 'CN'
        WHEN 'employees' THEN 'PW'
        WHEN 'leave_requests' THEN 'UR'
        WHEN 'hardware' THEN 'HW'
        WHEN 'vehicles' THEN 'VH'
        WHEN 'leads' THEN 'LD'
        WHEN 'project_stages' THEN 'ET'
        ELSE UPPER(LEFT(m.`name`, 2))
    END,
    '',
    '{PREFIX}{NUMBER}',
    5,
    1,
    1,
    1,
    'never',
    1,
    'active',
    1,
    1,
    1
FROM `t1_core_field_records` f
INNER JOIN `t1_core_module_records` m ON m.`id` = f.`module_id`
WHERE f.`uitype_id` = 1005;
