# Changelog

All notable changes to the **Ammonly** platform are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [0.0.8] - 2026-12-04 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.8`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.8.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.7-to-0.0.8.zip` (+ `.sig`) for upgrading existing `0.0.7` preview instances.

### Added
- **4-Tier `head-scripts` / `body-start` Layout Slots & Turnkey `GoogleTagPluginBlock` (`Core\Analytics`)**: Added
  `<head>`-safe `head-scripts` and `body-start` layout positions across `shop`, `tabler`, and `wcag` shells,
  `HeadScriptPluginNormalizer`, `GoogleTagConfig`, `GoogleTagConfigResolver`, `SqlTierGoogleTagSettingsProvider`,
  `GoogleTagPluginBlock`, per-request `CspNonceManager` dynamic `connect-src` / Trusted Types collectors, and Google
  Consent Mode v2 synchronization.
- **Multi-Tier CMS TOC Navigator, Contextual Back/Prev-Next Navigation & `FAQPage` JSON-LD**: Added progressive
  CSP-safe `cms-toc-navigator.js` (Full Article vs Section `1/N` mode, `hidden="until-found"`, `beforematch`,
  ScrollSpy, and docked mobile bar), `article_toc` and `article_prev_next` plugin blocks, contextual Back navigation
  with `history.back()` anti-loop protection, `InlineFaqSchemaExtractor`, and `max-snippet` directives across tiers.
- **Unified `SiteIdentitySchemaBuilder` `@graph`, Neutral 4-Tier Identity Settings & Canonical `/llms.txt`**: Added
  `SiteIdentitySchemaBuilder` (`Organization` / `Brand`, `sameAs`, `WebSite` `SearchAction`, optional
  `SoftwareApplication`, and `Person` licensor) backed by empty-by-default 4-tier settings (`entity_role_type`,
  `contact_display_scope`, `seo_same_as_urls`, `seo_software_application_category`), plus canonical
  `CategoryHierarchyRouter` URLs in `/llms.txt` (`TierRobotsTxtResponder` and `ShopAiCommerceFeedFormatter`).

### Changed
- **4-Tier Core Web Vitals, `xxh128` Asset Cache-Busting, `shop-core.min.js` Bundling & Low-TTFB Caching**: Switched
  `YiiAssetManager` to 12-character `xxh128` content digests across all 4 tiers, enabled Nginx `gzip_types` and
  `expires 365d` (`immutable`) static caching, bundled 11 Storefront JS modules into `shop-core.min.js`, deferred
  `i18n-*.min.js` catalogs, gated `ai-copilot*.js` to authenticated customers and `cms-*.js` to CMS views in Shop,
  persisted version-addressed `/assets/theme-tokens/{tier}-{id}-{ver}.css` files, and added
  `StorefrontGlobalsCacheService` + `StorefrontGlobalsDiskCache`.
- **On-Page Heading Hierarchy (`H1 -> H2 -> H3`), `<title>` Budgets & Multilingual `hreflang` / `nofollow` Hygiene**:
  Eliminated pre-`<main>` mobile-drawer headings and `<h6>` footer jumps, added smart `<= 60`-character `<title>`
  brand suffix budgets across `shop`, `tabler`, and `wcag` layouts, wired mutual `hreflang` + OpenGraph/Twitter meta
  tags into `_tier_head_seo.twig`, and marked fallback `?lang=` switcher URLs with `rel="nofollow"`.

### Fixed
- **Tier-Scoped `FallbackPdoResolver` CLI Self-Test Credential Selection**: Updated
  `FallbackPdoResolver::resolveDefaultConnection()` to honor the active `AMMONLY_APP_PROFILE` via
  `InstallerConfigLoader::resolveTierDbConfig()` so `system:self-test --profile={helpdesk,crm,shop}` and post-update
  health probes connect under each tier's least-privilege `usr_{tier}` database account on multi-tier hosts.
