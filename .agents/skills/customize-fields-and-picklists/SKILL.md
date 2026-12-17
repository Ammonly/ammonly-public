---
name: customize-fields-and-picklists
description: >-
  Add custom fields, form sections, dictionary picklists, DataGrid filters, and entity relations using all 53 UITypes.
---

# Customize Fields, Picklists & Relations (`customize-fields-and-picklists`)

Use this playbook to add or modify fields on existing modules (e.g., Companies, Contacts, Leads, Products, Tickets,
Orders), create dropdown dictionaries (`Picklists`), or link two modules together.

---

## 1. Workflow for Adding a Custom Field to an Existing Module

1. **Locate the Target Module**:
   Find its `module_id` and `table_name` in `profiles/panel/sql/05_a_modules_core.sql`,
   `profiles/panel/sql/05_b_modules_domain.sql`, or `src/Modules/*/*/Config/module.php` (e.g., CRM `companies` uses
   `c_mod_companies_records`).
2. **Add the Physical SQL Column**:
   Add the column definition to the module's `01_schema.sql` matching the `db_type` from the UIType catalog below, and
   add an index if users will filter or sort by this column frequently.
3. **Register Field Metadata (`p_core_field_records`)**:
   Use a custom field `id >= 10000`. Specify `module_id`, `section_id`, `field_key`, `column_name`, `label`,
   `uitype_id`, `is_mandatory` (`0`/`1`), `is_readonly` (`0`/`1`), `is_sortable` (`0`/`1`), `is_searchable` (`0`/`1`),
   `sort_order`, and optional `picklist_id` or `relation_table` / `column_expression`.
4. **Add to Default Filter (`p_core_filter_records`)** *(optional)*:
   Append the new `field_key` to `columns_json` if it should appear by default in the DataGrid table.
5. **Apply Without Data Loss**:
   ```bash
   php bin/yii system:update --fix-schema
   php bin/yii system:update --sync-metadata
   php bin/clear-cache
   ```

---

## 2. Creating a Custom Dictionary Picklist (`6001` / `6015`)

Dropdowns (`6001` Single Select, `6015` Multi-Select, `8001` Status Badge) read options from `p_core_picklist_records`
and `p_core_picklist_value_records` (use IDs `>= 10000`):

```sql
INSERT INTO `p_core_picklist_records` (`id`, `name`, `label`, `is_system`, `special_access`, `created_by`, `owner`)
VALUES (10050, 'vehicle_fuel_type', 'Vehicle Fuel Type', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value_key`, `label`, `color`, `sort_order`, `is_default`, `special_access`,
 `created_by`, `owner`)
