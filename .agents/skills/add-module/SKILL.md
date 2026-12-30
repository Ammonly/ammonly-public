---
name: add-module
description: >-
  Step-by-step playbook for building and registering a complete new CRUD, dynamic, or log module in Ammonly.
---

# Build & Register a New Module (`add-module`)

Use this playbook when the user asks to create a new business module (e.g., Fleet Management, Equipment Registry,
Project Milestones, Warranties) without clicking through the UI.

---

## 1. Choose Tier, Pack, `origin = 'custom'` Ownership, and Archetype

1. **Target Tier & 3-Level Protected Extension Folder (`extensions/custom/overlay/Modules/<Tier>/<Pack>/<Module>/`)**:
   Always place custom modules inside `extensions/custom/overlay/Modules/` using the 3-level `<Tier>/<Pack>/<Module>`
   layout so platform updates never overwrite or mix with core code:
   - `workspace` (`tier_id = 2`, prefix `t2_`): `extensions/custom/overlay/Modules/Workspace/<Pack>/<PascalName>/`
     (e.g., `Sales`, `Directory`, `Catalog`, `Projects`, `Accounting`, `Support`, `Desk`, or a custom `<Pack>`)
   - `panel` (`tier_id = 1`, prefix `t1_`): `extensions/custom/overlay/Modules/Panel/<Pack>/<PascalName>/`
   - `cms` (`tier_id = 3`, prefix `t3_`): `extensions/custom/overlay/Modules/Cms/<Pack>/<PascalName>/`
2. **Explicit `origin = 'custom'` Ownership (Zero Numeric ID Floors)**:
   Metadata catalog tables (`t1_core_module_records`, `t1_core_section_records`, `t1_core_field_records`,
   `t1_core_filter_records`, `<prefix>core_menu_records`) use standard `AUTO_INCREMENT` primary keys and logical
   natural-key matching (`name`, `(module_id, field_key)`). Set `origin = 'custom'` on custom catalog rows (or resolve
   parent `module_id` / `section_id` by natural `name`) so platform updates never overwrite your module.
3. **Module Archetype**:
   - `crud`: Standard business entity backed by `<prefix>mod_<slug>_records` (supports DataGrid, Kanban, Calendar,
     optional document `LineItems` via `has_line_items = 1`, and REST API).
   - `log`: Append-only audit/telemetry table (`has_create = 0`, read-only inspection).
   - `dynamic`: Custom dashboard/board controller with `table_name = NULL`.

---

## 2. Create Module Directory & `Config/module.php`

Create `extensions/custom/overlay/Modules/Workspace/Operations/FleetVehicles/Config/module.php` (example for
`fleet_vehicles` in `workspace`):

