-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(370, 70, 'invoice_kind', 'Invoice Kind (FA(3))',
 'Statutory FA(3) RodzajFaktury fiscal invoice classification (7 kinds)', 1, 1, 1, 1),
(371, 70, 'invoice_status', 'Invoice Status',
 'Five-stage invoice verification, approval, and issuance workflow', 1, 1, 1, 1),
(374, 70, 'invoice_payment_status', 'Payment Status',
 'Settlement status of receivables and payables', 1, 1, 1, 1),
(385, 72, 'cost_acquisition_source', 'Cost Acquisition Source',
 'Origin channel of inbound cost invoice (KSeF API v2, KSeF QR scan, upload, foreign)', 1, 1, 1, 1),
(386, 72, 'cost_ksef_subject_role', 'KSeF Subject Role',
 'Inbound KSeF query subject role (Subject2 buyer, Subject3 payer/recipient, authorized)', 1, 1, 1,
 1)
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
(37101, 371, 'draft', 'DRF', 'Draft', 10, 'secondary', 'bi bi-pencil', 1, 1, 1, 1),
(37102, 371, 'verification', 'VER', 'In Verification', 20, 'info', 'bi bi-search', 0, 1, 1, 1),
(37103, 371, 'pending_approval', 'APP', 'Pending Approval', 30, 'warning', 'bi bi-hourglass-split', 0, 1, 1, 1),
(37104, 371, 'accepted', 'ACC', 'Accepted', 40, 'success', 'bi bi-check-circle-fill', 0, 1, 1, 1),
(37105, 371, 'cancelled', 'CAN', 'Cancelled', 50, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(37106, 371, 'awaiting_seller_offline_upload', 'OFL', 'QR Verified - Awaiting Seller KSeF Upload',
 25, 'warning', 'bi bi-qr-code-scan', 0, 1, 1, 1),
(37401, 374, 'unpaid', 'UNP', 'Unpaid', 10, 'warning', 'bi bi-clock', 1, 1, 1, 1),
(37402, 374, 'partial', 'PRT', 'Partially Paid', 20, 'info', 'bi bi-pie-chart', 0, 1, 1, 1),
(37403, 374, 'paid', 'PAD', 'Paid', 30, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(37404, 374, 'overdue', 'OVD', 'Overdue', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
(37405, 374, 'refunded', 'RFD', 'Refunded', 50, 'secondary', 'bi bi-arrow-return-left', 0, 1, 1, 1),
(38501, 385, 'ksef_sync', 'KSF', 'KSeF 2.0 Automated Sync', 10, 'success', 'bi bi-cloud-arrow-down', 1, 1, 1, 1),
(38502, 385, 'ksef_qr_scan', 'QR', 'KSeF QR Code Scan & Verification', 20, 'info', 'bi bi-qr-code-scan', 0, 1, 1, 1),
(38505, 385, 'xml_import', 'XML', 'Structured XML / ZUGFeRD Import',
 25, 'indigo', 'bi bi-filetype-xml', 0, 1, 1, 1),
(38506, 385, 'ai_document_import', 'AI', 'AI PDF / Scan Document Import',
 28, 'purple', 'bi bi-stars', 0, 1, 1, 1),
(38503, 385, 'manual_upload', 'UPL', 'Manual Document Entry / OCR',
 30, 'primary', 'bi bi-file-earmark-arrow-up', 0, 1, 1, 1),
(38504, 385, 'foreign_non_ksef', 'FOR', 'Foreign / Import Invoice (Outside KSeF)',
 40, 'teal', 'bi bi-globe', 0, 1, 1, 1),
(38601, 386, 'Subject2', 'SB2', 'Buyer (Podmiot2 / Subject2)', 10, 'primary', 'bi bi-building-check', 1, 1, 1, 1),
(38602, 386, 'Subject3', 'SB3', 'Recipient / Payer (Podmiot3 / Subject3)', 20, 'info', 'bi bi-diagram-3', 0, 1, 1, 1),
(38603, 386, 'SubjectAuthorized', 'AUT', 'Authorized Party (PodmiotUpowazniony)',
 30, 'purple', 'bi bi-shield-lock', 0, 1, 1, 1),
(38604, 386, 'outside_ksef', 'OUT', 'Outside KSeF', 40, 'secondary', 'bi bi-file-earmark', 0, 1, 1,
    1)
ON DUPLICATE KEY UPDATE
    `short_code` = VALUES(`short_code`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'accepted' THEN 'won'
        WHEN 'cancelled' THEN 'cancelled'
        ELSE 'open'
    END,
    `locks_record_edit` = CASE
        WHEN `value` IN ('accepted', 'cancelled') THEN 1
        ELSE 0
    END,
    `is_lock_irreversible` = CASE
        WHEN `value` IN ('accepted', 'cancelled') THEN 1
        ELSE 0
    END,
    `required_transition_action` = CASE
        WHEN `value` = 'accepted' THEN 'approve_invoice'
        ELSE NULL
    END,
    `lock_exempt_fields_json` = CASE
        WHEN `value` = 'accepted' THEN
            '["payment_status","paid_amount","remaining_amount","paid_date","is_shared","owner","co_owners"]'
        ELSE NULL
    END
WHERE `picklist_id` = 371
  AND `value` IN ('draft', 'verification', 'pending_approval', 'accepted', 'cancelled');