VALUES
(10501, 10050, 'diesel',   'Diesel',   'secondary', 10, 1, 1, 1, 1),
(10502, 10050, 'electric', 'Electric', 'green',     20, 0, 1, 1, 1),
(10503, 10050, 'hybrid',   'Hybrid',   'azure',     30, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `color` = VALUES(`color`);
```
Then set `picklist_id = 10050` on the field row in `p_core_field_records`.

---

## 3. Creating Entity Relations (`1:M` & `M:M` Related Tabs)

- **Lookup Field on Child Record**: Use UIType `7002` (`autocomplete`) or `7007` (`relation_1m`) with `INT UNSIGNED`,
  setting `relation_table = 'c_mod_companies_records'` and `column_expression = 'name'` on `p_core_field_records`.
- **Related Records Tab on Parent Detail View (`p_core_relation_grid_records`)**:
  Insert a row into `p_core_relation_grid_records` (`id >= 10000`, `module_id = <parent_module_id>`,
  `related_module_id = <child_module_id>`, `foreign_key_column = 'company_id'`, `label = 'Fleet Vehicles'`) to display a
  live related sub-grid inside the parent record's detail view.
- **Many-to-Many (`M:M`)**: Create an intermediate join table `c_rel_<modA>_<modB>` and register it in
  `p_core_relation_mm_records`.

---

## 4. Complete Reference of Built-in UITypes (`p_core_uitype_records`)

| UIType ID | Name | MariaDB Column Type | Purpose & Notes |
| :---: | :--- | :--- | :--- |
| `1001` | `string_input` | `VARCHAR(255)` | Short single-line text input (HTML auto-escaped). |
| `1002` | `text_area` | `TEXT` | Multi-line plain text notes and descriptions. |
| `1003` | `email_input` | `VARCHAR(128)` | Validated email address input. |
| `1004` | `ip_address` | `VARCHAR(45)` | Validated IPv4 / IPv6 network address. |
| `1005` | `autonumber` | `VARCHAR(64)` | Auto-generated document number (`PREFIX/{YYYY}/{NR}`). |
| `1006` | `phone_input` | `VARCHAR(64)` | International telephone number input. |
| `1007` | `url_input` | `VARCHAR(255)` | Validated HTTP/HTTPS URL with external link preview. |
| `1008` | `password_input` | `VARCHAR(255)` | Masked secret input encrypted with AES-256-GCM. |
| `1010` | `virtual_composite` | `VARCHAR(500)` | Virtual composite display combining multiple columns. |
| `1019` | `editor_fullscreen` | `MEDIUMTEXT` | Rich-text WYSIWYG HTML editor (auto-sanitized against XSS). |
| `1020` | `qrcode` | `VARCHAR(500)` | Dynamic SVG QR code generator for URLs/codes. |
| `1030` | `encrypted_string` | `TEXT` | At-rest AES-256-GCM encrypted text field with UI masking. |
| `2001` | `integer_number` | `INT` | Whole signed or unsigned integer. |
| `2002` | `decimal_number` | `DECIMAL(12,4)` | High-precision decimal quantity or metric value. |
| `2003` | `bigint_number` | `BIGINT UNSIGNED` | 64-bit integer counter or external ID. |
| `3001` | `currency_amount` | `DECIMAL(15,2)` | Monetary amount formatted with 2 decimals. |
| `4001` | `date_picker` | `DATE` | Calendar date (`YYYY-MM-DD`). |
| `4002` | `datetime_picker` | `DATETIME` | Date & time timestamp (`YYYY-MM-DD HH:MM:SS`). |
| `5001` | `boolean_toggle` | `TINYINT(1)` | True/false switch (`0` or `1`). |
| `5002` | `favorite` | `TINYINT(1)` | Per-user interactive star toggle. |
| `5003` | `pin` | `TINYINT(1)` | Shared record pin toggle kept at top of lists. |
| `5004` | `superuser_toggle` | `TINYINT(1)` | Superuser privilege flag (system users module only). |
| `6001` | `single_select` | `VARCHAR(64)` | Single-choice dropdown bound to `picklist_id`. |
| `6002` | `icon_picker` | `VARCHAR(64)` | Bootstrap Icons (`bi bi-*`) visual picker. |
| `6003` | `fields_selector` | `JSON` | Drag-and-drop module column list selector. |
| `6004` | `field_sort_selector` | `VARCHAR(64)` | Module sort column selector. |
| `6005` | `color_picker` | `VARCHAR(32)` | Theme color token swatch picker (`primary`, `green`, etc.). |
| `6006` | `timezone` | `VARCHAR(64)` | IANA timezone selector (`Europe/Warsaw`, `UTC`, etc.). |
| `6007` | `reminder_builder` | `JSON` | Multi-rule notification and email reminder builder. |
| `6008` | `event_recurrence` | `VARCHAR(255)` | RFC 5545 `RRULE` calendar recurrence builder. |
| `6009` | `tree_select` | `JSON` | Hierarchical category/folder tree multi-select. |
| `6010` | `special_access` | `TINYINT UNSIGNED` | Record lifecycle (`1=Available, 0=Blocked, 2=Archived, 3=Deleted`). |
| `6011` | `multi_domain` | `TEXT` | Validated FQDN domain chips list (`JSON` text). |
| `6012` | `avatar_picker` | `VARCHAR(255)` | Built-in SVG persona avatar or photo selector. |
| `6013` | `tags` | `TEXT` | Inline user tags indexed in global search. |
| `6014` | `business_hours_schedule` | `TEXT` | Working hours & holiday calendar matrix for SLA rules. |
| `6015` | `multi_select` | `JSON` | Multi-choice dropdown bound to `picklist_id`. |
| `7001` | `entity_reference` | `INT UNSIGNED` | Standard foreign-key dropdown (`LEFT JOIN` lookup). |
| `7002` | `autocomplete` | `INT UNSIGNED` | Async live-search foreign key for large tables. |
| `7003` | `module_reference` | `INT UNSIGNED` | Reference to a system module (`p_core_module_records`). |
| `7004` | `user_reference` | `INT UNSIGNED` | Reference to a tier user (`owner` / `created_by` / assignee). |
| `7005` | `relation_1m_picklist` | `INT UNSIGNED` | Dictionary lookup with modal search picker. |
| `7006` | `event_attendees` | `JSON` | Calendar event participants & guest invitations widget. |
| `7007` | `relation_1m` | `INT UNSIGNED` | Direct `1:M` parent entity link with modal selector. |
| `7008` | `relation_polymorphic` | `VARCHAR(128)` | Multi-module polymorphic link (`module_name:record_id`). |
| `7009` | `shared_emails` | `JSON` | External guest email access list for cross-tier record sharing. |
| `7010` | `relation_mm_badges` | `VARCHAR(255)` | Read-only multi-entity M:M badges with DataGrid filter. |
| `7011` | `virtual_relation_omnibox` | `VARCHAR(500)` | Multi-module relation omnibox backed by `7008` slots. |
| `8001` | `badge_status` | `VARCHAR(32)` | Colored read-only status badge bound to `picklist_id`. |
| `8002` | `json_display` | `JSON` | Syntax-highlighted read-only JSON payload viewer. |
| `8003` | `multi_image` | `JSON` | Multi-image gallery with thumbnails. |
| `8004` | `sla_countdown_badge` | `DATETIME` | Live SLA countdown badge with pause awareness. |
| `9001` | `star_rating` | `TINYINT UNSIGNED` | Interactive `1..5` star rating widget. |
