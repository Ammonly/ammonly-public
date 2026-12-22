-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Picklists (IDs 370..378, 381..386)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(370, 70, 'invoice_kind', 'Invoice Kind (FA(3))',
 'Statutory FA(3) RodzajFaktury fiscal invoice classification (7 kinds)', 1, 1, 1, 1),
(371, 70, 'invoice_status', 'Invoice Status',
 'Five-stage invoice verification, approval, and issuance workflow', 1, 1, 1, 1),
(372, 70, 'buyer_entity_type', 'Buyer Category',
 'B2B company with Tax ID vs B2C named consumer invoice series discriminator', 1, 1, 1, 1),
(373, 70, 'calculation_basis', 'Calculation Basis',
 'Line item calculation direction: from net (P_9A) or from gross (P_9B)', 1, 1, 1, 1),
(374, 70, 'invoice_payment_status', 'Payment Status',
 'Settlement status of receivables and payables', 1, 1, 1, 1),
(375, 70, 'ksef_payment_method', 'Payment Method (FA(3))',
 'Statutory FA(3) FormaPlatnosci dictionary codes 1..7 and custom', 1, 1, 1, 1),
(376, 70, 'margin_procedure', 'Margin Procedure (PMarzy)',
 'Special VAT margin taxation schemes in FA(3) Adnotacje/PMarzy', 1, 1, 1, 1),
(377, 70, 'ksef_issue_mode', 'KSeF Issue Mode',
 'Structured e-invoice issuance mode (Online, Offline24, Emergency, Outside KSeF)', 1, 1, 1, 1),
(378, 70, 'ksef_sync_status', 'KSeF Submission Status',
 'Synchronization state of structured invoice with KSeF 2.0', 1, 1, 1, 1),
(381, 70, 'tax_regime_preset', 'Tax Regime Preset',
 'Guided VAT transaction regime controlling FA(3) annotations and tax rates', 1, 1, 1, 1),
(382, 70, 'sale_date_mode', 'Sale Date Mode (P_6)',
 'FA(3) delivery date representation: single P_6, billing period, per-line P_6A, or omitted', 1, 1, 1, 1),
(383, 39, 'tax_identifier_kind', 'Counterparty Tax ID Kind',
 'FA(3) Podmiot2 / Podmiot3 polymorphic tax identifier classification', 1, 1, 1, 1),
(384, 39, 'jst_gv_flag', 'JST / VAT Group Flag',
 'FA(3) statutory 1=Yes / 2=No subordinate unit and VAT Group marker', 1, 1, 1, 1),
(385, 72, 'cost_acquisition_source', 'Cost Acquisition Source',
 'Origin channel of inbound cost invoice (KSeF API v2, KSeF QR scan, upload, foreign)', 1, 1, 1, 1),
