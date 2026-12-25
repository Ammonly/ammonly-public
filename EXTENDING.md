# Extending Ammonly — Custom Tiers, Overlays & Collision-Free Modules

Ammonly separates generic core engine upgrades (`IDs 1..9999`) from organization- and partner-specific customizations
(`IDs >= 10000` under `extensions/<slug>/`) so signed platform updates apply cleanly without merge conflicts or lost
custom code.

---

## 1. Reserved Metadata ID Floors (`>= 10000`)

Core releases reserve lower primary-key ranges across all declarative metadata tables. Custom modules, extension
overlays, and visual builder artifacts MUST allocate IDs at or above the collision-free floors below:

| Metadata Catalog Table (`{prefix}*`) | Core Reserved Range | Custom / Extension Floor (`AUTO_INCREMENT`) |
| :--- | :--- | :--- |
| `core_module_records` | `1 .. 9,999` | **`>= 10,000`** |
| `core_filter_records` | `1 .. 9,999` | **`>= 10,000`** |
| `core_tag_records` | `1 .. 9,999` | **`>= 10,000`** |
| `core_uitype_records` | `1 .. 9,999` | **`>= 10,000`** |
| `core_field_records` | `1 .. 49,999` | **`>= 50,000`** |
| `core_tag_value_records` | `1 .. 99,999` | **`>= 100,000`** |
| `core_section_records` | `1 .. 999,999` | **`>= 1,000,000`** |
| `core_picklist_records` | `1 .. 999,999` | **`>= 1,000,000`** |
| `core_picklist_value_records` | `1 .. 99,999,999` | **`>= 100,000,000`** |

---

## 2. Extension Directory Layout (`extensions/<slug>/`)

Keep all custom business logic, tier definitions, DI bindings, Twig overrides, and declarative SQL inside an isolated
extension package under `extensions/<slug>/` (never edit core files in `src/` or `profiles/` directly):

```text
extensions/<slug>/
├── Config/
│   ├── extension.php               # Required package-level tier scope (`['profiles' => ['crm', 'panel']]`)
│   ├── di.php                      # Yii3 DI definitions, RecordEventListenerRegistry & SyncTargetHandler bindings
│   └── routes.php                  # Custom versioned /api/v1/* and web Route / Group definitions
├── overlay/
│   ├── Modules/<Domain>/<Module>/  # Custom CRUD/Dynamic modules (Config/module.php + Infrastructure/Sql/*.sql)
│   ├── resources/
│   │   ├── templates/              # Scoped Twig template overrides resolved before core templates
│   │   └── translations/{en,pl}/   # Sharded translation packs (<400 lines per file)
│   └── sql/<tier>/01_*.sql         # Additive declarative DDL reconciled by DeclarativeSchemaSynchronizer
└── tiers/<custom-tier>/
    ├── install.php                 # Declarative Tier Profile Contract for Tier 5..N
    └── sql/
        ├── 01_schema.sql           # Base tier tables (<prefix>_mod_users_records, sessions, audit...)
        ├── 05_modules.sql          # Tier module catalog registrations (>= 10000)
        └── 06_menu.sql             # Navigation tree for the custom tier
```

---

## 3. Declarative Tier Profile Contract (`Tier 5..N`)

`TierRegistry` automatically discovers both built-in tiers (`profiles/*/install.php`) and extension tiers
(`extensions/*/tiers/*/install.php`). To add a new isolated business tier (for example, a Vendor Portal at `/vendor`
with table prefix `v_` and dedicated session cookie `ammonly_vendor_sess`), create
`extensions/acme-portal/tiers/vendor/install.php`:

