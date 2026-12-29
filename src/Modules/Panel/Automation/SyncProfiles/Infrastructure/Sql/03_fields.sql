-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncProfiles - Field Definitions (Module 1061)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Section 106101: Basic
(1061, 106101, 'name', 'sync.name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'e.g. Primary Ticket Synchronization', 1, 1, 1),
(1061, 106101, 'is_active', 'sync.is_active', 'Active', 5001,
 1, 1, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(1061, 106101, 'description', 'sync.description', 'Description', 1002,
 0, 0, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 106102: Strategy
(1061, 106102, 'direction', 'sync.direction', 'Sync Direction', 6001,
 1, 1, 1, 0, 0, 0, 40, 195, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'bidirectional', NULL, 1, 1, 1),
(1061, 106102, 'conflict_resolution', 'sync.conflict_resolution', 'Conflict Resolution', 6001,
 1, 1, 1, 0, 0, 0, 50, 196, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'workspace_wins', NULL, 1, 1, 1),
(1061, 106102, 'sync_interval_minutes', 'sync.sync_interval_minutes', 'Interval (minutes)', 2001,
 1, 1, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '15', NULL, 1, 1, 1),

-- Section 106103: System
(1061, 106103, 'id', 'sync.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 100, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1061, 106103, 'owner', 'sync.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 110, NULL, 'users', 't1_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1061, 106103, 'created_at', 'sync.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 120, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1061, 106103, 'updated_at', 'sync.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 130, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`),
    `section_id`        = VALUES(`section_id`);