- **Shop Picklist `#221` (`newsletter_category`) `1:1` Upgrade Parity**: Aligned
  `src/Modules/Shop/Newsletter/Infrastructure/Sql/03_picklists.sql` and `MetadataV006CatalogRepairer` with the
  canonical Panel dictionary colors and description so upgraded `0.0.7 -> 0.0.8` Shop catalogs match fresh `0.0.8`
  installations `1:1`.
- **Read-Only Docker Mount & PHP-FPM `umask 0027` Asset Persistence Guards**: Hardened `SafeDirectory`,
  `TierThemeTokensCssController`, `StorefrontThemeAssetController`, `StorefrontGlobalsDiskCache`,
  `JsTranslationCatalogBuilder`, `ModuleAssetPublisher`, and `FileOperationsService` to skip disk writes without
  `E_WARNING` on read-only workload mounts (`:ro`), enforce world-readable `0755`/`0644` static asset permissions for
  isolated `ammonly_ingress` containers, and probe `/assets/theme-tokens/` during `system:self-test`.
- **Docker Ingress Upgrade Reconciliation, Container `dm-verity` Parity & Same-Version Rebuild Re-Application**: Added
  `DockerGatewayConfigReconciler` to refresh `config/docker/nginx-gateway.generated.conf` during `system:update` while
  preserving tier domains and TLS paths, mounted `config`/`database`/`licenses` in `DockerStackTemplateGenerator`,
  exempted unmounted host-root distribution metadata in `FileIntegrityVerifierService` inside isolated containers, and
  updated `ManifestValidator` / `PreUpdateCheckService` to allow re-applying newer builds of the currently installed
  version (`epoch >= currentEpoch`) while blocking all version and epoch downgrades.

---

## [0.0.7] - 2026-12-03 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.7`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.7.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.6-to-0.0.7.zip` (+ `.sig`) for upgrading existing `0.0.6` preview instances.

### Added
- **Universal `1..N`-Language Storefront Association Router & `1:M` Product/Service Translations**: Added
  `StorefrontMultilingualRouteService` resolving localized CMS menus, categories, articles, products, services, and
  layout widgets via `association_key` across active tier languages (with `hreflang` alternates and localized
  sitemaps), plus `s_mod_product_translations_records` and `s_mod_service_translations_records` (`1:M` localized
  SKU marketing/SEO copy) with `/api/v1/shop/{products,services}/{id}/translations` OpenAPI 3.1 endpoints.
- **Configurable External Release Feed Widget Block (`release_feed`)**: Added `ReleaseFeedWidgetBlock`,
  `ReleaseFeedFetcherService`, and `ReleaseFeedParser` supporting `#80 Integrations` endpoints, `SsrfGuard` HTTPS
  IP-pinning, XXE-safe Atom/JSON manifest parsing, anti-stampede file caching with stale-while-error retention, and
  `badge`, `download_card`, and `compact_bar` Storefront widget layouts.
- **Category Bootstrap Icons (`icon_class`), `show_empty_categories` Toggle & KB Hero/Overlay Mounts**: Added
  `icon_class` (`UIType 6002`, `bi-*` allowlist) across all 4 tiers (`{p,h,c,s}_mod_categories_records`) and
  `/api/v1/shop/categories`, `show_empty_categories` widget filtering, localized Knowledge Base hero artwork and
  empty-leaf cards, and Docker `extensions/release` Storefront overlay mounts.

### Fixed
- **Signed Panel Access to Remote Tier Configuration Modules**: Updated `EngineModuleTierGuard`,
  `RemoteCrudAccessGuard`, `GridRequest`, and `TierAccessPolicy` to honor verified Panel `Ed25519` cluster requests
  to tier-hosted configuration modules (with isolated LRU keys and header/session/node-profile tier resolution)
  while keeping control-plane-only modules blocked on workload nodes.