(386, 72, 'cost_ksef_subject_role', 'KSeF Subject Role',
 'Inbound KSeF query subject role (Subject2 buyer, Subject3 payer/recipient, authorized)', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

DELETE FROM `p_core_picklist_value_records` WHERE `id` = 37008 AND `picklist_id` = 370;

UPDATE `p_core_picklist_records`
SET `description` = CASE `id`
    WHEN 370 THEN 'Statutory FA(3) RodzajFaktury fiscal invoice classification (7 kinds)'
    WHEN 372 THEN 'B2B company with Tax ID vs B2C named consumer invoice series discriminator'
    WHEN 375 THEN 'Statutory FA(3) FormaPlatnosci dictionary codes 1..7 and custom'
    ELSE `description`
END
WHERE `id` IN (370, 372, 375);

UPDATE `p_core_picklist_value_records`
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

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 370: invoice_kind (Pure 7 statutory FA(3) kinds; Proformas reside in #73)
(37001, 370, 'VAT', 'FV', 'Basic VAT Invoice', 10, 'primary', 'bi bi-receipt', 1, 1, 1, 1),
(37002, 370, 'ZAL', 'FZAL', 'Advance Invoice', 20, 'info', 'bi bi-cash-stack', 0, 1, 1, 1),
(37003, 370, 'ROZ', 'FROZ', 'Settlement Invoice', 30, 'teal', 'bi bi-calculator', 0, 1, 1, 1),
(37004, 370, 'UPR', 'FUPR', 'Simplified Invoice', 40, 'azure', 'bi bi-file-earmark-minus', 0, 1, 1, 1),
(37005, 370, 'KOR', 'FKOR', 'Correction Invoice', 50, 'warning', 'bi bi-arrow-left-right', 0, 1, 1, 1),
(37006, 370, 'KOR_ZAL', 'FKZA', 'Advance Correction Invoice', 60, 'orange', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(37007, 370, 'KOR_ROZ', 'FKRO', 'Settlement Correction Invoice',
 70, 'orange', 'bi bi-arrow-counterclockwise', 0, 1, 1, 1),

-- Picklist 371: invoice_status (5-Stage Workflow + Offline Stub state on #72)
(37101, 371, 'draft', 'DRF', 'Draft', 10, 'secondary', 'bi bi-pencil', 1, 1, 1, 1),
(37102, 371, 'verification', 'VER', 'In Verification', 20, 'info', 'bi bi-search', 0, 1, 1, 1),
(37103, 371, 'pending_approval', 'APP', 'Pending Approval', 30, 'warning', 'bi bi-hourglass-split', 0, 1, 1, 1),
(37104, 371, 'accepted', 'ACC', 'Accepted', 40, 'success', 'bi bi-check-circle-fill', 0, 1, 1, 1),
(37105, 371, 'cancelled', 'CAN', 'Cancelled', 50, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(37106, 371, 'awaiting_seller_offline_upload', 'OFL', 'QR Verified - Awaiting Seller KSeF Upload',
 25, 'warning', 'bi bi-qr-code-scan', 0, 1, 1, 1),

-- Picklist 372: buyer_entity_type
(37201, 372, 'company', 'COMP', 'Company (B2B with Tax ID)', 10, 'primary', 'bi bi-building', 1, 1, 1, 1),
(37202, 372, 'person', 'PERS', 'Private Person (Named B2C)', 20, 'teal', 'bi bi-person', 0, 1, 1, 1),

-- Picklist 373: calculation_basis
(37301, 373, 'net', 'NET', 'Calculated from Net (B2B)', 10, 'primary', 'bi bi-calculator', 1, 1, 1, 1),
(37302, 373, 'gross', 'GRS', 'Calculated from Gross (B2C)', 20, 'teal', 'bi bi-bag-check', 0, 1, 1, 1),

-- Picklist 374: invoice_payment_status
(37401, 374, 'unpaid', 'UNP', 'Unpaid', 10, 'warning', 'bi bi-clock', 1, 1, 1, 1),
(37402, 374, 'partial', 'PRT', 'Partially Paid', 20, 'info', 'bi bi-pie-chart', 0, 1, 1, 1),
(37403, 374, 'paid', 'PAD', 'Paid', 30, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(37404, 374, 'overdue', 'OVD', 'Overdue', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
(37405, 374, 'refunded', 'RFD', 'Refunded', 50, 'secondary', 'bi bi-arrow-return-left', 0, 1, 1, 1),

-- Picklist 375: ksef_payment_method (FA(3) FormaPlatnosci 1..7 + other)
(37501, 375, '1', 'CSH', 'Cash', 10, 'success', 'bi bi-cash', 0, 1, 1, 1),
(37502, 375, '2', 'CRD', 'Payment Card', 20, 'primary', 'bi bi-credit-card', 0, 1, 1, 1),
(37503, 375, '3', 'VCH', 'Voucher / Bon', 30, 'purple', 'bi bi-ticket-perforated', 0, 1, 1, 1),
(37504, 375, '4', 'CHK', 'Cheque', 40, 'secondary', 'bi bi-journal-check', 0, 1, 1, 1),
(37505, 375, '5', 'CRD_LN', 'Credit / Installments', 50, 'warning', 'bi bi-bank2', 0, 1, 1, 1),
(37506, 375, '6', 'TRF', 'Bank Transfer', 60, 'info', 'bi bi-bank', 1, 1, 1, 1),
(37507, 375, '7', 'MOB', 'Mobile / Online Payment', 70, 'teal', 'bi bi-phone', 0, 1, 1, 1),
(37508, 375, 'other', 'OTH', 'Other Custom Method (PlatnoscInna)', 80, 'secondary', 'bi bi-wallet2', 0, 1, 1, 1),

-- Picklist 376: margin_procedure
(37601, 376, 'none', 'NON', 'Standard VAT Rules (No Margin)', 10, 'secondary', 'bi bi-dash', 1, 1, 1, 1),
(37602, 376, 'tourism', 'TUR', 'Tourism Services Margin (P_PMarzy_2)', 20, 'info', 'bi bi-airplane', 0, 1, 1, 1),
(37603, 376, 'used_goods', 'USD', 'Second-Hand Goods Margin (P_PMarzy_3_1)',
 30, 'primary', 'bi bi-box-seam', 0, 1, 1, 1),
(37604, 376, 'art_works', 'ART', 'Works of Art Margin (P_PMarzy_3_2)', 40, 'purple', 'bi bi-palette', 0, 1, 1, 1),
(37605, 376, 'antiques', 'ANT', 'Collector Items & Antiques Margin (P_PMarzy_3_3)',
 50, 'warning', 'bi bi-gem', 0, 1, 1, 1),

-- Picklist 377: ksef_issue_mode
(37701, 377, 'outside_ksef', 'OUT', 'Outside KSeF (Internal / Consumer)',
 10, 'secondary', 'bi bi-file-earmark', 1, 1, 1, 1),
(37702, 377, 'online', 'ONL', 'KSeF Online Session', 20, 'success', 'bi bi-cloud-check', 0, 1, 1, 1),
(37703, 377, 'offline24', 'O24', 'KSeF Offline24 Mode (Type 2 Certificate)',
 30, 'warning', 'bi bi-wifi-off', 0, 1, 1, 1),
(37704, 377, 'offline_unavailable', 'MNT', 'KSeF System Maintenance Offline', 40, 'orange', 'bi bi-tools', 0, 1, 1, 1),
(37705, 377, 'emergency', 'EMG', 'KSeF Emergency Failure Mode', 50, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1),

-- Picklist 378: ksef_sync_status
(37801, 378, 'not_applicable', 'N_A', 'Not Applicable', 10, 'secondary', 'bi bi-dash-circle', 1, 1, 1, 1),
(37802, 378, 'pending', 'PND', 'Ready for KSeF', 20, 'info', 'bi bi-clock', 0, 1, 1, 1),
(37803, 378, 'queued', 'QUE', 'Queued for Transmission', 30, 'azure', 'bi bi-hourglass', 0, 1, 1, 1),
(37804, 378, 'processing', 'PRC', 'Processing in KSeF Session', 40, 'primary', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(37805, 378, 'offline_pending', 'OFL', 'Issued Offline (Awaiting Next-Day Sync)',
 45, 'warning', 'bi bi-qr-code', 0, 1, 1, 1),
(37806, 378, 'accepted', 'KOK', 'Accepted in KSeF (UPO Ready)', 50, 'success', 'bi bi-patch-check-fill', 0, 1, 1, 1),
(37807, 378, 'rejected', 'ERR', 'Rejected by KSeF', 60, 'danger', 'bi bi-x-octagon-fill', 0, 1, 1, 1),

-- Picklist 381: tax_regime_preset
(38101, 381, 'domestic', 'DOM', 'Domestic Sale (Standard PL VAT)', 10, 'primary', 'bi bi-building', 1, 1, 1, 1),
(38102, 381, 'wdt_0', 'WDT', 'Intra-Community Supply of Goods (0% WDT)',
 20, 'info', 'bi bi-globe-europe-africa', 0, 1, 1, 1),
(38103, 381, 'export_0', 'EXP', 'Export of Goods Outside EU (0% EX)', 30, 'teal', 'bi bi-airplane', 0, 1, 1, 1),
(38104, 381, 'reverse_charge_np', 'RC', 'Reverse Charge / Services Art. 28b (np II / P_18)',
 40, 'purple', 'bi bi-arrow-left-right', 0, 1, 1, 1),
(38105, 381, 'oss_p12_xii', 'OSS', 'EU One-Stop Shop Procedure (P_12_XII)', 50, 'azure', 'bi bi-stars', 0, 1, 1, 1),
(38106, 381, 'vat_exempt_p19', 'EXM', 'VAT Exempt Sale (zw + P_19 Legal Basis)',
 60, 'warning', 'bi bi-shield-check', 0, 1, 1, 1),
(38107, 381, 'margin_scheme', 'MRG', 'VAT Margin Procedure (PMarzy)', 70, 'orange', 'bi bi-percent', 0, 1, 1, 1),

-- Picklist 382: sale_date_mode
(38201, 382, 'single_p6', 'P6', 'Single Delivery / Completion Date (P_6)',
 10, 'primary', 'bi bi-calendar-check', 1, 1, 1, 1),
(38202, 382, 'period_okres_fa', 'PER', 'Continuous Billing Period (OkresFa)',
 20, 'info', 'bi bi-calendar-range', 0, 1, 1, 1),
(38203, 382, 'per_line_p6a', 'P6A', 'Per-Line Delivery Dates (FaWiersz/P_6A)',
 30, 'teal', 'bi bi-list-Columns', 0, 1, 1, 1),
(38204, 382, 'none', 'NON', 'Same as Issue Date (Omit P_6)', 40, 'secondary', 'bi bi-dash', 0, 1, 1, 1),

-- Picklist 383: tax_identifier_kind
(38301, 383, 'nip', 'NIP', 'Polish Tax ID (NIP)', 10, 'primary', 'bi bi-building', 1, 1, 1, 1),
(38302, 383, 'eu_vat', 'EU', 'EU VIES VAT Number (KodUE + NrVatUE)',
 20, 'info', 'bi bi-globe-europe-africa', 0, 1, 1, 1),
(38303, 383, 'other', 'FOR', 'Non-EU Foreign Tax ID (KodKraju + NrID)', 30, 'teal', 'bi bi-globe', 0, 1, 1, 1),
(38304, 383, 'internal_id', 'IDW', 'KSeF Internal Unit ID (IDWew)', 40, 'purple', 'bi bi-diagram-3', 0, 1, 1, 1),
(38305, 383, 'none', 'NON', 'No Tax ID / Consumer (BrakID=1)', 50, 'secondary', 'bi bi-person', 0, 1, 1, 1),

-- Picklist 384: jst_gv_flag
(38401, 384, '2', 'NO', 'No (2 - Standard Entity)', 10, 'secondary', 'bi bi-dash', 1, 1, 1, 1),
(38402, 384, '1', 'YES', 'Yes (1 - Subordinate Unit / Member)', 20, 'primary', 'bi bi-check-lg', 0, 1, 1, 1),

-- Picklist 385: cost_acquisition_source
(38501, 385, 'ksef_sync', 'KSF', 'KSeF 2.0 Automated Sync', 10, 'success', 'bi bi-cloud-arrow-down', 1, 1, 1, 1),
(38502, 385, 'ksef_qr_scan', 'QR', 'KSeF QR Code Scan & Verification', 20, 'info', 'bi bi-qr-code-scan', 0, 1, 1, 1),
(38503, 385, 'manual_upload', 'UPL', 'Manual Document Entry / OCR',
 30, 'primary', 'bi bi-file-earmark-arrow-up', 0, 1, 1, 1),
(38504, 385, 'foreign_non_ksef', 'FOR', 'Foreign / Import Invoice (Outside KSeF)',
 40, 'teal', 'bi bi-globe', 0, 1, 1, 1),

-- Picklist 386: cost_ksef_subject_role
(38601, 386, 'Subject2', 'SB2', 'Buyer (Podmiot2 / Subject2)', 10, 'primary', 'bi bi-building-check', 1, 1, 1, 1),
(38602, 386, 'Subject3', 'SB3', 'Recipient / Payer (Podmiot3 / Subject3)', 20, 'info', 'bi bi-diagram-3', 0, 1, 1, 1),
(38603, 386, 'SubjectAuthorized', 'AUT', 'Authorized Party (PodmiotUpowazniony)',
 30, 'purple', 'bi bi-shield-lock', 0, 1, 1, 1),
(38604, 386, 'outside_ksef', 'OUT', 'Outside KSeF', 40, 'secondary', 'bi bi-file-earmark', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `short_code` = VALUES(`short_code`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);

UPDATE `p_core_picklist_value_records`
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
