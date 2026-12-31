# Extending Ammonly — Custom Tiers, Overlays & Collision-Free Modules

Ammonly separates generic core engine upgrades (`origin = 'core'`) from organization- and partner-specific
customizations (`origin = 'custom' | 'extension'` under `extensions/<slug>/`) so signed platform updates apply cleanly
without merge conflicts, artificial numeric ID floors, or lost custom code.

---

## 1. Explicit `origin` Metadata Ownership & Natural-Key Sync (Zero Numeric ID Floors)

Declarative metadata catalog tables (`{prefix}core_module_records`, `core_section_records`, `core_field_records`,
`core_filter_records`, `core_picklist_records`, `core_picklist_value_records`, `core_uitype_records`, etc.) use standard
MariaDB `AUTO_INCREMENT` primary keys and an explicit `origin` ownership column:

| `origin` | Managed By | Upgrade Behavior (`MetadataCatalogSyncService`) |
| :--- | :--- | :--- |
| **`'core'`** | Ammonly release SQL | Reconciled by natural key (`name`, `(module_id, field_key)`, `value`). |
| **`'extension'`** | `extensions/<slug>/` | Protected from core overwrite; updated only by owning extension. |
| **`'custom'`** | `extensions/custom/` | Permanently preserved untouched across core schema/metadata updates. |

When authoring custom SQL overlays, either omit `id` (letting `AUTO_INCREMENT` allocate the next ID and resolving
parent IDs by natural `name` subquery) or set `origin = 'custom'` / `origin = 'extension'` explicitly on inserted
catalog rows.

---

## 2. Extension Directory Layout (`extensions/<slug>/`)

Keep all custom business logic, tier definitions, DI bindings, Twig overrides, and declarative SQL inside an isolated
extension package under `extensions/<slug>/` (never edit core files in `src/` or `profiles/` directly):

```text
extensions/<slug>/
├── Config/
│   ├── extension.php                       # Package tier scope (`['profiles' => ['workspace', 'panel']]`)
│   ├── di.php                              # Yii3 DI, RecordEventListenerRegistry & SyncTargetHandler bindings
│   ├── routes.php                          # Custom versioned /api/v1/* and web Route / Group definitions
│   └── api.php                             # Declarative custom OpenAPI 3.1 endpoints & API key scopes
├── overlay/
│   ├── Modules/<Tier>/<Pack>/<Module>/     # Custom modules (module.php) or additive Core overlays (module.extend.php)
│   ├── Plugins/<Group>/<Plugin>/           # Independent Page Plugins (plugin.php) or additive overlays (plugin.extend.php)
│   ├── resources/
│   │   ├── templates/                      # Scoped Twig overrides (including plugins/<key>/<variant>.twig)
│   │   └── translations/{en,pl}/           # Sharded translation packs (<400 lines per file)
│   └── sql/<tier>/01_*.sql                 # Additive DDL reconciled by DeclarativeSchemaSynchronizer
└── tiers/<custom-tier>/
    ├── install.php                         # Declarative Tier Profile Contract (INT UNSIGNED id >= 4, t{id}_)
    └── sql/
        ├── 01_schema.sql                   # Base tier tables (<prefix>mod_users_records, sessions, audit...)
        ├── 05_modules.sql                  # Tier module catalog registrations (origin = 'extension' | 'custom')
        └── 06_menu.sql                     # Navigation tree for the custom tier
```

---

## 3. Declarative Tier Profile Contract (`config/tiers.php` & `extensions/<slug>/tiers/<tier>/install.php`)

`TierRegistry` loads all built-in tiers from `config/tiers.php` (`1 = panel / t1_`, `2 = workspace / t2_`,
`3 = cms / t3_`) and merges any custom tier declared in `config/tiers.php` or
`extensions/*/tiers/*/install.php` (`INT UNSIGNED` `id >= 1`, unique slug, route, and `t{id}_` prefix — zero hardcoded
tier-count ceilings). To add a new isolated business tier (for example, a Vendor Portal at `/vendor` with `id = 4`,
table prefix `t4_`, and dedicated session cookie `ammonly_vendor_sess`), register it in `config/tiers.php` or create
`extensions/acme-portal/tiers/vendor/install.php`:

```php
<?php

declare(strict_types=1);

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'             => 4,                          // Unique INT UNSIGNED tier ID (1..3 built-in; any unused ID >= 4)
    'name'           => 'vendor',                   // Lowercase slug ([a-z][a-z0-9_-]*)
    'label'          => 'Supplier & Vendor Portal',
    'display_name'   => 'Vendor Portal',
    'icon'           => 'ti ti-truck-delivery',
    'route'          => '/vendor',                  // URL path prefix routed by Nginx / TierResolver
    'prefix'         => 't4_',                      // Unique SQL table prefix (defaults to 't' . $id . '_')
    'preset'         => 'workload',                 // Workload tier (never initiates upward calls to panel)
    'aliases'        => [],
    'capabilities'   => ['workload', 'company_isolation', 'impersonation_target'],
    'modules'        => ['dashboard', 'documents', 'rfq_bids', 'purchase_confirmations'],
    'description'    => 'Isolated B2B supplier onboarding, RFQ bidding, and delivery scheduling portal',
    'users_table'    => 't4_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 't4_mod_user_sessions',
    'session_cookie' => 'ammonly_vendor_sess',
    'sql_dir'        => 'extensions/acme-portal/tiers/vendor/sql',
    'post_install'   => [
        \App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook::class,
        \App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder::class,
    ],
];
```

After adding or updating an extension tier or overlay schema, reconcile the database and metadata non-destructively:

```bash
php bin/yii system:update --fix-schema
php bin/yii system:update --sync-metadata
php bin/clear-cache
```

---

## 4. Core Extension Seams (DI, Events, Sync & UITypes)

1. **Domain & Record Lifecycle Events (`RecordEventListenerRegistry`)**:
   Register custom PSR-14 listeners in `extensions/<slug>/Config/di.php` via `RecordEventListenerRegistry`
   (using `->addListener(InvoiceIssuedEvent::class, $callable)` or typed `__invoke` / `on*` subscriber objects;
   multiple extensions are aggregated automatically across HTTP, CLI, CRON, Queue, and Inbound Mail workers).
   In-transaction record lifecycle listeners execute **before** non-bypassable Core Audit listeners so the
   `FOR UPDATE` hash-chain lock window stays minimal (exceptions are deferred until after Core Audit executes,
   then rethrown to roll back the transaction), while post-commit domain events (such as `InvoiceIssuedEvent`)
   fire after the database transaction commits. Global registrations persist across worker requests and are never
   wiped by `RuntimeMemoryCleaner`. Schedule external network side effects via
   `SqlTransactionManager::scheduleAfterCommit()`.
2. **Cross-Tier Synchronization (`SyncTargetHandlerInterface`)**:
   Tag or bind custom `SyncTargetHandlerInterface` implementations under `'sync.extension_handlers'` in DI
   (multiple extensions are aggregated automatically). Always preserve unidirectional `Panel -> Workload Tiers`
   orchestration (`panel` pulls outboxes or pushes downward via signed `/api/v1/{tier}/system/*` endpoints;
   workload tiers never query foreign prefixes directly).
3. **Custom Field Archetypes (`55` Built-In `UITypes`, `UiTypeRegistry` & `UiTypeProviderManifestInterface`)**:
   Beyond the `55` built-in `UITypes` (`UiTypeId` `1001..9001`), register custom UiTypes using unique machine `name`
   identity (`AUTO_INCREMENT` primary keys in `*_core_uitype_records` protected via `origin = 'extension' | 'custom'`
   and `owner_module` ownership protection): declare metadata in the module manifest
   (`UiTypeProviderManifestInterface::getUiTypes()`) and register
   the runtime `UiTypeDefinitionInterface` under `'engine.uitype_definitions'` in `Config/di.php` (aggregated across
   extensions and built from the DI container). DB-only custom UiTypes without a registered validator fail closed
   at validation time. Form templates are resolved via `uitype_form_template(field)`; search template resolution
   (`uitype_search_template`) is currently exposed as a Twig helper only and is not yet wired into grid filters.
   `DefaultTransformersFactory::registerCustomTransformer()` remains as a legacy transformer-only helper.
4. **Scheduled Cron & Queue Tasks (`CronTaskInterface`)**:
   `bin/cron`, `cron:run`, and `queue:run` build a tier-scoped CLI DI container from module and extension
   `Config/di.php` files. Tasks with required constructor dependencies MUST be registered there (for example
   `MyTask::class => static fn(\PDO $pdo): MyTask => new MyTask($pdo)`); unregistered tasks are instantiated only
   when all constructor parameters are optional, otherwise the job fails with an explicit error.
5. **Custom Web & `/api/v1/*` Routes (`extensions/<slug>/Config/routes.php`)**:
   Return a list of `Yiisoft\Router\Route` / `Group` objects (with unique `->name(...)` identifiers across core and
   extensions) loaded in `release` -> `<slug>` -> `custom` cascade order:
   - **Tier Scoping & CMS Guest-Plane Safety**: Package-level `Config/di.php` and `Config/routes.php` MUST declare
     `Config/extension.php` (or module-level `Config/module.php`) returning a non-empty `['profiles' => ['workspace']]`
     list (discovery fails closed on all tiers, including `cms`, when missing or empty), and attach
     `AuthenticatedOnlyMiddleware::class` to private web routes so administrative endpoints are never exposed to
     guests on `cms`.
   - **Controllers, OpenAPI (`Config/api.php`) & Public Webhooks**: Register custom controllers in `Config/di.php`
     (classes under `App\Modules\*`, `App\Plugins\*`, or `App\Custom\*`). To register custom `/api/v1/*` routes in the
     compiled OpenAPI 3.1 specification and enforce Bearer API key `scopes` + tier guards automatically, declare them
     in `extensions/<slug>/Config/api.php` (or module-level `Config/api.php`) returning a list of endpoint specs
     (`method_code`, `http_method`, `route_pattern`, `module_name`, `required_scope`, `allowed_tiers`), loaded by
     `ExtensionApiMethodRegistrar`. Inbound partner webhooks without API tokens run on `/api/v1/integrations/<slug>`
     (`64 KB` Guest-plane cap) only when allowlisted in `security.public_integration_webhook_paths`.