- **Dynamic Tier-Aware `robots.txt` & Scoped Blog Subcategory/RSS Resolution**: Removed the static
  `public/robots.txt` file that shadowed dynamic routing so Panel, Helpdesk, and CRM enforce `Disallow: /` while
  Shop serves canonical `Sitemap:` directives; updated `CategoryTreeWalker` and `LatestArticlesWidgetBlock` to
  resolve flat category subtrees, deduplicate blog breadcrumbs, and scope blog RSS strictly to blog categories.

---

## [0.0.6] - 2026-12-03 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.6`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.6.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.5-to-0.0.6.zip` (+ `.sig`) for upgrading existing `0.0.5` preview instances.

### Added
- **Workspace Sidebar User Profile Header & Centered Profile Modal (`#modal-user-profiles`)**: Replaced static tier
  labels in `BrandIdentityPluginBlock` across Panel, Helpdesk, and CRM sidebars with the signed-in user's avatar, full
  name, primary role (`resolveProfileName()`), and a settings button opening a centered `#modal-user-profiles` dialog
  (`max-width: 640px`), retiring the duplicate right-topbar profile trigger.
- **Per-Tier Offline Maintenance Shield & Update-Safe Storefront Child Themes**: Added Joomla-style Offline Mode with
  `HTTP 503` + `Retry-After` responses, customizable maintenance copy, and HMAC-signed operator preview bypass cookies,
  plus cloning of Storefront child themes into update-safe `storage/templates/imported_<slug>/` directories.
- **One-Way Panel `MailServers` Synchronization (`Panel -> Tiers`)**: Propagated `#53 mail_servers` configurations one-
  way from Panel to CRM and Helpdesk tiers so shared IMAP/SMTP server definitions stay synchronized without upward SQL
  or HTTP calls.

### Changed
- **CRM 9-Section Navigation Taxonomy, `Virtual Desk` & 4-Tier Reputation/KSeF Governance**: Reorganized CRM sidebar
  navigation into 9 domain groups (**Virtual Desk**, **Companies & Contacts**, **Marketing**, **Sales**, **Execution**,
  **Support**, **Accounting**, **Products & Services**, and **Tools** — moving **Invoices** / **Purchase Invoices** to
  **Accounting** and **Sales Targets**, **Mailboxes**, **Map**, **Notifications**, **Comments**, and **Emails** to
  **Tools**, while keeping **Users** strictly in **Panel**); renamed `Workspace` to **Virtual Desk** across CRM and
  Helpdesk; shortened `#1063` to **KSeF Logs**; and consolidated `#58 Mail Reputation`, `#59 Mail Reputation Events`,
  and `#1063 KSeF Logs` under Panel-only 4-tier governance (`allowed_hosts = [1,2,3,4]`).

### Fixed
- **Enterprise Webmail Subdomain Routing, Active Tier-Prefix Isolation & Responsive 3-Pane Layout**: Resolved Webmail
  subdomain routing and `401` polling storms, bound `Mail` services strictly to the active tier prefix (`c_`/`h_`/`p_`),
  routed `/assets/theme-tokens.css` in `nginx-gateway.conf`, enforced RFC 6154 folder mapping and CBAC actions, and
  refined the responsive 3-pane Webmail workspace.
- **Storefront Footer Deduplication, Complete EN/PL Reputation i18n & `0.0.5 -> 0.0.6` Catalog Sync**: Removed duplicate
  `{{ store.contact_block }}` footer markup and hardcoded fallback text in Shop, completed EN/PL translations for Mail
  Reputation and `KSeF Logs`, and added `MetadataV006CatalogRepairer` for `1:1` `0.0.5 -> 0.0.6` catalog convergence.

---

## [0.0.5] - 2026-12-02 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.5`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.5.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.4-to-0.0.5.zip` (+ `.sig`) for upgrading existing `0.0.4` preview instances.

