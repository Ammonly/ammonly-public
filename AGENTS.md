# Ammonly AI Builder Guide (`AGENTS.md`)

Welcome to **Ammonly**. This repository includes task-driven **Agent Skills** in `.agents/skills/` so your AI coding
assistant (Antigravity, Claude Code, Cursor, Windsurf, or Codex) can build custom modules, fields, workflows, PDF
printouts, CMS & E-Commerce layouts, and integrations directly for you without manual clicking in the administration UI.

---

## 1. Core Platform Architecture

Ammonly runs **3 built-in isolated application tiers** (declared in `config/tiers.php`, plus optional custom tiers
`id >= 4` with `INT UNSIGNED` `1:1` numeric table prefixes `t{tier_id}_`) inside a MariaDB / MySQL `utf8mb4` database:

| Tier Name | `tier_id` | Prefix | Purpose & Code Location |
| :--- | :---: | :---: | :--- |
| **`panel`** | `1` | `t1_` | Control plane, metadata, security, logs (`src/Modules/Panel/<Pack>/<Module>`). |
| **`workspace`** | `2` | `t2_` | ERP/CRM, sales, line items, support (`src/Modules/Workspace/<Pack>/<Module>`). |
| **`cms`** | `3` | `t3_` | Website, pages, forms, B2B/B2C store (`src/Modules/Cms/<Pack>/<Module>`). |
| *Custom* | `>= 4` | `t{id}_` | Custom portals & domain tiers (`config/tiers.php` or `extensions/<slug>/tiers/*/`). |

### Non-Negotiable Platform Conventions for Customizations
1. **Isolated Client Extension Directories (`extensions/custom/` & `extensions/release/`)**:
   - Place all permanent custom modules (`overlay/Modules/<Tier>/<Pack>/<Module>/`), independent page plugins
     (`overlay/Plugins/<Group>/<Plugin>/`), additive Core overlays (`Config/module.extend.php`,
     `Config/plugin.extend.php`), custom OpenAPI specs (`Config/api.php`), Twig view overrides (`resources/templates/`,
     `resources/themes/`), DI service overrides (`Config/di.php`), SQL overlays (`overlay/sql/<tier>/`), and custom
     assets (`public/assets/`) inside **`extensions/custom/`** — updates NEVER touch or overwrite `extensions/custom/`.
   - Place temporary workarounds awaiting the next official Ammonly release inside **`extensions/release/`** (mirroring
     the exact same structure) — Ammonly automatically archives and cleans `extensions/release/` upon a successful
     version upgrade so temporary fixes never shadow new upstream releases.
2. **Explicit `origin` Ownership & Natural-Key Sync (Zero Numeric ID Floors)**: Metadata catalog tables
   (`*_core_module_records`, `*_core_section_records`, `*_core_field_records`, `*_core_filter_records`,
   `*_core_picklist_records`, `*_core_picklist_value_records`) use standard `AUTO_INCREMENT` IDs and an explicit
   `origin` column (`'core' | 'extension' | 'custom'`). Mark custom metadata rows with `origin = 'custom'` (or omit
   hardcoded IDs and match by unique `name` / `field_key` / `value`) so platform updates never overwrite your
   customizations.
3. **Unified Record Lifecycle (`special_access`)**: Every entity table uses `special_access TINYINT UNSIGNED NOT NULL
   DEFAULT 1` (UIType `6010`, Picklist `80`: `1 = Available`, `0 = Blocked/Hidden`, `2 = Archived`, `3 = Deleted`).
   Never add custom `is_active` or `is_deleted` columns to entity record tables.
4. **Zero Migration Files**: Ammonly uses declarative base SQL schemas
   (`extensions/custom/overlay/Modules/<Tier>/<Pack>/<Module>/Infrastructure/Sql/*.sql` and
   `extensions/custom/overlay/sql/<tier>/*.sql`). Apply schema and metadata updates safely via CLI without losing data.
5. **API-First & Security**: Route mutations through `/api/v1/*` or `UniversalCrudService`, validate inputs via DTOs
   (`RequestValidationService`), and enforce capability checks via `PermissionGuard` (`canView`, `canAction`,
   `canRecord`).

---

## 2. Production CLI Commands (`bin/`)

Run these commands in the application root after creating or modifying modules, fields, templates, or translations:

```bash
# Scaffold a new custom Page Plugin or CRUD Module and validate all extension manifests:
php bin/yii make:plugin Commerce RoiCalculator --profiles=cms,workspace --shortcode
php bin/yii make:module workspace Operations FleetVehicles
php bin/yii extension:validate

# Check and apply declarative SQL table/column/index changes without dropping data:
php bin/yii system:update --check-schema
php bin/yii system:update --fix-schema

# Sync module/field/menu metadata across tiers and rebuild compiled metadata caches:
php bin/yii system:update --sync-metadata
php bin/clear-cache

# Execute scheduled tasks, database backups, health checks, and signed updates
# (note: `post-install-cleanup.php` removes `install.sh` and `bin/install`; use `bin/yii` equivalents afterwards):
php bin/cron --tier=workspace
php bin/backup-db
php bin/yii cluster:status
php bin/yii system:update <archive.zip> --force
php bin/install --status
```

---

## 3. Task-Driven Agent Skills (`.agents/skills/`)

Read the matching `SKILL.md` before executing any customization task:

1. **`add-module`** (`.agents/skills/add-module/SKILL.md`) — Build a complete new `crud`, `dynamic`, or `log` module
   with SQL tables, forms, DataGrid/Kanban/Calendar views, menu entry, and permissions.
2. **`customize-fields-and-picklists`** (`.agents/skills/customize-fields-and-picklists/SKILL.md`) — Add custom
   fields, sections, dictionary picklists, filters, and relations using all 55 built-in `UITypes` (`1001..9001`).
3. **`configure-roles-and-permissions`** (`.agents/skills/configure-roles-and-permissions/SKILL.md`) — Provision
   company departments, roles, CBAC permission profiles, field visibility rules, and MFA policies.
4. **`configure-cross-tier-sync`** (`.agents/skills/configure-cross-tier-sync/SKILL.md`) — Map and synchronize records
   and custom fields between `workspace` (`t2_`) and `cms` (`t3_`) via Panel (`t1_`).
5. **`build-workflow-automation`** (`.agents/skills/build-workflow-automation/SKILL.md`) — Automate business processes
   with declarative DAG workflows, triggers, notifications, and scheduled cron jobs.
6. **`customize-pdf-and-email-templates`** (`.agents/skills/customize-pdf-and-email-templates/SKILL.md`) — Create
   custom PDF printouts (invoices, quotes, service protocols) and transactional HTML email templates.
7. **`customize-cms-and-ecommerce`** (`.agents/skills/customize-cms-and-ecommerce/SKILL.md`) — Customize the Tier 3
   CMS website & B2B/B2C online store, layout widget positions (`PositionManager`), pages, blog, forms, and SEO.
8. **`add-api-and-integrations`** (`.agents/skills/add-api-and-integrations/SKILL.md`) — Connect external ERPs,
   couriers, payment gateways, webhooks, and custom `/api/v1/*` endpoints.
9. **`customize-translations-and-labels`** (`.agents/skills/customize-translations-and-labels/SKILL.md`) — Rename
   module and field terminology for a specific industry or add new language packs.
10. **`deploy-and-cluster-setup`** (`.agents/skills/deploy-and-cluster-setup/SKILL.md`) — Automate single-node or
    multi-node cluster installation, Docker/Nginx/TLS setup, backups, and signed updates.
