---
name: configure-roles-and-permissions
description: >-
  Configure organizational structure, roles, CBAC permission profiles, field visibility, and MFA policies via SQL/CLI.
---

# Configure Structure, Roles & CBAC Permissions (`configure-roles-and-permissions`)

Use this playbook when the user wants to set up company departments, job roles, access profiles, field-level
restrictions, or MFA step-up policies without toggling hundreds of checkboxes manually.

---

## 1. Ammonly 4-Pillar Capability-Based Authorization (CBAC)

Every tier (`t1_`, `t2_`, `t3_`, plus custom `t{id}_` tiers in `config/tiers.php`) evaluates permissions through
`PermissionGuard` across 5 levels:
1. **Module Access (`<prefix>core_access_modules`)**: `access_view`, `access_create`, `access_edit`, `access_delete`,
   `access_export`, `access_import` per `profile_id` and `module_id`.
2. **Record Ownership Scope (`record_scope`)**: Controls which rows a profile can read/modify (`all`, `department`,
   `subordinates`, `own`, or capability-driven `company_isolation` on client portal tiers).
3. **Field-Level Security (`<prefix>core_access_fields` / `core_sharing_field_policies`)**: Hides or makes sensitive
   fields (e.g., purchase margin, salary, VIP phone) read-only for specific profiles.
4. **Tools & Custom Actions (`<prefix>core_access_rules` / `<prefix>core_action_records`)**: Controls bulk tools, PDF
   generation, mass edit, workflow triggers, and custom buttons.
5. **Declarative Profile MFA (`<prefix>mod_access_records`)**: Enforces recent (`300s`) TOTP/WebAuthn step-up on login
   (`require_mfa = 1`) or sensitive mutations (`mfa_create`, `mfa_edit`, `mfa_delete`).

---

## 2. Defining Organizational Structure & Roles

Organizational units and hierarchy live in `<prefix>mod_structure_records` (tree structure via `parent_id`):
1. Insert root company / division nodes and child departments (`Sales`, `Support`, `Warehouse`, `Finance`) using
   standard `AUTO_INCREMENT` IDs (or update existing structure rows).
2. Assign users to departments and supervisor chains via `<prefix>mod_structure_memberships` so hierarchical record
   visibility (`subordinates` / `department`) resolves automatically.

---

## 3. Creating Complete Permission Profiles (`<prefix>mod_access_records`)

To create a ready-to-use permission profile (e.g., `Sales Representative` in `workspace`):

```sql
-- 1. Create the Access Profile in Workspace (t2_mod_access_records)
INSERT INTO `t2_mod_access_records`
(`name`, `description`, `require_mfa`, `mfa_create`, `mfa_edit`, `mfa_delete`,
 `special_access`, `created_by`, `owner`)
VALUES
('Sales Representative', 'Standard B2B sales access to Workspace deals, companies, and quotes',
 0, 0, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `description` = VALUES(`description`), `mfa_delete` = VALUES(`mfa_delete`);

SET @sales_profile_id := (SELECT `id` FROM `t2_mod_access_records` WHERE `name` = 'Sales Representative' LIMIT 1);

-- 2. Grant Module Capabilities (t2_core_access_modules)
INSERT INTO `t2_core_access_modules`
(`profile_id`, `module_id`, `access_view`, `access_create`, `access_edit`, `access_delete`)
VALUES
(@sales_profile_id, 39, 1, 1, 1, 0), -- Companies: view, create, edit (no delete)
(@sales_profile_id, 38, 1, 1, 1, 0), -- Contacts: view, create, edit (no delete)
(@sales_profile_id, 66, 1, 1, 1, 0)  -- Quotes
ON DUPLICATE KEY UPDATE
    `access_view` = VALUES(`access_view`),
    `access_create` = VALUES(`access_create`),
    `access_edit` = VALUES(`access_edit`),
    `access_delete` = VALUES(`access_delete`);
```
*(Check exact `module_id` values in `profiles/workspace/sql/05_modules.sql` before inserting.)*

---

## 4. Binding Users & Clearing Permission Caches

1. Link users in `<prefix>mod_users_records` (or profile assignment table) to the target `profile_id`.
2. Note on Declarative MFA: if you enable `mfa_delete = 1` or `require_mfa = 1` on a profile, users assigned to that
   profile must enroll a TOTP authenticator or passkey; unenrolled users fail closed with HTTP `403` on protected
   actions.
3. Always purge compiled permission caches after modifying access tables:
   ```bash
   php bin/clear-cache
   ```