### Added
- **Cluster-Aware Signed Tier API Routing, Remote Updates Workspace & Distributed Cache Purge**: Introduced
  `ClusterAwareTierApiClient` and `RemoteTierUpdatesProxyService` so `/panel/system/updates` dynamically lists active
  and paired tiers from `p_core_tiers` (including custom `Tier 5..N`, excluding uninstalled tiers), fetches live
  readiness/versions/serials from remote cluster nodes via signed `Ed25519` API without fake fallback data, and purges
  remote caches via `POST /api/v1/system/cache/purge`.
- **5-Tier Extension Cascade, Release Overlay Lifecycle & Storefront Docs/Pricing Components**: Added deterministic
  5-tier extension resolution with `CoreModificationGuardService` integrity verification across upgrades; introduced
  documentation sidebar article tree navigation, accessible code-copy buttons, `pricing_matrix` storefront blocks, and
  configurable `subcategory_columns` (`1..4`) on `category_tree_hub` knowledge-base cards.

### Changed
- **API-First Multi-Server Isolation & Retirement of Cross-Tier `FallbackPdoResolver`**: Permanently retired cross-tier
  `FallbackPdoResolver` SQL shortcuts, introduced `LocalHostingTierResolver` so node cron jobs and post-update
  finalizers execute strictly against locally hosted `<prefix>` schemas, and routed Panel reconciliation tasks through
  `OneWayPanelSyncHubService` (`Panel -> Tiers`).
- **Parallel Release Packaging Pipeline & 16 GB Sandbox Tuning**: Upgraded `build_release.js`, `zip_writer.js`, and
  `release_migration_builder.js` with parallel preflight gates, content-addressable `--no-dev` Composer `vendor/`
  caching, multi-threaded `worker_threads` `DEFLATE`/`CRC32`/`SHA-256`, and zero-copy in-memory migration ZIP assembly.

### Fixed
- **Standalone Cluster Installer, `ControlPlaneMutationObserver` & Signed Gateway Routing**: Populated `api.php`
  `tier_domains` from standalone topology flags and merged `ALLOWED_DOMAINS` in `TrustedDomainService`; bound
  `ControlPlaneMutationObserver` to the local hosting tier prefix on workload nodes; forwarded target tier context to
  `EngineModuleTierGuard` on signed Panel requests; and propagated search-indexing flags to paired remote nodes.
- **Storefront SEO Canonical URLs, Duplicate PSR-7 `Host` Normalization & Layout Alignment**: Added
  `Psr7HostHeaderNormalizer` to deduplicate proxy `Host` headers before routing; resolved configured `APP_URL` /
  `app_base_url` across sitemaps, `robots.txt`, RSS feeds, JSON-LD, and canonical tags; supported `HTTP HEAD` on dynamic
  CMS/menu routes; normalized semantic `container_size` tokens (`standard`/`wide`/`full` -> `container-xl`) across
  storefront zones; upgraded `category_tree_hub` typography; and allowed safe relative links in `HtmlSanitizerService`.
- **In-Place Updater Subprocess IPC, Legacy Column Rename Metadata & CLI Self-Test Binding**: Isolated `stdout` JSON
  markers from `stderr` in `LegacyInMemoryFinalizerBridge`, reconciled field/filter metadata on legacy column renames,
  and bound `system:self-test` CLI sessions and profiles to the target tier.

---

## [0.0.4] - 2026-12-02 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.4`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.4.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.3-to-0.0.4.zip` or `ammonly-update-0.0.1-to-0.0.4.zip` (+ `.sig`) for upgrading
> existing preview instances.

### Added
- **Dynamic Multi-Tier Completeness, `/docs` & CBAC-Guarded MCP Endpoints**: Extended `TierInstallDefinition`,
  `MetadataCatalogSyncService`, `TierPhysicalTableSynchronizer`, and `MultiTierSchemaExpansionHelper` so newly
  registered custom tiers automatically provision baseline API methods, profile capabilities, UI shell plugins, multi-
  character prefix rewrites, and companion tables; exposed `/docs` + `/{tier}/docs` live OpenAPI 3.1 explorer and
  CBAC/BOLA-enforced `GET /.well-known/mcp.json`, `GET /api/v1/mcp/manifest`, and `POST /api/v1/mcp` JSON-RPC tools.
