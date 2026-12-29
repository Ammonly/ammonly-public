-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(370, 70, 'invoice_kind', 'Invoice Kind (FA(3))',
 'Statutory FA(3) RodzajFaktury fiscal invoice classification (7 kinds)', 1, 1, 1, 1),
(374, 70, 'invoice_payment_status', 'Payment Status',
 'Settlement status of receivables and payables', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

DELETE FROM `t1_core_picklist_value_records` WHERE `id` = 37008 AND `picklist_id` = 370;

UPDATE `t1_core_picklist_value_records`
SET `short_code` = CASE `value`
    WHEN 'VAT' THEN 'FV'
    WHEN 'ZAL' THEN 'FZAL'
    WHEN 'ROZ' THEN 'FROZ'
    WHEN 'UPR' THEN 'FUPR'
    WHEN 'KOR' THEN 'FKOR'
    WHEN 'KOR_ZAL' THEN 'FKZA'
    WHEN 'KOR_ROZ' THEN 'FKRO'
    ELSE `short_code`
END
WHERE `picklist_id` = 370
  AND `value` IN ('VAT', 'ZAL', 'ROZ', 'UPR', 'KOR', 'KOR_ZAL', 'KOR_ROZ');

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(37001, 370, 'VAT', 'FV', 'Basic VAT Invoice', 10, 'primary', 'bi bi-receipt', 1, 1, 1, 1),
(37002, 370, 'ZAL', 'FZAL', 'Advance Invoice', 20, 'info', 'bi bi-cash-stack', 0, 1, 1, 1),
(37003, 370, 'ROZ', 'FROZ', 'Settlement Invoice', 30, 'teal', 'bi bi-calculator', 0, 1, 1, 1),
(37004, 370, 'UPR', 'FUPR', 'Simplified Invoice', 40, 'azure', 'bi bi-file-earmark-minus', 0, 1, 1, 1),
(37005, 370, 'KOR', 'FKOR', 'Correction Invoice', 50, 'warning', 'bi bi-arrow-left-right', 0, 1, 1, 1),
(37006, 370, 'KOR_ZAL', 'FKZA', 'Advance Correction Invoice', 60, 'orange', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(37007, 370, 'KOR_ROZ', 'FKRO', 'Settlement Correction Invoice',
 70, 'orange', 'bi bi-arrow-counterclockwise', 0, 1, 1, 1),
(37401, 374, 'unpaid', 'UNP', 'Unpaid', 10, 'warning', 'bi bi-clock', 1, 1, 1, 1),
(37402, 374, 'partial', 'PRT', 'Partially Paid', 20, 'info', 'bi bi-pie-chart', 0, 1, 1, 1),
(37403, 374, 'paid', 'PAD', 'Paid', 30, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(37404, 374, 'overdue', 'OVD', 'Overdue', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
(37405, 374, 'refunded', 'RFD', 'Refunded', 50, 'secondary', 'bi bi-arrow-return-left', 0, 1, 1,
    1)
ON DUPLICATE KEY UPDATE
    `short_code` = VALUES(`short_code`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