```php
<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'fleet_vehicles',
    'origin' => 'custom',
    'label' => 'Fleet Vehicles',
    'type' => 'crud',
    'pack' => 'Operations',
    'version' => '1.0.0',
    'table_name' => 't2_mod_fleet_vehicles_records',
    'table_alias' => 'fv',
    'route_url' => '/fleet-vehicles',
    'api_endpoint' => '/htmx/engine/fleet_vehicles/list',
    'icon_class' => 'bi bi-truck',
    'description' => 'Company vehicle fleet, inspections, and mileage registry',
    'tier' => 'workspace',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 0,
    'prefix' => [
        'code' => 'FLT',
        'field_key' => 'vehicle_number',
        'pattern' => 'FLT/{YYYY}/{NR}',
        'leading_zeros' => 4,
    ],
    'menu' => [
        'parent' => 'operations',
        'parent_label' => 'Operations',
        'parent_icon' => 'bi bi-truck',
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

Place SQL files inside `extensions/custom/overlay/Modules/Workspace/Operations/FleetVehicles/Infrastructure/Sql/`:

### `01_schema.sql` — Physical Entity Table
Every `crud` table MUST include `id`, `special_access`, `owner`, `created_by`, `created_at`, and `updated_at` (keep
optional cross-pack foreign ID columns indexed as `INT UNSIGNED` without cross-pack `FOREIGN KEY` constraints):

```sql
-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_fleet_vehicles_records` (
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
Register metadata in `t1_core_*` (control plane catalog; automatically synchronized to the target tier):

1. **Module Row (`t1_core_module_records`)**:
   Insert the module row with `origin = 'custom'`, `type = 'crud'`, `name = 'fleet_vehicles'`, `tier_id = 2`,
   `tier = 'workspace'`, `label = 'Fleet Vehicles'`, `route_url = '/fleet-vehicles'`,
   `table_name = 't2_mod_fleet_vehicles_records'`, `table_alias = 'fv'` (letting `AUTO_INCREMENT` assign `id`, and
   enabling `has_kanban = 1`, `has_calendar = 1`, or `has_line_items = 1` if needed).
2. **Sections (`t1_core_section_records`)**:
   Create at least one business section (`'Basic Information'`, `origin = 'custom'`) and one system section
   (`'System Information'`, `origin = 'custom'`), resolving `module_id` via `(SELECT id FROM t1_core_module_records
   WHERE name = 'fleet_vehicles')`.
3. **Fields (`t1_core_field_records`)**:
   Register business columns (`origin = 'custom'`: `vehicle_number` UIType `1005`, `name` `1001`, `plate_number` `1001`,
   `company_id` `7002` pointing to `t2_mod_companies_records`, `inspection_due_date` `4001`, `net_value` `3001`,
   `status` `6001`) plus system fields (`special_access` `6010` with `picklist_id = 80`, `owner` `7004`, `created_at`
   `4002`, `updated_at` `4002`). See `customize-fields-and-picklists` for all `UiTypeId` codes.
4. **Default Filter (`t1_core_filter_records`)**:
   Insert a default filter (`origin = 'custom'`, `is_default = 1`,
   `columns_json = '["vehicle_number","name","status"]'`) so the DataGrid renders columns immediately.
5. **Navigation Menu (`t2_core_menu_records`) & Access Grant (`t2_core_access_modules`)**:
   Insert the menu item (`origin = 'custom'`, `route_url = '/fleet-vehicles'`) and grant baseline profile access in
   `t2_core_access_modules` (`access_view = 1, access_create = 1, access_edit = 1, access_delete = 1`).

---

## 4. Extending an Existing Core Module Additively (`Config/module.extend.php`)

To add custom actions, cron tasks, settings, or on-demand CSS/JS assets (`'assets' => ['scripts' => [...],
'styles' => [...], 'shell_scripts' => [...]]`) and extra SQL (`Infrastructure/Sql/90_custom_fields.sql`) to an existing
Core module **without** copying or shadowing its base `Config/module.php` and `01..05_*.sql` dataset, create
`extensions/custom/overlay/Modules/<Tier>/<Pack>/<CoreModule>/Config/module.extend.php`:

```php
<?php

declare(strict_types=1);

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'invoices',
    'profiles' => ['workspace'],
    'assets' => [
        'scripts' => ['js/invoice-margin-badge.js'],
    ],
];
```

---

## 5. Scaffold, Validate & Activate Live via CLI

You can scaffold a complete `origin = 'custom'` module skeleton and validate all extension manifests automatically:

```bash
php bin/yii make:module workspace Operations FleetVehicles
php bin/yii extension:validate
```

No custom controller code is needed for standard `crud` modules — `CentralEngineWebController` and
`CentralEngineApiController` (`/api/v1/engine/fleet_vehicles`) serve Web, HTMX, Kanban, Calendar, and REST API
automatically! Run:

```bash
php bin/yii system:update --fix-schema
php bin/yii system:update --sync-metadata
php bin/clear-cache
```

Verify by opening `/workspace/fleet-vehicles` (or querying `GET /workspace/api/v1/engine/fleet_vehicles`).