- **Modernized Global Search, Command Palette (`Ctrl+K`) & Topbar AI Copilot Slot**: Added `mode=exact` search mode,
  deduplicated tier-scoped module resolution, user-scoped search settings persistence, unified `Ctrl+K` Command Palette
  with recent history and AI Copilot handoff, local DataGrid `?search=` deep-linking, and placed the AI Copilot trigger
  directly next to Global Search (`position_code = 'search'`, `sort_order = 20`) across desktop and mobile shells.
- **Predefined Menu Item Views, Blog RSS 2.0 & Record Quick Status Transitions**: Added 4-tier predefined CMS/Shop menu
  item archetypes with editorial blog engine + RSS 2.0 feed, universal responsive Record Card Grid (`supportsCards()`),
  and header status quick-transition actions on `quotes`, `orders`, `tickets`, `opportunities`, and `inquiries`.

### Changed
- **Neutral Shell Template Importer & Clean Licensing Surface**: Replaced legacy shell template importer classes with
  vendor-neutral `ShellTemplatePackageImporter` (`<tpl:include>` / `<ammonly:include>`, `imported_<slug>`), updated
  `DeclarativeSchemaSynchronizer` to reconcile `COLUMN_COMMENT` DDL drift, and removed `maps` from default `helpdesk`.

### Fixed
- **AI Copilot Live Form Prefill, Relation Pickers, Kanban, Dashboard & SQL Performance**: Fixed AI Copilot modal/page
  form hydration (`entries` payloads, `7001` TomSelect relations, `automation_cron` edit/workflow steering), `$recordId
  <= 0` inventory HTMX tabs, polymorphic/normalized M:M pivot resolution, multi-word relation autocomplete, PDF template
  modal selection & `hx-boost="false"` download, Kanban board mounting, `Create widget from view` owner-scoped CBAC,
  scrollbar density, early `session_write_close()` on GETs, deferred PK pagination joins, and ESR composite indexes.
- **Deterministic `1:1` Multi-Hop Upgrade Convergence (`0.0.1..0.0.3 -> 0.0.4`)**: Added isolated CLI subprocess
  post-update finalization (`LegacyInMemoryFinalizerBridge`) so in-memory `0.0.1..0.0.3` updater processes never collide
  with newly swapped `0.0.4` classes; reconciled `path(191)` index prefixes, `_shared` index ordering, and column-order
  drift in `DeclarativeSchemaSynchronizer`; and healed legacy picklist ID collisions across `MetadataCatalogSyncService`
  and `MetadataCrossTierReconciler`.

---

## [0.0.3] - 2026-11-29 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.3`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.3.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.2-to-0.0.3.zip` (+ `.sig`) for upgrading existing `0.0.2` instances.

### Added
- **6-Point Update Readiness Diagnostics (`UpdateReadinessDiagnosticsService`)**: Promoted updater diagnostics into a
  dedicated 3rd top-row widget on `/panel/system/updates`, replacing generic runtime checks with 6 high-signal readiness
  probes: active `Ed25519` / TUF keyring & crypto extensions, MariaDB/MySQL declarative DDL readiness, maintenance lock
  & pending Phase B finalization queue, SHA-256 release baseline & active hotfix count, backup/staging free-disk buffer,
  and writable vs `read-only` container code-tree transport mode.
- **Unified Stacked Releases & Hotfixes Workspace**: Redesigned `/panel/system/updates` to display 3 side-by-side top
  widgets (**Tier Installation Identity**, **Upload Package Manually** with Release/Hotfix mode switcher, and **Update
  Readiness Diagnostics**) above two stacked full-width audit tables (**Installed Updates History** and **Manual
  Hotfixes Registry**) so both versioned releases and versionless hotfixes remain visible simultaneously.

