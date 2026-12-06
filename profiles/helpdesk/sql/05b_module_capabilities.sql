-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Module Capabilities, Assets & Field Title Flags (Helpdesk Tier 2)
-- ============================================================================

UPDATE `h_core_module_records`
SET `has_email_thread` = 1
WHERE `name` IN ('tickets', 'companies');

UPDATE `h_core_module_records`
SET `default_create_mode` = 'standard',
    `assets_json` = CONCAT(
        '{"grid_scripts":["/assets/engine/documents/document-folders-tree-render.js",',
        '"/assets/engine/documents/document-folders-tree.js"]}'
    )
WHERE `name` = 'documents';

UPDATE `h_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'ticket_status',
    `kanban_config_json` = '{"status_col":"ticket_status","name_col":"subject","picklist_id":61}'
WHERE `name` = 'tickets';

UPDATE `h_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"created_at","end_col":"due_date"}'
WHERE `name` = 'tickets';

UPDATE `h_core_module_records`
SET `calendar_config_json` = '{"title_col":"contract_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'contracts';

UPDATE `h_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"start_time","end_col":"end_time"}'
WHERE `name` = 'work_time';

UPDATE `h_core_module_records`
SET `geocoding_config_json` = CONCAT(
    '{"enabled":true,"supports_map_link":true,"supports_bulk_map":true,"supports_bulk_trip":true}'
)
WHERE `name` = 'companies';

UPDATE `h_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_styles":["/assets/css/email-preview.css"],',
    '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}'
)
WHERE `name` IN ('webmail', 'emails');

UPDATE `h_core_field_records`
SET `is_title` = 1
WHERE `field_key` IN (
    'name', 'subject', 'title', 'username', 'last_name', 'contract_name', 'sold_item_name'
) AND `is_system` = 0;

UPDATE `h_core_field_records`
SET `is_subtitle` = 1
WHERE `field_key` IN ('first_name', 'ticket_no', 'contract_no', 'tax_identifier', 'code', 'sku')
  AND `is_system` = 0;
