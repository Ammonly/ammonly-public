-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Fields (#10) - 3-Axis Input Mechanism Picklists
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(292, 10, 'field_ui_widget', 'Field UI/UX Input Widget',
 'Visual input assistant widget compatible with the field UIType', 1, 1, 1, 1),
(293, 10, 'field_duplicate_matcher', 'Field Duplicate Matcher',
 'Normalization and matching algorithm for single-field duplicate detection', 1, 1, 1, 1),
(294, 10, 'field_duplicate_mode', 'Field Duplicate Policy',
 'Action taken when a duplicate value is detected during entry or save', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`       = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active`   = VALUES(`is_active`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(29201, 292, 'default', 'Default UIType Control',
 10, 'secondary', 'bi bi-input-cursor', 1, 1, 1, 1),
(29202, 292, 'framer_datetime_picker', 'Modern Date & Time Card (Scroll)',
 20, 'primary', 'bi bi-calendar2-week', 0, 1, 1, 1),
(29203, 292, 'wheel_drum_picker', 'Mobile Drum Wheel Picker',
 30, 'info', 'bi bi-phone', 0, 1, 1, 1),
(29204, 292, 'masked_smart_input', 'Smart Masked Input & Checksum Badge',
 40, 'teal', 'bi bi-shield-check', 0, 1, 1, 1),
(29205, 292, 'smart_numeric_input', 'Smart Numeric / Money Input',
 50, 'success', 'bi bi-123', 0, 1, 1, 1),
(29206, 292, 'inline_calculator_input', 'Inline Formula Calculator (=100*1.2)',
 60, 'indigo', 'bi bi-calculator', 0, 1, 1, 1),
(29207, 292, 'touch_stepper_input', 'Touch Stepper (- / +)',
 70, 'cyan', 'bi bi-plus-slash-minus', 0, 1, 1, 1),
(29208, 292, 'segmented_pills', 'Segmented 1-Tap Choice Pills',
 80, 'purple', 'bi bi-ui-radios-grid', 0, 1, 1, 1),
(29209, 292, 'phone_country_input', 'Phone Input with Country Dial Pill',
 90, 'blue', 'bi bi-telephone-plus', 0, 1, 1, 1),
(29210, 292, 'autogrow_counter_input', 'Auto-Grow Textarea with Counter',
 100, 'secondary', 'bi bi-textarea-resize', 0, 1, 1, 1),
(29211, 292, 'email_typo_guard_input', 'Email Input with Domain Typo Guard',
 110, 'warning', 'bi bi-envelope-exclamation', 0, 1, 1, 1),
(29212, 292, 'password_entropy_input', 'Secret Input with Offline Entropy Meter',
 120, 'orange', 'bi bi-shield-lock', 0, 1, 1, 1),
(29213, 292, 'json_tree_code_editor', 'Interactive JSON Code & Tree Editor',
 130, 'indigo', 'bi bi-braces-asterisk', 0, 1, 1, 1),
(29214, 292, 'image_webp_cropper', 'Image Upload with Cropper & WebP Optimizer',
 140, 'azure', 'bi bi-crop', 0, 1, 1, 1),
(29215, 292, 'qrcode_live_svg', 'Live Vector SVG QR Preview & Download',
 150, 'dark', 'bi bi-qr-code-scan', 0, 1, 1, 1),
(29301, 293, 'exact_normalized', 'Exact Match (After Canonical Parse)',
 10, 'primary', 'bi bi-bullseye', 1, 1, 1, 1),
(29302, 293, 'entity_name_fuzzy', 'Fuzzy Entity Name (Ignore Legal Form)',
 20, 'warning', 'bi bi-building-exclamation', 0, 1, 1, 1),
(29303, 293, 'phone_national_digits', 'Phone Number (Normalized Last 9 Digits)',
 30, 'info', 'bi bi-telephone', 0, 1, 1, 1),
(29304, 293, 'email_canonical', 'Canonical Email (Case-Insensitive)',
 40, 'teal', 'bi bi-envelope-check', 0, 1, 1, 1),
(29305, 293, 'url_domain_root', 'Website Root Domain (FQDN)',
 50, 'indigo', 'bi bi-globe2', 0, 1, 1, 1),
(29401, 294, 'none', 'Disabled (No Duplicate Check)',
 10, 'secondary', 'bi bi-slash-circle', 1, 1, 1, 1),
(29402, 294, 'warn', 'Warn Live During Entry (Allow Save)',
 20, 'warning', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(29404, 294, 'require_reason', 'Require Reason to Save Duplicate',
 25, 'orange', 'bi bi-chat-square-quote', 0, 1, 1, 1),
(29403, 294, 'block', 'Block Save on Duplicate (HTTP 422)',
 30, 'danger', 'bi bi-octagon-fill', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color`      = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`);