### Changed
- **Navigation Consolidation Under `About` (`group_about`)**: Moved **Updates** (`/panel/system/updates`) into the
  **About** menu group alongside **License** (`/about/licenses`) and **Libraries** (`/about/libraries`) for both fresh
  installations and in-place `0.0.2 -> 0.0.3` upgrades; removed the redundant in-page 4-card tier selector in favor of
  the unified global `#sidebar-tier-switcher` context.

### Fixed
- **Automatic Per-Tier `initial_install` Baseline Self-Healing (`SystemVersionBaselineRepairService`)**: Fixed missing
  `initial_install` (`v0.0.1`) records on non-Panel tiers (`h_`, `c_`, `s_`) and added deterministic self-healing during
  `0.0.2 -> 0.0.3` upgrades and overview reads (reconstructing installation timestamps from `installed.php` /
  `security.php` metadata, clamping chronologically before earliest updates, respecting explicit `installed_tiers` in
  multi-server deployments, and ordering `initial_install` deterministically at the base of tier audit history).
- **CLI Flyweight `AppTier` Alignment**: Aligned `bin/backup-db`, `bin/cron`, `bin/download-geoip`, and
  `bin/mail-scanner` with `TierRegistry` flyweight methods and expanded zero-baseline PHPStan coverage across `bin/*`
  and `profiles/*`.

---

## [0.0.2] - 2026-11-29 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.2`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.2.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.1-to-0.0.2.zip` (+ `.sig`) for upgrading existing `0.0.1` instances.

### Added
- **Two-List System Updates & Versionless Forward-Only Hotfixes (`/panel/system/updates`)**: Separated versioned system
  releases (List 1) from manual versionless hotfixes (List 2) uploaded via `.zip` or `https://` URL without bumping
  platform SemVer; added `php bin/yii system:hotfix`, `./install.sh --hotfix <path|url> --tier=<tier>` for `read_only`
  Docker stacks, and automatic `superseded` marking on subsequent full releases.
- **Verified Seamless Updater v2 & Two-Tier TUF Keyring**: Introduced two-tier `Ed25519` keyring (`root`, `release`,
  and path-scoped `hotfix` roles with signed `keyring_rotation.json` support), pre-parser `AMMONLY-ENVELOPE-v1:` PKZIP
  EOCD envelope verification before `ZipArchive::open()`, isolated pre-commit `php bin/yii system:self-test` boot
  probes, non-reverting `health_warning` runtime tracking, `flock` heartbeat maintenance locks, selective per-tier SQL
  backups (`<= 3` retention), `.sql` drift previews from staged archives, `dm-verity` SHA-256 integrity scanning
  (`php bin/yii system:verify-integrity`), SSRF-pinned `https://` release URL inspection, `4 MB` chunked upload
  streaming + two-phase HTTP finalize, and `128 MB` upload/`/tmp` limits.
- **Dynamic `TierRegistry` & N-Tier Generalization**: Replaced static `AppTier` enum bindings with a manifest-driven
  `TierRegistry` flyweight (`profiles/<tier>/install.php`), added `core_external_id_map` schema support and extension
  sync/bootstrap hooks, and isolated Panel-only control-plane configuration modules from workload tiers.

### Fixed
- **Safe `0.0.1 -> 0.0.2` Upgrade & Multi-Tier Isolation**: Removed implicit orphan-file deletion (deleting only paths
  explicitly declared in signed `files.delete`), added non-invasive least-privilege `GRANT` self-healing for newly
  created tier tables (`*_core_system_patches`), isolated per-tier `core_system_version` history in
  `TierPhysicalTableSynchronizer`, bootstrapped TUF public keyring roles safely from `0.0.1`, and enforced strict
  Panel-tier (`403`) guards on System Updates Web/HTMX controllers.
