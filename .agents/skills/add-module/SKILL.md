---
name: add-module
description: >-
  Step-by-step playbook for building and registering a complete new CRUD, dynamic, or log module in Ammonly.
---

# Build & Register a New Module (`add-module`)

Use this playbook when the user asks to create a new business module (e.g., Fleet Management, Equipment Registry,
Project Milestones, Warranties) without clicking through the UI.

---

## 1. Choose Tier, Safe IDs (`>= 10000`), and Archetype

1. **Target Tier & Protected Extension Folder (`extensions/custom/`)**:
   Always place custom modules inside `extensions/custom/overlay/Modules/` so platform updates never overwrite or mix
   with core code:
   - `crm` (`tier_id = 3`, prefix `c_`): `extensions/custom/overlay/Modules/User/<PascalName>/`
   - `helpdesk` (`tier_id = 2`, prefix `h_`): `extensions/custom/overlay/Modules/Helpdesk/<PascalName>/` (`company_id`)
   - `panel` (`tier_id = 1`, prefix `p_`): `extensions/custom/overlay/Modules/Admin/<PascalName>/`
   - `shop` (`tier_id = 4`, prefix `s_`): `extensions/custom/overlay/Modules/Shop/<PascalName>/`
2. **Reserve Non-Colliding IDs (`>= 10000`)**:
   Inspect `p_core_module_records`, `p_core_section_records`, `p_core_field_records`, `p_core_filter_records`, and
   `<prefix>core_menu_records` to pick unused IDs `>= 10000` (e.g., `module_id = 10010`, sections `10010..10011`,
   fields `10100..10120`, default filter `10010`).
3. **Module Archetype**:
   - `crud`: Standard business entity backed by `<prefix>mod_<slug>_records` (supports DataGrid, Kanban, Calendar, API).
   - `log`: Append-only audit/telemetry table (`has_create = 0`, read-only inspection).
   - `dynamic`: Custom dashboard/board controller with `table_name = NULL`.

---

## 2. Create Module Directory & `Config/module.php`

Create `extensions/custom/overlay/Modules/User/<PascalName>/Config/module.php` (example for `fleet_vehicles` in `crm`):

```php
<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'fleet_vehicles',
    'label' => 'Fleet Vehicles',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => 'c_mod_fleet_vehicles_records',
    'table_alias' => 'fv',
    'route_url' => '/fleet-vehicles',
    'api_endpoint' => '/htmx/engine/fleet_vehicles/list',
    'icon_class' => 'bi bi-truck',
    'description' => 'Company vehicle fleet, inspections, and mileage registry',
    'tier' => 'crm',
    'allowed_profiles' => ['crm'],
    'prefix' => [
        'code' => 'FLT',
        'field_key' => 'vehicle_number',
        'pattern' => 'FLT/{YYYY}/{NR}',
        'leading_zeros' => 4,
    ],
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => 'bi bi-people',
        'sort_order' => 95,
        'label' => 'Fleet Vehicles',
        'icon' => 'bi bi-truck',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access fleet vehicles module',
        'create' => 'Create fleet vehicle',
        'edit' => 'Edit fleet vehicle',
        'delete' => 'Archive or delete fleet vehicle',
    ],
    'settings' => [],
    'cron' => [],
];
```

---

## 3. Author Declarative SQL Files (`Infrastructure/Sql/`)

Place SQL files inside `extensions/custom/overlay/Modules/User/<PascalName>/Infrastructure/Sql/`:

### `01_schema.sql` — Physical Entity Table
Every `crud` table MUST include `id`, `special_access`, `owner`, `created_by`, `created_at`, and `updated_at`:

```sql
-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `c_mod_fleet_vehicles_records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_number` VARCHAR(64) DEFAULT NULL,
    `name` VARCHAR(255) NOT NULL,
    `plate_number` VARCHAR(32) NOT NULL,
    `company_id` INT UNSIGNED DEFAULT NULL,
    `inspection_due_date` DATE DEFAULT NULL,
    `net_value` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `status` VARCHAR(64) NOT NULL DEFAULT 'active',
    `notes` TEXT DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `owner` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_fv_access_status_created` (`special_access`, `status`, `created_at`),
    KEY `idx_fv_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### `02_metadata.sql` — Module, Sections, Fields, Default Filter & Menu
Register metadata in `p_core_*` (control plane catalog; automatically synchronized to the target tier):

1. **Module Row (`p_core_module_records`)**:
   Insert `(10010, 'crud', 'fleet_vehicles', 3, 'crm', 'crm.fleet_vehicles', 1, 'Fleet Vehicles', '/fleet-vehicles',
   '/htmx/engine/fleet_vehicles/list', 'bi bi-truck', '1.0.0', 1, 1, 1, 'list', 'Fleet registry',
   'c_mod_fleet_vehicles_records', 'fv', 'id', '[3]', 1, 1)` (enable `has_kanban = 1` or `has_calendar = 1` if needed).
2. **Sections (`p_core_section_records`)**:
   Create at least one business section (e.g., `10010` `'Basic Information'`) and one system section (`10011`
   `'System Information'`).
3. **Fields (`p_core_field_records`)**:
   Register business columns (`vehicle_number` UIType `1005`, `name` `1001`, `plate_number` `1001`, `company_id` `7002`
   pointing to `c_mod_companies_records`, `inspection_due_date` `4001`, `net_value` `3001`, `status` `6001`) plus system
   fields (`special_access` `6010` with `picklist_id = 80`, `owner` `7004`, `created_at` `4002`, `updated_at` `4002`).
   See `customize-fields-and-picklists` for all UIType codes.
4. **Default Filter (`p_core_filter_records`)**:
   Insert default filter `10010` (`is_default = 1`, `columns_json = '["vehicle_number","name","status"]'`)
   so the DataGrid renders columns immediately.
5. **Navigation Menu (`c_core_menu_records`) & Access Grant (`c_core_access_modules`)**:
   Insert menu item (`id = 10010`, `route_url = '/fleet-vehicles'`) and grant baseline profile access in
   `c_core_access_modules` (`access_view = 1, access_create = 1, access_edit = 1, access_delete = 1`).

---

## 4. Activate the Module Live via CLI

No custom controller code is needed for standard `crud` modules — `CentralEngineWebController` and
`CentralEngineApiController` (`/api/v1/engine/fleet_vehicles`) serve Web, HTMX, Kanban, Calendar, and REST API
automatically! Run:

```bash
php bin/yii system:update --fix-schema
php bin/yii system:update --sync-metadata
php bin/clear-cache
```

Verify by opening `/crm/fleet-vehicles` (or querying `GET /crm/api/v1/engine/fleet_vehicles`).