```php
<?php

declare(strict_types=1);

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'             => 10,                         // Unique integer tier ID (>= 5; 1..4 are built-in)
    'name'           => 'vendor',                   // Lowercase slug ([a-z][a-z0-9_-]*)
    'label'          => 'Supplier & Vendor Portal',
    'display_name'   => 'Vendor Portal',
    'icon'           => 'ti ti-truck-delivery',
    'route'          => '/vendor',                  // URL path prefix routed by Nginx / TierResolver
    'prefix'         => 'v_',                       // Unique SQL table prefix (<prefix>mod_*, <prefix>core_*)
    'preset'         => 'workload',                 // Workload tier (never initiates upward calls to panel)
    'aliases'        => [],
    'capabilities'   => ['workload', 'impersonation_target'],
    'modules'        => ['dashboard', 'documents', 'rfq_bids', 'purchase_confirmations'],
    'description'    => 'Isolated B2B supplier onboarding, RFQ bidding, and delivery scheduling portal',
    'users_table'    => 'v_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 'v_mod_user_sessions',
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
3. **Custom Field Archetypes (`54` Built-In `UITypes`, `UiTypeRegistry` & `UiTypeProviderManifestInterface`)**:
   Beyond the `54` built-in `UITypes` (`1001..9001`), register custom UiTypes using unique machine `name` identity
   (surrogate primary keys in `*_core_uitype_records` are allocated at `>= 10,000` with `owner_module` ownership
   protection): declare metadata in the module manifest (`UiTypeProviderManifestInterface::getUiTypes()`) and register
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
   - **Tier Scoping & Storefront Safety**: Package-level `Config/di.php` and `Config/routes.php` MUST declare
     `Config/extension.php` (or module-level `Config/module.php`) returning a non-empty `['profiles' => ['crm']]`
     list (discovery fails closed on all tiers, including `shop`, when missing or empty), and attach
     `AuthenticatedOnlyMiddleware::class` to private web routes so administrative endpoints are never exposed to
     guests on `shop`.
   - **Controllers & Public Webhooks**: Register custom controllers in `Config/di.php` (especially classes under
     `App\Modules\*`; standalone controllers may also use `App\Custom\*`). Inbound partner webhooks without API tokens
     run on `/api/v1/integrations/<slug>` (`64 KB` Guest-plane cap) only when explicitly allowlisted in
     `security.public_integration_webhook_paths` (extension handlers remain responsible for HMAC/signature checks;
     dynamic extension `/api/v1/*` routes do not mutate the compiled core `ApiMethodCatalog` OpenAPI spec).
6. **Extension Runner API (`extensions/<slug>/extension.php` & `WorkspaceExtensionBridge`)**:
   Each extension directory may provide `extension.php` returning an array with optional keys:
   `runner_class` (FQCN implementing static hook methods), `config_file`, `cli_script`, and `auto_overlay` (bool).
   Extensions load in cascade order (`release` -> alphabetical `<slug>` -> `custom`). Supported static hooks:
   - `getRecordStateLockPolicies(?PDO $pdo, string $tablePrefix): list<RecordStateLockPolicyInterface>` —
     **fail-closed** (exceptions abort bootstrap instead of dropping lock policies).
   - `getSecurityFallbackProvider(): ?object` — **fail-closed** (exceptions propagate).
   - `getRecordLifecycleHooks(PDO $pdo, string $tablePrefix): list<RecordLifecycleHookInterface>`
   - `getDomainActionHandlers(?PDO $pdo, string $tablePrefix, ?UniversalCrudServiceInterface $crud, ?PermissionGuard $guard)`
     — returns `list<DomainActionHandlerInterface>`
   - `getWidgetRenderers(PDO $pdo, string $tablePrefix): list<WidgetRendererInterface>`
   - `getRouteDispatchers(BootstrapRouteDispatcher $d): list<ModuleRouteDispatcherInterface>`
   - `getConsoleCommands(): list<Command>`
   - `getAnalyticalReports(string $rootDir, string $tierName, string $tablePrefix): list<mixed>`
   - `getMigrationSourcePlugins(PDO $targetPdo, string $rootDir): list<ExternalMigrationPluginInterface>`
   Non-security hooks log exceptions via `error_log()` and continue loading remaining extensions.
7. **AI Builder Playbooks**:
   See `AGENTS.md` and `.agents/skills/*/SKILL.md` for step-by-step templates covering modules, fields, CBAC profiles,
   workflows, PDF/email templates, storefront blocks, and cluster deployment.