- **UI Notification Layering, AI Copilot & Storefront**: Elevated `#global-toast-container` (`z-index: 1090`) on
  `document.body` so notification prompts never render behind dashboard elements; hardened `AI Copilot` action-card URL
  sanitization and tier routing; fixed static JS i18n bundle path resolution in `ShopExtendedServicesAssembler`.

---

## [0.0.1] - 2026-11-28 (Initial Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.1`):** This inaugural public version is intended **strictly for
> evaluation, sandbox testing, and early community feedback on security and architecture** — **not for live production
> use**. Many end-user UX refinements, including **polished 360° record workspace views**, have not been implemented
> yet and remain in active development.

### Added
- **Multi-Tier Business Platform**: Four isolated built-in application tiers — **Panel** (`/panel`, `p_*`),
  **Helpdesk** (`/helpdesk`, `h_*`), **CRM** (`/crm`, `c_*`), and **Shop & CMS** (`/shop`, `s_*`) — plus
  declarative support for custom domain tiers (`profiles/<tier>/`).
- **121 Modular Business Domains**: End-to-end commercial lifecycle (companies, contacts, leads, multi-currency quotes,
  orders, invoices, products, services, multi-warehouse inventory, projects, Kanban boards, work-time tracking, SLA
  tickets, and B2B/B2C e-commerce checkout).
- **Universal Metadata Engine & 51 Built-In UITypes (`1001..9001`)**: Unified field pipeline across declarative MariaDB
  DDL, DTO validation, SSR Twig forms, HTMX DataGrids, KPI widgets, OpenAPI 3.1 endpoints, and CSV/XLSX DataExchange.
- **Omnichannel Groupware & Document Rendering**: Built-in multi-mailbox IMAP/SMTP Webmail with OAuth2 PKCE, S/MIME
  signing/encryption, and ManageSieve; native CalDAV/CardDAV synchronization; visual PDF template compiler backed by
  isolated headless Chromium / Gotenberg rendering.
- **Unified Console Installer & 3 Topologies (`./install.sh`, `bin/install`)**: Zero-web-installer deployment supporting
  interactive 6-step TUI wizard and declarative CI/IaC blueprints (`--config`, `--secrets`, `--dry-run`) across
  `single-server`, `distributed-ssh`, and `standalone-node` (`AMMONLY-JOIN-v1` SPKI-pinned cluster pairing) topologies
  with Let's Encrypt ACME, 4096-bit Cluster Root CA, or custom X.509 PEM certificates.
- **Declarative Schema Sync & Two-Phase Ed25519 Signed Updater**: Zero-migration AST schema evolution
  (`DeclarativeSchemaSynchronizer`), chunked archive uploads (`/panel/system/updates` and `bin/yii system:update`),
  `Ed25519` quorum verification (`config/updater/keyring.json`: `release-primary-v1`, `release-recovery-v1`), POSIX
  `0755` CLI permission preservation, orphan-file pruning, and atomic file + SQL snapshot rollback.
- **Defense-in-Depth Security & Inclusive UI**: Centralized Capability-Based Authorization (`PermissionGuard` CBAC +
  record-level BOLA + Helpdesk `company_id` isolation), declarative Profile MFA (`TOTP`), `AES-256-GCM` secret storage,
  `SsrfGuard` IP-pinning, CSP Level 3, and **Light**, **Dark**, and **High-Contrast (`>= 7:1` WCAG)** themes.
- **Built-In AI Builder SDK (`AGENTS.md` & `.agents/skills/*`)**: Ten self-contained customization playbooks enabling AI
  coding assistants to extend modules, fields, workflows, PDF templates, storefront layouts, and cluster setups safely
  in the `>= 10000` custom ID range.
- **Licensing (`BUSL-1.1` -> `GNU GPL-3.0-or-later`)**: Full source-code transparency, flat entity-size commercial
  subscriptions with unlimited users (`licenses/TERMS.md`), free Personal & Non-Production use, and automatic transition
  to `GPL-3.0-or-later` on the fourth anniversary of first publication (`LICENSE`, `licenses/LICENSE-GPL`).