6. **Extension Runner API (`extensions/<slug>/extension.php` & `WorkspaceExtensionBridge`)**:
   Each extension directory may provide `extension.php` returning an array with optional keys:
   `runner_class` (FQCN implementing static hook methods), `config_file`, `cli_script`, and `auto_overlay` (bool).
   Extensions load in cascade order (`release` -> alphabetical `<slug>` -> `custom`). Supported static hooks:
   - `getRecordStateLockPolicies(?PDO $pdo, string $tablePrefix): list<RecordStateLockPolicyInterface>` —
     **fail-closed** (exceptions abort bootstrap instead of dropping lock policies).
   - `getSecurityFallbackProvider(): ?object` — **fail-closed** (exceptions propagate).
   - `getRecordLifecycleHooks(PDO $pdo, string $tablePrefix): list<RecordLifecycleHookInterface>`
   - `getDomainActionHandlers(?PDO $pdo, string $prefix, ?UniversalCrudServiceInterface $crud, ?PermissionGuard $guard)`
     — returns `list<DomainActionHandlerInterface>`
   - `getWidgetRenderers(PDO $pdo, string $tablePrefix): list<WidgetRendererInterface>`
   - `getRouteDispatchers(BootstrapRouteDispatcher $d): list<ModuleRouteDispatcherInterface>`
   - `getConsoleCommands(): list<Command>`
   - `getAnalyticalReports(string $rootDir, string $tierName, string $tablePrefix): list<mixed>`
   - `getMigrationSourcePlugins(PDO $targetPdo, string $rootDir): list<ExternalMigrationPluginInterface>`
   Non-security hooks log exceptions via `error_log()` and continue loading remaining extensions.
7. **Independent Page Plugins (`Plugins/<Group>/<Plugin>/`) & Additive `.extend.php` Overlays**:
   - **Independent Plugin Architecture**: Page and layout plugins are decoupled from CRUD modules and live in
     `src/Plugins/<Group>/<Plugin>/` (`origin = 'core'`) or `extensions/<slug>/overlay/Plugins/<Group>/<Plugin>/`
     (`origin = 'custom' | 'extension'`). Each package declares `Config/plugin.php` (mandatory non-empty `profiles`
     for non-core origins, `key`, `block_class`, `variants`, `cache` with `vary_by`, `parameters` backed by `UITypes`
     + optional `params_dto`, `shortcode`, and on-demand `assets`), pure Twig views in `Resources/views/<variant>.twig`
     (overridable via `extensions/custom/resources/templates/plugins/<key>/<variant>.twig`), and optional `Config/di.php`
     / `Config/routes.php` / `Resources/translations/{en,pl}/`.
   - **Additive Overlays (`Config/plugin.extend.php` & `Config/module.extend.php`)**: To add custom parameters, Twig
     variants, on-demand CSS/JS assets, actions, or `90_custom_*.sql` columns to an existing Core plugin or Core module
     **without** copying PHP classes or shadowing base `01..05_*.sql` datasets, place `Config/plugin.extend.php` or
     `Config/module.extend.php` inside the matching `extensions/custom/overlay/{Plugins,Modules}/...` directory.
8. **Scaffolding CLI, Validation & Emergency Safe-Mode (`AMMONLY_EXTENSION_SAFE_MODE=1`)**:
   - Scaffold and validate custom plugins, modules, and API declarations via CLI:
     ```bash
     php bin/yii make:plugin Commerce RoiCalculator --profiles=cms,workspace --shortcode
     php bin/yii make:module workspace Sales Warranties
     php bin/yii extension:validate
     ```
   - Set `AMMONLY_EXTENSION_SAFE_MODE=1` in the environment to temporarily bypass `extensions/custom/` and third-party
     extension overlays (while preserving official `extensions/release/` hotfixes) for administrative recovery.
9. **AI Builder Playbooks**:
   See `AGENTS.md` and `.agents/skills/*/SKILL.md` for step-by-step templates covering modules, independent page
   plugins, fields, CBAC profiles, workflows, PDF/email templates, CMS & E-Commerce blocks, and cluster deployment.
