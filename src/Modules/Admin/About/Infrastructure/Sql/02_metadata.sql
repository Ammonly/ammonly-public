-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/About - Field Metadata for Licenses (9) & Requirements (32)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(9,'id',          'id',          'ID',          2001,1,1,0,0,1,1, 10,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(9,'name',        'name',        'Package',      1001,1,1,1,1,1,1, 20,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(9,'version',     'version',     'Version',      1001,1,1,0,0,1,1, 30,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(9,'license',     'license',     'License',    1001,1,1,0,0,1,1, 40,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(9,'type',        'type',        'Type',         1001,1,1,0,0,1,1, 50,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(9,'description', 'description', 'Description',        1002,0,1,0,0,1,1, 60,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(32,'id',             'id',             'ID',               2001,1,1,0,0,1,1, 10,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'category',       'category',       'Category',        1001,1,1,1,0,1,1, 20,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'parameter',      'parameter',      'Parameter',         1001,1,1,1,0,1,1, 30,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'required_value', 'required_value', 'Required',         1001,1,1,0,0,1,1, 40,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'current_value',  'current_value',  'Current Value',  1001,1,1,0,0,1,1, 50,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'status',         'status',         'Status',           5001,1,1,1,0,1,1, 60,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1),
(32,'recommendation', 'recommendation', 'Recommendation',     1002,0,1,0,0,1,1, 70,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
