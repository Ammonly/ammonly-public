# Changelog

All notable changes to the **Ammonly** platform are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [0.1.2] - 2026-12-31 (Early Public Preview — Not for Production)

> [!WARNING]
> **Early Public Preview (`v0.1.2`) — Testing & Evaluation Only (Not for Production):**
> Supports both clean fresh installations and sequential in-place upgrades from `v0.1.1` via the single universal
> archive `ammonly-v0.1.2.zip`. Upgrades from `0.0.x` (`<= v0.0.24`) remain unsupported and cryptographically blocked
> (`min_upgrade_version: "0.1.0"`).

### Added

- **Multi-Warehouse Stock Engine, Purchasing & 8 Logistics Modules (`#615`)**: Added the `Logistics` pack in
  `workspace` (`t2_`) with Nested Set `#150 warehouses` (`feeds_cms_storefront`), quantitative warehouse documents
  `#151..#157` (`PZ`, `WZ`, `PW`, `RW`, `ZW`, `MW`, `MP`), `#158 purchase_orders`, `StockPostingEngine` (`SELECT ...
  FOR UPDATE` sorted locking and append-only `t2_logs_stock_ledger_records`), catalog `min_stock_level` /
  `stock_min_diff` reorder filters, supplier-grouped bulk PO creation, cost allocations, universal document conversions,
  360° stock tabs, and 15 predefined logistics and physical inventory PDF templates.
- **On-Device 1-Click TinyASR Voice-to-Text, ISO 3166-1 Country Picker & Fast-Entry UX**: Added browser-side WASM
  voice-to-text across tiers and inputs with S2S-only tier sync, introduced UIType `#6016` (`country_picker`) with SVG
  flags and unified country standards, and delivered single-row fast-entry form UX with 3-axis field masks, inline
  email domain suggestion pills, left-aligned form switches, and mobile-bounded datetime popovers.
- **GDPR Art. 15 Contact Report & Declarative Consent Snapshots (`#621`)**: Added `record_only` PDF template scope with
  localized PL/EN Contact Personal Data Summary templates, campaign `processing_purpose` and `consent_text` fields,
  declarative CMS newsletter `consents` repeater arrays freezing SHA-256 clause versions, and bidirectional M:M
  campaign unsubscribe proof hooks.
- **Module Default Views Studio & Upper-Layer Twig 3.32 Components**: Added Panel Module Default Views Studio with
  `User -> Module Default -> Factory` cascade caching, signed `Panel -> Tiers` sync, and shared upper-layer Twig 3.32
  components across 54 UITypes, cutting `/htmx/record-360/*/relations` HTML payloads by 79%.

### Security

- **Stateless `__Host-` Guest CSRF Cookies, HTML 403 Recovery & Guest Theme Switch (`#730`, `#731`)**: Added
  `StatelessGuestCsrfCookieService` issuing HKDF-SHA256 HMAC pre-session `__Host-ammonly_<tier>_csrf` cookies (avoiding
  eager guest DB session rows), localized Tabler HTML 403 recovery cards, and `GuestUiPreferenceSameOriginPolicy` for
  post-expiry guest theme and UI-mode switching.
- **OWASP ASVS v5.0 V3 Framing/CSP, CBAC Ceilings & Webmail MFA Hardening**: Enforced `script-src-attr 'none'`, private
  `no-store` headers, `HttpFramingDesyncGuardMiddleware`, CBAC delegation ceilings, Webmail MFA gates, BOLA checks,
  Trusted Types, and supply-chain verification.

### Fixed

- **Updater Cron Relocation, Panel-Only Queue Worker & Docker Sidecar Healthchecks (`#727`, `#728`, `#729`)**:
  Reconciled relocated cron `command_class` values during metadata sync while preserving custom schedules, restricted
  `webmail_password_queue_worker` exclusively to `panel`, and disabled inherited `php-fpm` healthchecks on
  `cron_<tier>` Docker sidecars.
- **Record 360 Navigation, Warehouse Lock Policy & Asset Path Validation**: Preserved tier topbar search and adaptive
  Record 360 timeline headers, decoupled `warehouse_document_status` locks from fiscal `invoice_status`, and permitted
  `/assets/images/cms` and `/assets/images/brand` prefixes in `SelectionUiTypeValidator`.

---

## [0.1.1] - 2026-12-29 (Early Public Preview — Not for Production)

> [!WARNING]
> **Early Public Preview (`v0.1.1`) — Testing & Evaluation Only (Not for Production):**
> Supports both clean fresh installations and sequential in-place upgrades from `v0.1.0` via the single universal
> archive `ammonly-v0.1.1.zip`. Upgrades from `0.0.x` (`<= v0.0.24`) remain unsupported and cryptographically blocked
> (`min_upgrade_version: "0.1.0"`).

### Added

- **Hybrid Local-XML & AI Cost Invoice Import (`#607`)**: Added multi-file purchase invoice intake (`cost_invoices`)
  across REST API v1, HTMX import modal, and AI Copilot with local-first parsing (KSeF FA(1..3)/FA_RR(1), Peppol BIS
  3.0 UBL 2.1/PEF, UN/CEFACT CII, embedded ZUGFeRD/Factur-X XML, EPC QR), `SsrfGuard`-pinned multimodal AI fallback,
  4-layer transactional `FOR UPDATE` deduplication, CIRFMF CRC-8 KSeF validation, 1-click supplier/IBAN creation, and
  split-screen verification.
- **Independent `src/Plugins` Architecture & `.extend.php` Overlays**: Extracted the standalone plugin layer with
  `PageAssetCollector`, custom OpenAPI registration, and CLI tooling.
- **Unified On-Demand CMS Residency & Record 360 Enhancements**: Unified batched vault hydration, active-lease push,
  delta catalog sync, shared circuit breaker, unified Record 360 timeline channels, inline quick-composer, relation
  collapse, and tier customizer.

### Security

- **Updater `min_upgrade_version` Floor Against Foreign Ledgers (`#724`)**: Added `ManifestMinUpgradeFloorGuard`
  (preloaded prior to file swap) to fail closed when no active tier version exists while the database contains a
  foreign `*core_system_version` ledger, enforced across `PostUpdateFinalizerService`, `SystemUpdateConsoleCommand`,
  and `InstallationModeDetector`.
- **Auth Idle Timeout Monitor & UI CSRF/401 Hardening (`#723`)**: Deduplicated `.btn-toggle-password` listeners, raised
  default `panel`/`workspace` `session_idle_timeout` to `1800s`, wired `session-idle-monitor.js` against
  `/api/v1/auth/session-status` and `/api/v1/auth/session-keepalive`, enforced CSRF rotation and `401` expiry handling
  in `AmmonlyApiClient.raw()` and HTMX hooks, and replaced remaining blocking `confirm()` dialogs.

### Fixed

- **CMS Storefront, Forms & Cross-Host Sync (`#719`, `#720`, `#721`, `#722`)**: Excluded digital and
  electronic-parcel products from `Cart::hasPhysicalItems()`; emitted Proof-of-Work challenge and `pow_payload` in
  `contact_form.twig` including HTTP `422` re-renders; replicated `cms_orders`, `cms_inquiries`, and `cms_carts` over
  signed `/api/v1/system/sync/commerce` endpoints; and recovered from Twig errors in visitor-selected child themes via
  `ThemeRenderFallbackService`.
- **CMS Portal, Mobile UX, Access Board & Same-Tier Impersonation**: Refreshed post-hydration B2B session flags,
  enabled portal invoices/inquiries routes, pagination, shipping address selection, language switcher, SSR wishlist
  badge, PL i18n, and mobile sticky bar/tap targets; restored `/system/access/{id}`; enabled workspace same-tier
  impersonation; and used portable loopback TCP socket pairs in IMAP prober tests (`#725`).

### Changed

- **Centralization & Dependency Upgrades**: Consolidated multi-tier content, portal, and commerce subsystems in
  `src/Core`, centralized ratchet guards, SSRF HTTP, scalar utils, and JS support, and upgraded Composer dependencies
  (including Yii3 DB 2.1, Egulias 4.0.7, Sabre, and PHPUnit 13.5.7).

---

## [0.1.0] - 2026-12-27 (Early Public Preview — Clean-Install 3-Tier Baseline, Not for Production)

> [!WARNING]
> **Breaking Clean-Install Cutover (`v0.1.0`) — No Migration from `0.0.x` (`<= v0.0.24`):**
> Release `v0.1.0` completes the architectural consolidation onto three built-in tiers (`panel` `t1_`, `workspace`
> `t2_`, `cms` `t3_`), declarative custom tiers (`config/tiers.php`), unified `LineItems`, and 3-level PSR-4 module
> packs. **In-place upgrades from `0.0.x` preview builds are unsupported and cryptographically blocked across Web UI and
> CLI (`min_upgrade_version: "0.1.0"`, non-bypassable even with `--allow-unsupported-jump`).** Existing `0.0.x` sandbox
> installations must perform a fresh installation using `ammonly-v0.1.0.zip`.

### Changed

- **Unified 3-Tier `t1_..t3_` Schema, Declarative `config/tiers.php` & 3-Level Module Packs**: Consolidated all core
  workloads onto `panel` (`t1_`), `workspace` (`t2_`), and `cms` (`t3_`) with capability-driven tier descriptors,
  isolated `cms_*` view template packages, unified document `LineItems`, and 3-level `App\Modules\<Tier>\<Pack>\<Mod>`
  namespaces.
- **Cryptographically Signed `min_upgrade_version` Floor (`0.1.0`)**: Added signed `min_upgrade_version` enforcement in
  `UpdateManifestDto`, `ManifestValidator`, `PostUpdateFinalizerService`, and `build_release.js` (`release_crypto.js`)
  so incompatible `0.0.x -> 0.1.x+` upgrades fail closed prior to mutation while preserving fresh installs and
  post-`0.1.0` sequential upgrades.

### Added

- **Unified Yii3 Mutex/Event Task Queue, Interactive Notification Bell Drawer & Webmail Enhancements**: Unified async
  task execution with user task queue visibility, added an interactive notification bell drawer, introduced
  dual-envelope mailbox password rotation with single-MFA unlock, split Webmail filters and scheduled vacation
  auto-reply tabs with full WYSIWYG editing, and added section-grouped Record 360 field customization.

---

## [0.0.24] - 2026-12-25 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.24`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.24.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 / hybrid PQC EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json`
> for both fresh installations and sequential `0.0.23 -> 0.0.24` in-place upgrades.

### Security

- **OWASP ASVS 5.0 Idle/Absolute Session Policy, Passive Polling Isolation & Session-Status API**: Enforced server-side
  idle (`360s` operator tiers, `1800s` storefront) and absolute (`43200s`) session lifetimes via
  `SessionLifetimePolicyResolver` and `SqlSessionHandler`, added `PassiveSessionRequestMatcher`
  (`X-Ammonly-Session-Touch: passive`) so background polling and telemetry endpoints never slide `last_activity`, and
  exposed `/api/v1/auth/session-status` plus `/api/v1/auth/session-keepalive` (`AuthSessionStatusDelegate`) with WCAG
  2.2.1 `session_warning_lead_seconds` (`60s`) countdown bounds.
- **Frontend JavaScript Static Security & Quality Hardening**: Eliminated 23 CodeQL JavaScript security alerts and 41
  code quality diagnostics across `global-search-modal.js`, `safe-redirector.js`, `multi-image.js`,
  `shop-pdp-lightbox.js`, `shop-pdp-variants.js`, `workflow_suite.js`, and DataGrid bulk-action modules.

### Added

- **Declarative CMS Form Views (`cms_form`), Form Studio, Unified Forms Ledger & Workflow Materialization**: Added
  declarative `cms_form` CMS views (`form_schema_json`), Panel `Form Studio`, `storefront_form_clean` distraction-free
  layout, and `CmsFormPluginBlock` (`card` / `modal`), backed by `CmsFormSubmissionIntakeService` (UIType validation,
  honeypot decoys, Proof-of-Work challenges, disposable/reputation email domain checks, server-only `fixedContext` and
  allowlisted `utm_*` capture, SHA-256 GDPR consent wording snapshots, and zero-PII `*_mod_form_stats_daily` counters),
  unified `#145 forms` and `#146 shop_forms` event ledgers, and decoupled `#65 Workflows`
  (`action_materialize_form_submission`) cross-tier entity materialization.
- **Smart Pre-Save & Import Duplicate Detection, E.164 Phone Normalization & Sync Conflict Resolution**: Integrated
  `PhoneNumberParserService` (`giggsey/libphonenumber-for-php-lite`) for canonical E.164 storage, international
  formatting, and National Significant Number tokens without hardcoded regional defaults, added ICU-backed
  `FuzzyEntityNameTokenizer` stripping legal forms and scoring bounded 1-2 character typos across multi-token
  fingerprints, and delivered tier-isolated live duplicate collision cards (`warn`, `require_reason`, `block`),
  suspected-duplicates cluster reports, import collision previews, and `SyncDuplicateConflictResolverService`.

### Fixed

- **Declarative Upgrade Catalog & Core Unique-Index Convergence (`1:1` Upgrade Parity)**: Added generic
  `RetiredCoreCatalogReconciler` pruning verified-empty retired built-in module tables/catalogs (`id < 10000`) while
  preserving custom (`id >= 10000`) and non-empty tables, synchronized baseline `resources/packages` view templates
  during `MetadataCatalogSyncService::sync()`, and dropped obsolete `UNIQUE` indexes on `{prefix}core_*` engine tables.
- **360° Record Workspace Switcher, Field Customizer, Relation Columns & AI Copilot Polymorphic Prefill**: Restored the
  active 360° breadcrumb switcher pill, HTMX OOB swap targets, and field customizer drawer ergonomics, synchronized 360°
  relation block column projections (`Relation360BlockConfigApplier`), and resolved AI Copilot modal backdrop cleanup
  alongside polymorphic relation form prefill (`AiPolymorphicRelationResolver`).

---

## [0.0.23] - 2026-12-24 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.23`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.23.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 / hybrid PQC EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json`
> for both fresh installations and sequential `0.0.22 -> 0.0.23` in-place upgrades.

### Security

- **Multimodal AI Copilot Attachment Verification & Indirect Prompt-Injection Firewall**: Added
  `AiChatAttachmentSanitizer` and `AiHardPolicy::withUntrustedAttachmentFirewall()` enforcing strict magic-byte
  validation (`PNG`, `JPEG`, `WebP`, `GIF`, `PDF`), size bounds (`<= 4` files, `<= 512 KB` per binary, `<= 1.2 MB`
  combined, `<= 64 KB` UTF-8 text), SVG/HTML/script polyglot blocking, BiDi/control-character and `<untrusted_file_*>`
  tag-breakout neutralization, secret redaction in audit logs, and persistent thread-level `attachment_tainted`
  hardening (`double_confirm`, `allowDelete: false`, `allowSchemaBuilder: false`).

### Added

- **Unified AI Copilot Chat Composer with File Upload, Drag-and-Drop & Clipboard Screenshots**: Upgraded the AI Copilot
  offcanvas drawer across all tiers and themes (`tabler`, `wcag`, `shop`) with multi-file attachment cards, drag-and-drop
  dropzone, `Ctrl+V` / `PrintScreen` / `Win+Shift+S` clipboard screenshot capture with automatic client-side image
  downscaling, `Enter` / `Shift+Enter` keyboard handling, and native multimodal vision/document forwarding across
  `GeminiRestAdapter`, `AnthropicMessagesAdapter`, and `OpenAiCompatibleRestAdapter` (with bounded PDF plain-text
  fallback for text-only OpenAI-compatible models).
- **360° Timeline Multi-Field Save Grouping & Compact Localized Audit Diffs**: Extracted `RecordTimelineAuditLoader`,
  `RecordTimelineAuditEntryFormatter`, and `_timeline_compact_entry.twig` to coalesce multi-field edits from the same
  save request (or 3-second actor save window) into a single CBAC-filtered timeline row with localized field labels,
  `AuditDataSanitizer` sensitive-field redaction, and XSS-safe `old -> new` diff preview modals.

---

## [0.0.22] - 2026-12-24 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.22`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.22.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 / hybrid PQC EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json`
> for both fresh installations and sequential `0.0.21 -> 0.0.22` in-place upgrades.

### Security

- **On-Demand Tier Data Residency Vault, Write-Only Intake, Post-ACK Eviction & `AMMONLY-SHARE-v1` Grants**: Introduced
  domain-agnostic `TierResidencyMode` (`control_plane`, `persistent`, `on_demand`) and `TierResidencyPolicy` enforcing
  Write-Only storefront intake (`OnDemandEngineApiGuard`), automatic `PostSyncEvictionService` PII scrubbing across
  acknowledged outbox payloads, unsettled payment webhooks, consumed newsletter tokens, and hash-chain-safe audit logs,
  reference-counted session hydration leases (`/api/v1/system/vault/*` + `EvictExpiredOnDemandLeasesTask`), and
  single-use or Argon2id password-protected `AMMONLY-SHARE-v1` grants (with 5-attempt `FOR UPDATE` lockout) covering
  newsletter confirmation/management, inquiry thread replies, quote signing, shared forms, and order tracking.
- **Two-Channel Control-Plane Step-Up Verification & Remote-Tier AI Copilot Admin Proxy**: Permitted cryptographically
  verified Two-Channel Control-Plane requests (tier HMAC/Ed25519 signature + Panel-issued `TierClientActorTokenBuilder`
  actor token) through stateless remote-host `SudoModeMiddleware` strictly after interactive step-up sudo succeeds on
  Panel, resolved workload-node tiers deterministically in `AiCopilotApiController`, and proxied remote-tier AI
  integration and log administration over `RemoteTierAiAdminProxyService` and `ClusterAwareTierApiClient`.

### Added

- **Storefront B2B Lead Inquiry Modal Plugin (`#144 shop_leads`) & Panel-Orchestrated CRM Sync**: Added Tier 4 module
  `#144` (`s_mod_lead_submissions_records`), `B2bLeadModalPluginBlock` (`#lead-modal[:form_key]`) protected by CSRF,
  honeypot, and proof-of-work validation, CRM Inquiries `partner_id` and `campaign_id` `1:M` relations, and
  unidirectional Panel-orchestrated `Shop -> CRM` outbox/inbox synchronization with Contact, Partner, Company, and
  Campaign deduplication.
- **360° Workspace Full-Module Relations, Activity Hydration & `#Record` Comment Mentions**: Exposed `1:1` full-module
  relation coverage (`1:M`, `M:M` via `Relation360MmHydrator`, polymorphic, and activity modules via
  `Relation360ActivityModuleHydrator` including Webmail emails and comments) in the 3rd column of the 360° record
  workspace, and added `CommentRecordMentionSyncService` parsing `#record` tokens in CRM and Helpdesk comments to keep
  bidirectional record-mention links synchronized.
- **HTTP Extension Domain-Event Subscriber Wiring & Pre-Advance `invoiceGrossTotal` Exposure**: Connected DI-aggregated
  `RecordEventListenerRegistry` definitions from `extensions/<slug>/Config/di.php` to the active HTTP
  `SystemEventDispatcher` (discovering typed `__invoke` and `on*` event callbacks) and exposed explicit pre-advance
  `invoiceGrossTotal` alongside payable `grandTotal` on `InvoiceIssuedEvent`.

### Changed

- **Sync Inbox Catalog Repository Delegation**: Routed tier module sync-eligibility catalog queries through
  `SqlCoreSyncInboxRepository` so `src/Core/Sync/Application` remains free of direct `PDO` statement preparation.

### Fixed

- **Declarative Schema Column Nullability & Foreign-Key Referential Action Drift Reconciliation**: Extended
  `SchemaColumnAndIndexDriftComparator` and `SchemaConstraintDriftComparator` to detect `NOT NULL <-> DEFAULT NULL`
  column nullability transitions and modified `ON DELETE` / `ON UPDATE` foreign-key referential actions during
  single-ZIP in-place upgrades and isolated workload-node finalization.

---

## [0.0.21] - 2026-12-24 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.21`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.21.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 / hybrid PQC EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json`
> for both fresh installations and sequential `0.0.20 -> 0.0.21` in-place upgrades.

### Security

- **Fail-Close Session Payload Encryption, Fiscal Lock Precedence & Picklist Policy Auditing**: Enforced fail-close
  encryption in `SessionPayloadCipher::seal()` and `SqlSessionHandler::write()` when no session master key is
  configured instead of falling back to plaintext storage; prioritized `FiscalOperationalFieldAllowlist` over per-field
  `is_editable_when_locked` exemptions on `is_immutable`, KSeF-referenced, and `fiscal_lock` documents across single
  edits, Kanban transitions, and `BulkActionService` (with module-level preflight before per-record `canRecord()` BOLA
  checks); required `confirm_lock_policy_change` confirmation and wrote complete audit timeline diffs across all five
  picklist lock attributes while rejecting non-operational fiscal field exemptions on `fiscal_lock` options.
- **Live Duplicate Preview Field CBAC, Redacted Owner Scoping, Rate Limiting & Save-Time Token Mutexes**: Required both
  read and write field capabilities on queried columns in `LiveDuplicateCheckService::previewFieldDuplicates()`,
  restricted `owner_name` exposure on redacted match cards strictly to internal staff tiers with owner read permission,
  enforced per-actor sliding-window rate limits on `duplicates-preview`, and serialized `duplicate_mode = block` saves
  under sorted per-token mutexes paired with `LOCK IN SHARE MODE` reads.

### Added

- **Standard Adaptive 360° Record Workspace Across CRM & Helpdesk**: Promoted the adaptive 360° record workspace to the
  standard detail view across CRM and Helpdesk business modules.

### Changed

- **Cluster Handshake Route Fast-Path & Transition Hotfix Documentation**: Skipped
  `ClusterNodeHandshakeApiController` container instantiation on non-cluster API routes and documented signed
  source-version transition hotfixes (`ammonly-hotfix-v{A}-<slug>.zip`) alongside the `0.0.x` forward-only preview
  upgrade policy in `README.md`.

### Fixed

- **Raw Picklist Key Preservation Across Single-Record Reads & Form Controls**: Preserved canonical stored picklist keys
  on single-record `UniversalRecordEnricher` reads (exposing localized labels via `{field}_display` alongside
  `{field}_raw`) and bound SSR `single_select` / `multi_select` controls and state-lock evaluation to raw keys so edit
  forms never inject duplicate label options, fail save validation, or clear optional selections.
- **Periodic Prefix Counter Carry-Over, Advance Balance Ceilings, Foreign-Currency FX Guards & Status Diffs**: Seeded
  first-use periodic prefix series rows from running prior-scheme counters under row locks in
  `PrefixSeriesCounterSeeder`, enforced order balance ceilings on `ZAL` / `KOR_ZAL` acceptance under order row locks
  with settled-advance recount fallback in `AcceptedAdvanceOrderBalanceService`, rejected foreign-currency documents
  lacking verified exchange rates (treating undated `1.000000` defaults as missing) in `FiscalExchangeRateResolver`, and
  recorded pre-transition statuses in `InvoiceApprovalAndIssuanceService::transitionStatus()` for accurate
  `RecordUpdatedEvent` audit diffs.
- **Declarative HTMX Tax Settings, EU OSS Zero/Exempt VAT Fallback, Inventory Line Rules & UI Fixes**: Seeded and
  persisted validated `TaxEngineSettingsDto` defaults across all four tiers via `SqlTaxSettingsRepository`, cascaded EU
  OSS `ZERO` and `EXEMPT` items without explicit destination rules to destination `STANDARD` VAT in
  `SqlShopTaxRateRepository`, enforced `max` ceilings, signed negative-line discounts, and declarative REST items API
  validation rules in `InventoryMarginCalculator`, synchronized `Documents` polymorphic field metadata and
  `core_record_view_records` descriptions during `0.0.20 -> 0.0.21` catalog upgrades, and fixed `avatar_picker` modal
  initialization, subdomain API route prefixes, and create-action CBAC guards.

---

## [0.0.20] - 2026-12-22 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.20`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.20.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 / hybrid PQC EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json`
> for both fresh installations and sequential `0.0.19 -> 0.0.20` in-place upgrades.

### Security

- **Post-Quantum Cryptography Hardening, Encrypted Session Payloads & Centralized Argon2id Hashing**: Added hybrid
  `ed25519-mldsa65` (`Ed25519` + NIST FIPS 204 `ML-DSA-65`) TUF package and keyring signing/verification, Nginx TLS 1.3
  `X25519MLKEM768` hybrid ECDH key exchange, and HNDL-resistant `AES-256-GCM` + `HMAC-SHA256` cluster pairing
  (`ClusterPqcHandshakeCipher` with 4096-bit RSA fallback); encrypted `{prefix}mod_user_sessions.data` at rest with
  `AES-256-GCM` (`HKDF-SHA256`) bound to `{tier}:session:{sessionId}` AAD; centralized Argon2id password hashing via
  `PasswordTimingEqualizer` across `InitialUserProvisioner`, identity enrichment, SSO/AI/sync/guest provisioners, and
  transparent login-time rehashing; and upgraded `twig/twig` to `v3.32.1` alongside Yii3 packages.
- **Accounting Structure/Company/Payment CBAC, Strict Tier Prefix Resolution & Pre-Validated Uploads**: Enforced
  structure, recipient/payer company (`Podmiot3`), and writable payment authorization across KSeF readiness/sync,
  accounting document saves, and transactional M:M payment linking (`create_invoice_correction` and
  `generate_invoice_from_order` capability codes), preserved `co_owners` in `PdfExportAccessPolicy`, routed
  `OpenApiDocAccessGuard` denials through `ApiJsonResponder` (RFC 9457), failed closed on unknown tier `table_prefix`
  values in `AppTier::fromPrefix()`, `CliKernel`, `bin/mail-scanner`, and `CronRunner`, and pre-validated Storefront
  complaint `defect_photo` uploads via `ShopMagicByteUploadValidator` prior to record creation.

### Added

- **5-Module CRM Accounting Suite, FA(3) `1-0E` KSeF `v2.11.0` Sandbox, Per-Line Settlements & Finance 360**: Introduced
  the CRM Accounting suite — `#70` Sales Invoices (`VAT`, `ZAL`, `ROZ`, `UPR`, `KOR`, `KOR_ZAL`, `KOR_ROZ`), `#72` Cost
  Invoices (inventory lines, Subject2/Subject3 sync, QR `KOD I`/`KOD II` verification), `#73` Proforma Invoices
  (1-click `ZAL`/`VAT` conversion with payment carry-over), `#74` Invoice Payments (`c_rel_payment_line_allocations`
  per-line FIFO settlements across `#70`/`#72`/`#73`/`#69`, `MPP`, `ZaplataCzesciowa`, `IPKSeF`), and `#110` Bank
  Accounts (`TRachunekBankowy` / factor accounts) — with UIType `7012` (`party_snapshot`), Finance 360 (`finance_360`)
  tabs, `Po korekcie` branched correction trees (`CorrectionComparisonCalculator`), and Panel `#80` KSeF `v2.11.0`
  mock/sandbox integration streaming redacted telemetry unidirectionally to Panel `#1063` (`/logs/ksef`).
- **3-Axis Field Input Mechanisms, `<:fn:>` Smart Patterns, Live Duplicate Detection & EU OSS / EC TEDB Tax Engine**:
  Implemented declarative Module `#10` field mechanisms (`input_pattern`, `ui_widget`, `duplicate_matcher`,
  `duplicate_mode`) with Yii3 `RulesDumper` export, Framer-style datetime picker, contextual NRB/IBAN normalization, and
  CBAC/BOLA-safe live duplicate preview and save-time blocking; added canonical `TaxRateClass` tiers (`standard`,
  `reduced`, `super_reduced`, `parking`, `zero`, `exempt`) for EU OSS VAT determination, SSRF-pinned European Commission
  TEDB VAT synchronization (`eu_tedb_vat` in `#80` Integrations, inactive by default), dated fiscal FX rate
  triangulation (`FiscalExchangeRateResolver` for NBP/ECB), and `CONTRIBUTOR_LICENSE_AGREEMENT.md`.

### Changed

- **Zero-Legacy Core Architecture, Declarative Picklist Status Locks & Pure Repository Persistence**: Purged all
  historical version-specific `Legacy*` and `Metadata*Repairer` migrators from `src/`, introduced
  `UpgradeTransitionInterface` and `EphemeralUpgradeTransitionRunner` executing one-shot upgrade bridges exclusively
  from signed source-version hotfixes (`extensions/release/transitions/*.php`, auto-purged after finalization, with
  optional `required_hotfixes` manifest binding), governed two-tier invoice/record status locks declaratively via `#19`
  picklist values with consequence confirmation (`confirm_lock_policy_change`) and audit timeline diffs, centralized
  tier-agnostic currency lookup in `DefaultCurrencyResolver`, replaced DOM `innerHTML` sinks with safe DOM node
  construction in Engine assets, and extracted SQL persistence from accounting, invoicing, tax, and field mechanism
  Application services into Infrastructure repositories.

### Fixed

- **Cross-Release CLI Finalizer ABI Preservation, Backup Row-Count Verification & Update Diagnostics**: Preserved the
  cross-release `LegacyInMemoryFinalizerBridge` -> `SubprocessFinalizerBridge` parent-process autoload ABI shim,
  preloaded all post-swap updater collaborators prior to `FileOperationsService::applyChanges()`, and guarded mixed
  in-memory `ZipSecurityGuard` hotfix transition checks for seamless single-ZIP `0.0.x -> 0.0.20` CLI upgrades; enforced
  exact declared row-count verification before dropping post-snapshot tables on backup restore, forwarded
  `preserved_retired_tables` and finalizer diagnostics across two-phase and CLI update summaries while dropping
  independent empty retired tables, aligned `_co_owners` companion FK integer width/signedness, unified session
  idle/lifetime resolution (`SessionLifetimePolicyResolver`) and Helpdesk SLA ceilings, scoped Storefront checkout
  order-number locks outside external VIES/tax HTTP calls, prevented shipping double-counting during catalog discount
  allocation, fixed `GatekeeperIngestDrainService` and `TierFileStorageService` default project storage paths, and
  closed HTMX Tax/Discount/Inventory modal, settings, BigDecimal number formatting, Polish NIP country-name
  (`PL`/`POL`/`POLSKA`/`POLAND`), FA(3) `Podmiot3` `IDWew`, and `bigint_number` import gaps.

---

## [0.0.19] - 2026-12-20 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.19`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.19.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.18 -> 0.0.19` in-place upgrades.

### Security

- **Cross-Tier Gateway Boundary, Trusted Proxy Validation, mTLS Verification & Tier Cookie Stripping**: Prevented
  non-superuser Panel actor token elevation and foreign-tier surrogate ACL bleed on workload tiers, centralized strict
  CIDR validation of `TRUSTED_PROXIES` and outer-hop RFC 7239 `Forwarded` / `X-Forwarded-For` chains in
  `ClientIpResolver`, enforced `SSL_CLIENT_VERIFY=SUCCESS` with DER `SHA-256` certificate fingerprinting, stripped
  foreign tier session cookies across FastCGI pools and middleware, and routed extension `/api/v1/*` routes through the
  full rate-limit, replay, and idempotency pipeline.
- **Step-Up Lockout, MFA/Passkey Session Binding, Storefront Customer Profile Isolation & Consent Gating**: Enforced
  account lockout and per-user rate limiting on sudo/step-up routes, bound web MFA tickets strictly to sessions, rotated
  CSRF tokens on WebAuthn login and impersonation TTL expiry, resolved tier-scoped recovery URLs against validated
  domains, isolated Storefront customers into dedicated profile `#3` (`storefront_customer`) without backoffice grants,
  consumed accepted B2B quotes and price-locked shared carts atomically on checkout, deferred external analytics tag
  loading until explicit cookie consent, and prevented post-clear cookie snapshots from resurrecting cleared consent.
- **TUF Quorum Deduplication, Hotfix Path Denylist, Field-Level CBAC & JSON DI Cache Hardening**: Deduplicated TUF
  quorum signatures by canonical algorithm and public-key material with forward trust-anchor chain verification, blocked
  `hotfix` keys from updater/bootstrap/config paths, replaced executable PHP DI caches with allowlist-validated JSON and
  read-only `config/settings` container mounts, failed closed on extension manifests omitting `Config/extension.php`
  profiles, enforced `canField` and capability-driven `company_isolation` across reports, mail templates, and PDF/HTMX
  exports (`CleanupOnCloseStream` unlink), unified polyglot/SVG magic-byte validation in `FileValidatorService`, and
  deduplicated `429` security audit rows per rate-limit window while keeping public CSP reports out of HIGH logs.

### Added

- **Centralized Runtime `UiTypeRegistry`, Custom Module UITypes & Extension Route/DI Discovery**: Introduced
  `UiTypeRegistry` and `BuiltInUiTypeDefinitions` wiring all `53` built-in UITypes across Twig rendering, CRUD/import
  validation, and `UiTypeTransformerPipeline`, added collision-guarded `Config/module.php` custom `uitypes` registration
  with name-based `MetadataIdResolver` lookups, discovered package-level `extensions/<slug>/Config/{di,routes}.php` via
  `ExtensionConfigFileLocator`, and added `action_convert_record` workflow DAG nodes for accepted quote conversion.
- **360° Record Timeline Pagination, Right-Column Mini-Pager & Unified System Version Baseline**: Added cursor/page
  navigation on 360° activity timelines, compact mini-pagers for right-column relation cards, unified hover row action
  affordances and company `1:M` relation bindings, and unified the canonical system version source of truth in
  `SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION`.

### Changed

- **Decoupled Module DI Hooks, Canonical API Field Serialization & RFC 9457 Error Negotiation**: Replaced hardcoded
  core-to-module bootstrap references with cached `ModuleDiRegistry`, `ModuleDiKeyAggregator`, and
  `ProfileAllowListMatcher` (`'all'` profile matching across HTTP, CLI, and Queue), introduced
  `CanonicalApiValueSerializer` with `SecretUiTypePolicy` masking and companion `*_display` projection, and propagated
  active PSR-7 requests through `ApiJsonResponder` for consistent OpenAPI 3.1 schemas and RFC 9457 `ProblemDetails`.

### Fixed

- **Streaming Updater Snapshots, Orphaned-File Rollbacks, Shared Maintenance Locks & Schema Reconcilers**: Enforced
  pre-update DB snapshots and orphaned-file backups across single-phase, two-phase, hotfix, and unpacked upgrades,
  streamed SQL dumps with `256 KiB` tail manifest verification, held group-readable maintenance locks and update mutexes
  across two-phase transitions and CLI/cron workers, multiplexed finalizer subprocess pipes with timeouts, preserved
  non-empty retired `#33` tables, migrated Shop newsletter `consent_logs` safely before cleanup, and retained
  `MetadataIdResolver` after `post-install-cleanup.php`.
- **DAG/SLA Workflow Execution, Tier-Scoped CLI Cron DI, Webmail Folder Cache, WCAG AAA & Per-Row Imports**: Routed
  workflow `set_field` nodes exclusively through `UniversalCrudServiceInterface` with unified retry/error tracking,
  computed SLA pause shifts in exact contract business seconds, resolved DI-registered cron/queue tasks via
  `CliTierContainerFactory`, synchronized Webmail folder caches and HTMX prefetch locks, served per-tier
  `manifest.webmanifest` to guests in path-based deployments, isolated per-row CSV/XLSX import savepoints with filtered
  round-trip exports and PDO outer-commit callbacks, and refined accessible form validation, WCAG AAA contrast, and
  pure-Domain `localized_date` formatting.

---

## [0.0.18] - 2026-12-17 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.18`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.18.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.17 -> 0.0.18` in-place upgrades.

### Security

- **TUF Trust-Chain Hardening, Dual-Threshold Root Rotation & Post-Finalization Keyring Persistence**: Enforced
  dual-threshold (`threshold >= 2`) root signatures, persisted TUF rotation history and trusted keyrings outside the
  updated tree only after finalization succeeds (restoring on rollback), rejected `root`-role package envelopes prior
  to extraction, enforced explicit `allowed_paths` on `hotfix` keys, failed closed when installed version/epoch metadata
  cannot be verified, and validated unpacked `bin/install` upgrades against the live keyring and `manifest.json` hashes.
- **Impersonation Privilege Ceiling, API Key Plane/IP/mTLS Policy, MFA Session Binding & CSRF Rotation**: Injected
  repository-backed `PermissionGuard` into `UserImpersonationService` (`ImpersonationPrivilegeCeilingPolicy` fail-close),
  centralized API key IP allowlist, mTLS, `/api/v1/*` plane, and zero-session-fallback checks in
  `ApiKeyAccessPolicyValidator`, bound Shop customer MFA challenges strictly to session `shop_mfa_ticket` with atomic
  consumption, rotated CSRF tokens across login/MFA/impersonation boundaries, scoped stateless CSRF exemptions strictly
  to `/api/v1/*`, blocked dotfile access under `^~ /uploads/` and `^~ /assets/theme-tokens/` in Nginx, and enforced HTTP
  `400` on JSON depth `> 32` while preserving password/secret whitespace in `GlobalInputSanitizer`.
- **Docker Build Context & Release Manifest LF Integrity**: Shipped `.dockerignore` in release packages and branches,
  scrubbed `config/settings/*.php` in `Dockerfile`, expanded production `.gitignore` runtime/secret exclusions,
  normalized text files to LF before computing `manifest.json` digests, and enforced post-commit SHA-256 verification.

### Added

- **3-Column 360° Record Workspaces, Bento Dashboard, UIType `7011` Omnibox & Calendar Split-View**: Unified 3-column
  360° record workspaces with pipeline status bars, stage checklists, per-module relation tables and compact relation
  blocks, email relation bridges, centered customizer modals, chronological activity timelines with per-module read
  watermarks, UIType `7011` omnibox search, Calendar split-view drag slots, and a Bento CSS Grid dashboard.
- **Typed OpenAPI 3.1 Schemas, RFC 9457 Problem Details & Custom Tier/UIType Extension Seams**: Added
  `OpenApiComponentSchemaBuilder` and `OpenApiUiTypeSchemaMapper` for typed `/api/v1/*` request/response envelopes,
  `ProblemDetails`, `RateLimit-*` headers, and `53` UIType schemas; added content-negotiated RFC 9457
  `application/problem+json` error responses; centralized extensible `UiTypeTransformerPipeline`, DI-backed cross-tier
  sync handlers, post-commit `InvoiceIssuedEvent` dispatch, and published `EXTENDING.md`.
- **Storefront WCAG AAA Contrast Toggle, Per-Tier Web App Manifest & Bilingual Entry Portal**: Added a 1-click WCAG AAA
  High-Contrast toggle in the Storefront header and mobile drawer (preserving `data-theme="wcag"` across `shop-ui.js`
  initialization), per-tier `/manifest.webmanifest` and touch icons, and a CSP-safe EN/PL switcher on `portal.html`.

### Changed

- **Keyset Cross-Tier Replication, Unified Pagination & Slimmed Admin i18n Bundles**: Replaced unbounded `fetchAll()`
  replication queries with keyset cursor pagination, unified `page`/`per_page` + `meta` pagination across REST
  endpoints, excluded `shop` shards from Admin JS i18n bundles, lifted Clean Core reserved metadata `AUTO_INCREMENT`
  floors above `1..9999`, and updated Tabler `1.8.4`, EventCalendar `5.24.0`, and Symfony `8.2.2`.

### Fixed

- **Transactional Engine CRUD, Shared PDO Savepoints, Fail-Close Audit Chain & Fenced Sync Queue Leases**: Wrapped
  `UniversalCrudService` mutations in atomic `FOR UPDATE` transactions with post-commit cross-tier sync and event I/O,
  shared nested savepoint counters per PDO via `WeakMap`, deferred fail-close audit hash-chain writes to transaction
  end, renewed and fenced sync queue worker leases by `worker_lock_token`, caught `Throwable` at worker transaction
  boundaries, and exempted CLI/`schema_admin` connections from the 5s statement timeout.
- **Invoicing Series Periods, Exact `BigDecimal` Inventory Math, Pre-Tax-Point FX & Validation Guards**: Resolved
  invoice series periods from `issue_date` with fail-close series allocation, switched inventory margin/totals to exact
  `Brick\Math\BigDecimal` while rejecting non-positive quantities and negative unit prices, resolved pre-tax-point
  business-day exchange rates via active `#80 Integrations`, aligned statutory Art. 106e visualization labels and FA(3)
  sandbox draft tax mappings, failed closed on unknown workflow DAG node types, and added ISO 13616 Mod-97
  `IbanValidator` and international `TaxIdentifierValidator` checks.
- **Full EN/PL Localization, CLDR Plurals & Updater/Installer Hygiene**: Added `LocalePluralAndDateFormatter`
  (`trans_plural`, `localized_long_date`, `AmmonlyUtils.tp()`), localized remaining template strings and number/currency
  formats via `user_number`/`user_currency` and `DateTimeFormatter`, unified extension overlay SQL discovery, retained
  full transitive `Installer` dependencies in `bin/post-install-cleanup.php`, separated `pre_update_db_*.sql` snapshots
  from manual `db_backup_*.sql` dumps, skipped Docker rebuilds on read-only `install.sh` flags, and reconciled retired
  `#33` core tables/grants, 360°/Bento view templates, and isolated workload-node catalogs for `1:1` upgrade parity.
- **Atomic Updater Directory Permissions, Root Manifest Rollback & Legacy Tax Rule Deduplication**: Preserved existing
  `0755` application directory permissions during `AtomicFileWriter` sibling temporary stream writes and rollbacks,
  backed up and restored (or cleaned up newly added) root `manifest.json` and `0755` CLI executable modes in
  `RollbackService`, deduplicated legacy repeated seed rows and disambiguated customized duplicate-named rules in
  `*_mod_tax_rules_records` prior to applying `uk_tax_rule_name`, and surfaced failed DDL item diagnostics across
  isolated `PostUpdateFinalizerService` subprocesses even when `display_errors` is disabled.

---

## [0.0.17] - 2026-12-16 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.17`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.17.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.16 -> 0.0.17` in-place upgrades.

### Added

- **Webmail Preview Envelope Header, Reader Controls & Compose Attachment UX**: Extracted dedicated
  `message_preview_header`, `message_preview_attachments`, `message_preview_overflow_menu`, and
  `message_preview_modals` partials with compact icon-aligned envelope metadata, unified 5-icon reader switches,
  Outlook-style security callouts, responsive preview toolbar overflow handling, quick row/bulk archive actions, and a
  drag-and-drop compose attachment shelf.

### Changed

- **Streamlined Webmail CRM Relations Bar**: Consolidated message CRM relation cards and drawer partials into an inline
  `message_relations_bar` with direct candidate lookup and faster association workflows.

### Fixed

- **Webmail Bottom-Preview CSS Grid Layout & Vertical Splitter**: Removed the overriding `.d-flex` utility from
  `#webmail-workspace` in `index.twig` so `[data-layout="bottom"]` transitions cleanly to CSS Grid without collapsing
  list and reading panes, constrained row sizing with scrollable `.webmail-message-sheet`, preserved full horizontal
  splitter width under `:root[data-theme="wcag"]`, and added touch splitter resizing.
- **Trusted Types Compose Editor, HTMX Swap Chip Binding & 422 Alert Swaps**: Allowed validated `contenteditable` and
  `spellcheck` attributes strictly in `UI_ALLOWED_ATTRS`, bound `composerBound` to the inner compose drawer across HTMX
  View Transitions, flushed pending typeahead recipient inputs with HTTP `422` validation, and enabled HTMX `422` alert
  swapping in `csrf-handler.js`.
- **Post-Settle Message Auto-Advance & Unified Archive/Trash Shortcuts**: Deferred auto-advance row activation to
  `htmx:afterSettle` so `hx-get` preview listeners remain attached, unified archive and trash keyboard shortcuts with
  `prepareAutoAdvance`, preserved active filter and pagination parameters via `data-current-list-url`, and exited
  drilldown view cleanly when archiving the last message in a folder.

---

## [0.0.16] - 2026-12-15 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.16`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.16.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.15 -> 0.0.16` in-place upgrades.

### Added

- **CRM Newsletter Subscriber Identity Fields, Filter Pruning & `1:1` Upgrade Backfill**: Restored `first_name`,
  `last_name`, and `email` columns and fields (with an ESR composite index and global search support) on CRM Newsletter
  (`#95`), aligned Contacts `first_name`/`last_name` `max_length` to `64`, pruned retired status system filters in
  favor of the 8-column `All Events` default filter, aligned `campaign_no` `is_subtitle` flags across Panel and CRM
  profile capability catalogs, and reconciled existing installations `1:1` via `MetadataCrmNewsletterCatalogReconciler`
  and `LegacyNewsletterSchemaReconciler`.

### Changed

- **Cache-First Webmail Folders, Delta Unseen Counters & Surface-Scoped Scripts**: Defaulted `GET /htmx/mail/folders`
  to cached folder trees unless explicit sync/refresh is requested, updated unseen message counters in place instead of
  invalidating `cached_folders`, preloaded single-mailbox target folders and inline CRM relations in message preview,
  and scoped `/mail` shell scripts via `ViewAssetCapabilities` surface profiles.

### Fixed

- **Webmail Trusted Types `<bdi>`, Sandboxed `srcdoc` Reader CSS & Single-Part MIME Attachments**: Allowed
  `<bdi>`/`<bdo>` bidirectional isolation tags in the Trusted Types content policy, inlined reader stylesheets inside
  sandboxed `srcdoc` previews without `data:` `style-src` CSP violations, sliced balanced IMAP `ENVELOPE` expressions
  cleanly in `ImapEnvelopeParser`, and parsed single-part non-text MIME bodies (such as DMARC `.zip` reports) as part
  `1` attachments in `ImapMimeParser`.

---

## [0.0.15] - 2026-12-15 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.15`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.15.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.14 -> 0.0.15` in-place upgrades.

### Fixed

- **Cross-Tier Newsletter Synchronization on Signed System-Plane Transport**: Switched `NewsletterPeerHttpGateway`,
  `HttpWorkflowNewsletterSyncRepository`, `WorkflowNewsletterSyncService`, and `SyncModuleServiceProvider` to the
  canonical `/api/v1/system/sync/newsletter` endpoint over signed `ClusterAwareTierApiClient` (`ApiPlane::System`),
  disabled invalid `/engine/*` fallback on `401`/`403` authentication errors, and propagated real HTTP error diagnostics
  into `s_core_sync_outbox.last_error` and `ReconcileShopNewsletterTask` exit status.
- **Control-Plane Workflow Mutations on Workload Tiers (`crm`)**: Forwarded verified `actorTierId` as `issuerTier` in
  `WorkflowCrudLifecycleHook` to `TierAccessPolicy::isModuleOperationalOnTier()`, enabling signed Panel Control Plane
  `PUT /api/v1/crm/system/engine/workflows/{id}` updates while preserving fail-close `403` isolation for non-control-plane
  actors.
- **Zero-Trust `cron_<tier>` Sidecar & Self-Test Freshness Check**: Provisioned a hardened `cron_<tier>` sidecar
  container (`read_only: true`, `cap_drop: [ALL]`, `no-new-privileges:true`) running `bin/cron --tier=<tier>` every 60s
  in `DockerStackTemplateGenerator` / `DockerComposeStackReconciler`, and added a non-fatal `queue_worker` freshness
  warning to `system:self-test`.
- **Storefront `@core` Twig Inheritance & Core Tabler Paths**: Updated built-in storefront theme partials
  (`storefront_pro`, `storefront_atelier`, `storefront_bento`, `storefront_wcag`) to include `@core/shop/partials/...`
  to prevent child-theme self-recursion, and registered core `resources/themes/tabler/views` and `resources/themes/tabler`
  paths under `@core`.
- **PHP 8.6 Fatal Shutdown Error Handling**: Guarded `ErrorResponseRenderer::emitStatusCode(500)` against PHP 8.6
  warnings when an HTTP status header was already queued by the SAPI, and added a re-entrancy guard + `try/catch`
  fallback in `CentralErrorHandler`.

### Changed

- **Descriptive Single-File Hotfix Packaging**: Updated `build_hotfix.js` to require `--title`, support optional
  `--slug`, default output archives to `dist/ammonly-hotfix-v<base_version>-<slug>.zip`, and embed the
  `AMMONLY-ENVELOPE-v1:` EOCD Ed25519 signature without detached `.sig` sidecars by default.

---

## [0.0.14] - 2026-12-14 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.14`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.14.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.13 -> 0.0.14` in-place upgrades.

### Security

- **PHP 8.6 Platform Baseline & Native RFC 7239 `TrustedProxyMiddleware`**: Raised the minimum platform runtime to
  PHP `^8.6` (`>= 8.6.0`) across Composer, installer, auto-updater, SQL system requirements, SBOM, and Docker builds,
  and replaced `yiisoft/proxy-middleware` with native RFC 7239 `Forwarded` / `ClientIpResolver` delegation inside
  `TrustedProxyMiddleware`.
- **Storefront PoW Challenge Enforcement & Workload Origin Defaults**: Wired `shop_pow_challenge()` across all
  storefront newsletter forms with async SHA-256 Proof-of-Work solving coordinated via HTMX `htmx:confirm`, hydrated
  `website_url` honeypot inputs in `ShopNewsletterSubscribeDto`, aligned workload `routing_origin_isolation_mode` and
  `use_host_cookie_prefix` defaults with Panel so same-domain path topologies avoid spurious `403`/`500` errors, and
  surfaced `403`/`429`/`5xx` HTMX error notifications in `shop-ui.js`.

### Added

- **Campaigns (`#105`), Append-Only Newsletter Event Ledgers, UIType `#7010` & Workflow DAG Sync (`ADR-0041`)**:
  Introduced CRM & Shop Campaigns (`#105`), append-only Newsletter consent/subscription event ledgers (`#106`/`#107`),
  `M:M` relation badge picker/renderer/filter UIType `#7010` (`RelationMmBadgesBatchEnricher` +
  `SqlRelationMmBadgesQueryRepository` + `SqlCampaignNewsletterMmLinkRepository`), and declarative Workflow DAG
  synchronization across tiers (`52` `UITypes` total).

### Changed

- **Unified Workspace Search Bar & Dependency Upgrades**: Removed redundant toolbar quick-search inputs above list,
  card, and Kanban views in favor of the persistent topbar global search and per-column DataGrid filter headers, and
  upgraded core PHP/JS/Docker dependencies (`yiisoft/router` `4.1.0`, `symfony/*` `8.2.1`, `endroid/qr-code` `6.3.1`,
  `@tabler/core` `1.8.2`, `@event-calendar/build` `5.23.0`, Nginx `1.30.9-alpine`, Gotenberg `9.13.1`, Certbot
  `v5.11.0`).

### Fixed

- **Multi-Node Operational Module Tier Scope & Isolated Node Catalog Convergence**: Decoupled Panel-managed per-tier
  operational modules (`mail_smtp`, `mail_queue`, `mail_servers`, `automation_cron`, `automation_queue`, `workflows`,
  `password_resets`, system logs) from Panel-only `control_plane_only` modules, propagated `_level` across
  `CentralEngineCrudApiController`, omitted paired cluster bearer headers on signature-authenticated cross-tier calls,
  included split `03b`/`05b` SQL catalogs in `MetadataCatalogSyncService`, and used distinct PDO placeholders in
  `SqlShopSyncOutboxRepository::upsertEvent()` (`HY093` fix on MariaDB native prepared statements).
- **Tabler `globalThis.bootstrap` Bridge, Storefront `@core` Theme Inheritance & CRM Sidebar Expansion**: Aliased
  `globalThis.bootstrap` from `globalThis.tabler` so Tabler `v1.8.x` column-customization dropdowns, tooltips, and
  relation picker modals open reliably (including `filterId=0` lazy default filter materialization), registered the
  `@core` Twig namespace while keeping sample storefront theme packages inactive by default, and kept the CRM sidebar
  Dashboard group expanded on login and standalone `base_path` mounts.

---

## [0.0.13] - 2026-12-14 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.13`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Distributed as **strictly ONE self-contained
> universal archive** (`ammonly-v0.0.13.zip`, zero detached `.sig` / `.sha256` / `.sbom` sidecars) embedding the
> `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5 `sbom.cdx.json` for both
> fresh installations and sequential `0.0.12 -> 0.0.13` in-place upgrades.

### Security

- **RFC 6265bis Host-Only `__Host-` Session Cookies (`HostOnlySessionMiddleware`)**: Replaced generic session cookie
  emission with a strict RFC 6265bis `HostOnlySessionMiddleware` that guarantees zero `Domain` attribute on `__Host-`
  tier session cookies across all profiles and two-step CSRF login handshakes.
- **Unified 4-Tier View Templates, Storefront Access Policy & Ownerless Edit CBAC**: Centralized request-scoped Twig
  permission context and `StorefrontViewAccessPolicy` (`b2b_only`, `email_verified`, and customer/operator owner
  isolation), enforced CMS active-status and menu target capability guards, aligned B2B visibility and ownerless record
  edit CBAC checks, enforced `PositionManager` module/theme authorization, and strengthened Profile MFA and BOLA guards
  across Web, HTMX, and REST API surfaces.

### Added

- **Unified Menu Routing, Primary Module Workspaces & Record 360° Tabs (`ADR-0040`)**: Unified cross-tier menu URL
  routing, primary module workspaces with surface navigation, tabbed Record 360° overview/reveal zones and `1:M`
  relation metadata tabs, declarative `storefront_user` and `mobile_bottom` menu positions, and multi-profile workspace
  visibility rules.
- **Unified API Transport, Session Tier Context & Capability-Driven Core (`ADR-0036`..`ADR-0039`)**: Centralized API
  JSON responders, session manifest CBAC, DTO/HTMX boundaries, session tier context switching with toast notifications,
  Guest/Auth UI hydration matrices, centralized frontend DOM/modal/keyboard lifecycle management, capability-driven tier
  descriptors, `CliKernel`, Application SQL repository centralization (`SqlMenuRouteContextRepository`), and pinned
  outbound HTTP transport.

### Changed

- **Full-Stack SSR, APCu L1 Cache & PHP 8.4 Lazy DI Performance Architecture**: Enabled APCu L1 caching in
  `TierScopedCache` with race-safe atomic `FileCache` writes, adopted PHP 8.4 lazy DI proxies, pre-baked the full
  `App\` Composer classmap in `Dockerfile` (defaulting empty `APP_ENV` to `prod`), tuned OPcache SHM, batched CBAC
  checks, added SSR GridStack dashboard hydration, multi-column XHR DataGrid filter-tab switching, lazy search/icon
  hydration, duplicate-check deduplication, skipped unused legacy Record 360° queries, and trimmed form/theme scripts.

### Fixed

- **Mobile Record 360° Edit Flow, Workspace Create-Surface Swaps & Non-Destructive Template Sync**: Fixed mobile card
  headers and mobile Record 360° GridStack edit flows, preserved workspace create templates across HTMX surface swaps,
  hardened read-only i18n bundle loading, and ensured non-destructive `ViewTemplatePackageUpserter` synchronization.

---

## [0.0.12] - 2026-12-08 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.12`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Starting with `0.0.12`, each release distributes
> **strictly ONE self-contained universal archive** (`ammonly-v0.0.12.zip`, zero detached `.sig` / `.sha256` / `.sbom`
> sidecars) embedding the `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature, signed `manifest.json`, and CycloneDX 1.5
> `sbom.cdx.json` for both fresh installations and sequential `0.0.11 -> 0.0.12` in-place upgrades.

### Security

- **Service-Layer Profile MFA Step-Up & Exhaustive State-Changing Route Classification**: Enforced declarative Profile
  MFA step-up (`mfa_create`, `mfa_edit`, `mfa_delete`, `require_mfa`) across all CRUD, bulk action, merge, split,
  import, Kanban transition, and lock mutations (`ProfileMfaStepUpEnforcer` + `StateChangingRouteStepUpClassifier`),
  failing closed when MFA is required by the profile.
- **Session Resurrection Prevention, Origin Isolation & Impersonation Ceiling**: Prevented revoked sessions from being
  resurrected by concurrent in-flight writes in `SqlSessionHandler`, enforced configurable per-tier origin isolation
  with `__Host-` session cookies and quoted Nginx cookie-sanitizer maps, enforced a strict privilege ceiling on user
  impersonation and API key provisioning, and cleared browser storage via `Clear-Site-Data` on logout.
- **Two-Channel `Panel -> Tier` Attribution, API `secret_hash` & Guest Plane Allowlisting**: Bound cross-tier control
  plane calls to the acting operator instead of implicit superuser elevation, migrated system API secrets out of
  plaintext settings tables, restricted `/api/v1/guest/*` strictly to an explicit public route allowlist, and unified
  trusted proxy IP resolution (`ClientIpResolver`) inside `gate.php`.
- **Mandatory TUF Quorum, Embedded EOCD Signature Verification & Container Hardening**: Enforced mandatory package
  envelope and baseline signature verification across fresh ZIP installs, CLI/Web two-phase updates, and `dm-verity`
  file-integrity checks (including hotfixed files), added multi-signature root TUF keyring rotation thresholds, removed
  CLI password flags in favor of environment/stdin secrets, isolated per-tier Docker PHP-FPM networks and environments
  with `open_basedir`, pinned MariaDB `12.3.4` and Gotenberg security profiles, and pinned SSH host keys.
- **Per-Definition CBAC, BOLA, Field-Level Security & Declarative State Locks**: Resolved module access levels from
  each profile's assigned access definition rather than definition `1`, enforced `canRecord` BOLA and FLS across 360°
  workspace zones, widget queries, record timelines, relation pickers, e-mail threads, CMS cards, KB visibility, and
  analytical reports, preserved deny predicates when co-owner probes fail, and enforced declarative picklist state
  locks across bulk actions and invoice workflows.
- **Storefront B2B Verification, Sync Field Allowlists & Signed Audit Checkpoints**: Prevented unverified VAT ID
  registration from auto-linking accounts to existing B2B companies, replaced denylist replication with explicit sync
  column allowlists and bounded consent timestamps, added signed hash-chain retention checkpoints and CBAC-guarded
  GeoIP backfills, enforced e-mail-bound returns, PoW nonce replay caches, and RFC 8058 one-click unsubscribe across
  CRM and Shop, and added CRM `#104` product reviews synchronization.
- **Webmail S/MIME, CSP, Fail-Close AAD Encryption, PDF Sandboxing & Trusted Types**: Hardened MIME recursion limits,
  S/MIME verification, inbound scanner policies, system SMTP TLS verification, fail-close AAD secret encryption, theme
  CSS tokenization, scoped preview tokens, Gotenberg/template SSRF & sandbox guards, Trusted Types policy allowlists,
  and WebExtension sender/secret isolation.

### Changed

- **Single-File Universal `.zip` Distribution (Zero Sidecars)**: Streamlined `build_release.js` and release
  verification so `ammonly-v0.0.12.zip` embeds `manifest.json`, `sbom.cdx.json`, `from_version`, `files.delete`, and
  the `AMMONLY-ENVELOPE-v1:` Ed25519 EOCD signature inside one self-contained file without external sidecar artifacts.

### Fixed

- **DAV Device Guard, DAV Sync Base URL & Calendar Invitation RSVP Routing**: Wired `PermissionGuard` as a required
  dependency of `DavDeviceApiController`, resolved canonical server base URLs for CalDAV/CardDAV synchronization, and
  normalized public token route prefixes so Calendar RSVP and shared document/e-mail token links open without login
  redirects across all tiers.
- **Strict RFC 4180 CSV Escaping, URL Log Redaction & Login Error Allowlisting**: Switched tabular CSV readers and
  writers to strict RFC 4180 double-quote escaping to prevent spreadsheet formula breakout, stripped query strings and
  fragments from logged client error URLs, rejected backslashes in AI Copilot relative links, and restricted shop/auth
  login pages to allowlisted error codes.

---

## [0.0.11] - 2026-12-07 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.11`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Starting with `0.0.11`, the single universal
> archive `ammonly-v0.0.11.zip` (+ `.sig`) serves **both** fresh installations and sequential `0.0.10 -> 0.0.11`
> in-place upgrades (`./install.sh ammonly-v0.0.11.zip`, `php bin/yii system:update`, or `/panel/system/updates`).

### Changed

- **Unified Single-ZIP Release Distribution & Auto-Detected CLI Lifecycle (`ADR 0018`)**: Consolidated standalone fresh
  installations and sequential `v{A} -> v{B}` in-place upgrades into a single universal `ammonly-v{B}.zip` (`+ .sig`)
  archive embedding `from_version` and baseline `files.delete` (reducing release assets from 7 to 5), enforced
  sequential version-by-version upgrade validation by default across Web UI and CLI (with auditable CLI
  `--allow-unsupported-jump`), and added `InstallationModeDetector` so `./install.sh` and `php bin/install`
  automatically detect clean-host installation vs. existing-instance upgrade.

### Fixed

- **Webmail Sandboxed Srcdoc CSP, Context Strips & Reader Controls**: Prevented double HTML entity-encoding of CSP
  tokens (`default-src 'none'`, `script-src 'none'`) inside sandboxed message preview `srcdoc` frames under strict
  Trusted Types enforcement, separated security and CRM relation context bars above the e-mail message sheet, and
  synchronized BiDi direction cycling (`Auto -> LTR -> RTL`), quote collapsing, and dark reader paper controls.
- **PDF Print, Export And Builder Routes**: The route dispatcher passes a URL placeholder to the action
  parameter of the same name, but eight PDF routes named them differently (`{module}` for `$moduleName`, `{id}`
  for `$templateId` and `$queueId`). The route matched, the argument stayed empty and the request ended in 404,
  so the Print and Download PDF buttons on record forms, bulk PDF, record export, the template builder and the
  queue status did not work. The placeholders now carry the parameter names, and a test checks every routed action
  so a required parameter without a matching placeholder fails the build.
- **Mail Reputation And KSeF Logs On CRM And Helpdesk**: Mail reputation, its events and the KSeF sync log are
  declared as modules of the CRM and helpdesk tiers, but the control plane also lists the same names as its own
  configuration modules, and that list decided first. Every page of these modules answered 403 on CRM and
  helpdesk. A module the multi-tier catalog declares for a tier now runs on that tier, while every configuration
  module not declared there stays limited to the control plane.
- **Storefront Tables Read From CRM And Helpdesk**: Every tier container also builds the storefront plugin blocks,
  and that step replaced three core layout blocks (notification banner, AI copilot launcher, Google tag) with
  copies bound to the storefront tables. On every CRM and helpdesk page the AI copilot then queried
  `s_core_profile_actions`, which the tier's database user may not read, so the launcher failed to render and the
  error log filled up. The core blocks are now always the ones built for the active tier, and the storefront
  shortcode banner reads the notifications of the tier it is rendered on.
- **Administrator Login History, Login Map And Password Resets**: Actions reached through module route files did
  not receive the request's permission context, which the other pipelines attach. Controllers that read it,
  like the administrator security history panels, treated every signed-in user as anonymous and answered 401, so
  these panels stayed empty on the administrator page. Routed actions now get the context resolved from the
  session; a request without a signed-in user still gets an anonymous context and is refused.
- **Another Tier's Menu Items Opened Pages That Could Not Load**: In the panel, the detail and edit pages of a
  menu item that belongs to another tier (e.g. `/system/menu/4010?tier=shop`) asked that tier for a record page it
  does not serve, so they ended in an error. Menu items of other tiers are managed only in the menu board, so these
  pages now open the menu board for that tier. Menu items of the panel itself keep their own record pages. Modules
  get this behaviour through the new `board_managed_cross_tier` capability in the module catalogue configuration.
- **Option Labels Translated With Unrelated Words**: Select and grid options were translated by trying the label
  and the stored value in every catalogue, in any letter case and with the shared UI catalogue as a last resort. So
  the SMTP mechanism `LOGIN` showed as "Zaloguj się" (Sign in), "Product Return (14 days)" as "Wróć" (Back) and
  "External / Custom Link" as "Połącz" (Connect). Options now use only an exact match of their own label, or of
  their stored value in the option's own catalogue, and otherwise show the label unchanged. Labels that had only
  been translated by such a match now have their own Polish translation. A test covers every seeded option.
- **On/Off Settings That Could Not Be Switched Off**: About 70 template switches that default to "on" (e.g.
  breadcrumbs, the cookie banner, the terms checkbox, checkout steps, product tabs, article metadata, admin header
  and footer, inventory columns) used Twig's `default(true)`, which also replaces an explicit `false`, so turning
  the setting off had no effect. They now use the new `|flag(true)` filter: a missing, empty or `null` value keeps
  the default, while `false`, `0`, `'0'`, `'false'`, `'off'` and `'no'` are honoured. A test rejects
  `default(true)` in any template.
- **Blog RSS Button On Non-Indexed Storefronts**: The blog category page showed an "RSS Feed" button although the
  storefront was not indexable, and the feed it linked to answers 404 in that state. The template's check turned
  an explicit "not indexable" back into "indexable" (Twig's `default` filter also replaces `false`). It now uses
  the same check as the page head, and a test keeps templates from defaulting this flag to "indexable" again.
- **Administrator Tier Selector In Grids**: Data grids and other read requests release the session lock early.
  Afterwards the administrator's selected tier (e.g. Shop) was only seen if some later call happened to reopen the
  session, so one request could decide for the panel and then query the shop tables, which the panel's database
  user may not read, and the grid failed with a database error. The selected tier is now read from the released
  session too, so every step of a request uses the same tier. A target tier that answers 404 (no such record or
  module there) now gives the caller a 404 instead of a server error, without exposing the remote address.
- **Accessible (PDF/UA) Documents And PDF Language**: Accessible PDF output failed PDF/UA-1 validation because
  Chromium draws the "Page X of Y" margin counter and the page background without marking them as artifacts
  (veraPDF rule 7.1-3). Accessible output now leaves both out and passes veraPDF. PDF documents also always
  declared English and the title "Document" when the caller passed neither, although the rendered page (e.g. a
  Polish invoice or return statement) declared its own language and title; those are now taken from the page.
- **Storefront Links Behind A Shared Host**: A shop node treated itself as served from the host root, so behind
  a shared host (`example.com/shop`) its pages linked to `/cart`, `/account` and `/login` without the `/shop`
  folder, the theme stylesheet failed to load and the "Pages" menu entry answered 404. In addition, one storefront
  value (`hreflang_tags`) was not registered before Twig started rendering, and adding it stopped every value
  after it from reaching the page (base path, currency, country, menus). The folder is now taken from the request
  path by one tier-neutral resolver used by the layout, the storefront controllers and the menu routes, and all
  storefront values are registered at startup, guarded by a test that locks Twig before publishing them.
- **Record Pages Of Another Tier That Does Not Hold The Record**: When the control panel shows a record of another
  tier, it asks that tier for it. If the tier answered "not found" (for example a storefront menu item opened
  through the panel-only menu module), the error escaped and the page ended in a 500 error. A "not found" answer
  from the other tier is now a missing record and the page answers 404; other remote failures are reported as
  before.
- **Menu Item Edit Link Before A Record Is Chosen**: The menu item editor rendered its "Edit" link with `href="#"`
  until a target record was picked, and kept the old address after the record was cleared. The link now has no
  address and stays hidden until a record is chosen, and it is hidden again when the choice is cleared.

---

## [0.0.10] - 2026-12-07 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.10`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.10.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.9-to-0.0.10.zip` (+ `.sig`) for upgrading existing `0.0.9` preview instances.

### Security
- **Docker Image Security Updates & Upgrade Stack Reconciliation**: Pinned `nginx:1.30.8-alpine` (addressing
  CVE-2026-132779 CPU exhaustion with `ssl_early_data`), `gotenberg/gotenberg:9.12` across both production compose and
  installer-generated stacks, and Playwright `1.65.2` for E2E verification. Added `DockerComposeStackReconciler` so
  in-place upgrades automatically update `docker-compose.generated.yml` sidecar images and `tmpfs` mounts while
  preserving custom operator overrides.
- **Gotenberg 9 PDF Engine, Read-Only Container Hardening & XMP Conformance Guard**: Updated the PDF driver to
  Gotenberg 9 form fields (`nativeTaggedPdf` and `remediate` stage for `PDF/A-2b` / `PDF/UA-1`) while preserving
  `--chromium-disable-javascript` and IP/host pinning flags, verified `pdfaid` / `pdfuaid` XMP conformance markers
  fail-close on remote PDF/A & PDF/UA responses, and mounted a `64 MB` `noexec,nosuid` `tmpfs` at `/home/gotenberg` so
  Chromium runs cleanly under `read_only: true` root filesystems.
- **PHP Dependencies & Timing-Safe Authentication**: Upgraded Symfony components to `^8.2` (supported through July
  2027), PHPUnit to `13.5`, and PHPStan to `2.4`; unified constructor tier-prefix resolution via
  `TierPrefixResolver::explicitOrActive()` and unknown-account dummy hash verification via fail-close
  `PasswordTimingEqualizer`.
- **Webmail Sandboxed Iframe & Trusted Types Security Strip**: Restored sandboxed e-mail message rendering under strict
  Trusted Types CSP enforcement and unified the compact severity-aware S/MIME and sender-verification security strip.
- **Signed One-Click Newsletter Unsubscribe & Shop Guest CSRF**: Enforced cryptographically signed unsubscribe tokens
  across the cross-tier newsletter bridge and preserved CSRF dispatch on `/api/v1/shop/guest/*` routes in
  `ShopRouteDispatcher`.

### Added
- **Per-Tier Price Display Mode (`price_display_mode`)**: Added per-tier configuration for default net/gross display or
  locked net-only / gross-only pricing across B2B and B2C views.
- **4-Level CMS Display Options Cascade**: Implemented hierarchical display option inheritance
  (`global -> category -> menu -> article`), configurable article metadata info blocks (including publish dates),
  separate category tile intro vs. full category descriptions, per-article `icon_class` for Knowledge Base tiles, and
  consistent `show_*` presentation flags on article and category cards.
- **Cross-Tier Newsletter Bridge**: Added unidirectional cross-tier newsletter consent/subscription synchronization,
  bilingual (`en`/`pl`) transactional templates, signed one-click unsubscribe endpoints, and customer account
  preference controls.
- **Central 4-Tier Template Switcher & Storefront Controls**: Unified the template switcher plugin across all 4 tiers
  (including `shop`), separated public storefront `brand_name` from legal seller identity in `<title>` and Schema.org
  `Organization.name`, added `show_on` (`all` / `listing` / `detail`) scoping to layout widgets, added configurable
  `wishlist_enabled` and `show_mobile_bottom_nav` toggles, and added `style_config` flags for category hub and catalog
  CTA views.

### Changed
- **Relational Co-Owner Migration Completed (Physical `co_owners` Column Dropped)**: Completed the staged transition to
  relational `{prefix}core_record_co_owners` / `{table}_co_owners` tables across projections, relation batch enrichers,
  and indexed `EXISTS` / `NOT EXISTS` DataGrid filters (`CoOwnerFilterConditionBuilder`). Added
  `LegacyCoOwnersColumnDropReconciler` to backfill any remaining legacy JSON values before dropping physical
  `co_owners` columns on canonical and dynamic tables during upgrades while normalizing `co_owners` field metadata to
  UIType `7005`.
- **Tabler `1.8.1` Adaptive Contrast Shades**: Upgraded Tabler UI from `1.7.5` to `1.8.1` (`vendor-lock.json`) and
  migrated 28 stylesheet text color rules to adaptive `--tblr-{color}-text` tokens (`>= 6:1` contrast in light and dark
  modes), keeping `FrontendLibrariesLoader` in sync.
- **CRM Sidebar Organization & Compiled OpenAPI 3.1**: Moved `Mail` to the `Tools` section and `Sales Targets` to the
  end of `Sales` in CRM navigation, and retired the static `resources/openapi/openapi.json` snapshot in favor of the
  runtime-compiled 3-plane `OpenApiCatalogSpecBuilder`.

### Fixed
- **Sidebar Navigation Stability & Multi-Tier Menu Management**: Eliminated sidebar collapse/re-expand flicker on item
  navigation, resolved active tier prefixes dynamically in `SqlMenuManagementRepository` with remote cluster menu
  proxying, and deduplicated shifted pre-`0.0.6` CRM menu entries during upgrades.
- **Template `.zip` Import, Child Theme Partials & Immutable Token CSS**: Dispatched imported `.zip` template packages
  with `target_tier` to remote cluster nodes, unified 4-surface imported `.zip` shell resolution (including `shop`),
  included `theme.css` digests in immutable token CSS URLs with stale-slug redirects, and enabled parent theme partial
  inheritance for cloned child storefront themes.
- **Storefront Navigation, Catalog Filters, SEO & CMS Excerpts**: Omitted `show_in_menu = 0` items from storefront
  headers and mobile drawers, excluded zero-product CMS category trees from product catalog filters, honored
  `intro_display_mode` on list views, prioritized home menu item `meta_title` and `meta_description` per locale, sorted
  unfiltered `LatestArticlesWidgetBlock` items by publish date while excluding static pages, preserved angle-bracket
  words in plain-text article excerpts, and suppressed admin widget titles when `show_title = 0`.
- **Engine API, Cluster SEO Routing, Webmail UX & Release Packaging**: Exposed `{field}_raw` machine values alongside
  translated labels for unstyled picklist fields, routed signed remote `/cluster/indexing` requests on the System
  plane, prevented multi-theme Twig plugin blocks from locking per-request Storefront Twig globals (`hreflang_tags`,
  localized menus, and menu-scoped positions), synchronized `composer.lock` `content-hash` when stripping
  `require-dev` in release archives, and fixed Webmail Popper dropdown anchoring, rich HTML signature editing UX, live
  unread badge synchronization, and active mailbox rail highlighting.

---

## [0.0.9] - 2026-12-06 (Early Public Preview — Testing Only, Not for Production)

> [!WARNING]
> **Early Testing & Architecture Review Release (`v0.0.9`):** Intended strictly for sandbox evaluation and community
> security/architecture feedback — **not for live production use**. Use `ammonly-v0.0.9.{zip,tar.gz}` for fresh
> installations and `ammonly-update-0.0.8-to-0.0.9.zip` (+ `.sig`) for upgrading existing `0.0.8` preview instances.

### Security
- **Record Timeline Field Permissions**: The record audit timeline (API, HTMX and AI Copilot) returned old and new
  values, create payloads and delete snapshots of fields hidden by the actor's profile, together with the editor's IP
  address. Timeline events and field labels are now filtered by field-level read permission, updates that only
  touched hidden fields are omitted, and the IP address is returned only to actors who may view the audit log
  module.
- **Helpdesk Companies Tenant Isolation**: The Helpdesk `companies` module has no `company_id` column, so
  company-scoped customers could list, open and edit every client company. The tenant key is now resolved centrally
  (`HelpdeskTenantKeyPolicy`: the company row id) in grid filters, record access checks and `canRecord`.
- **Impersonation Session Revocation**: Session rows now record `impersonator_user_id`. Revoking, deactivating or
  changing the password of an impersonating administrator ends their impersonation session immediately, and
  revoking a user no longer ends an unrelated administrator's session that impersonates the same numeric id.
- **Account Lockout Abuse**: An attempt against a locked account no longer prolongs the lock, refused attempts no
  longer count towards the next lock, and a password brute-force lockout no longer signs the account owner out
  (sessions are still revoked when the second factor is brute-forced).
- **Lockout Threshold Bypass**: Failed logins are counted per account, so alternating between the username and
  the e-mail address no longer doubles the number of allowed guesses.
- **Storefront Registration Without E-mail Confirmation**: A self-registered storefront account was trusted as the
  owner of its e-mail address at once, so registering somebody else's address exposed the guest orders shared with
  that address (including the PDF) and the support tickets mirrored for it. New accounts are now created with a
  pending e-mail confirmation (`s_mod_user_email_verifications`): the welcome e-mail carries a confirmation link
  (`/shop/verify-email`, valid 48 hours, confirmed by `POST` only inside the session of the registered account), the
  account dashboard shows a reminder with a rate-limited resend, and the e-mail based order and ticket scopes stay
  closed until the address is confirmed. Redeeming an e-mailed password reset link also confirms the address and
  ends sessions opened before it. Existing accounts are unaffected.
- **Confirmation Links and Mail Scanners**: `/w/gate.php` no longer records the response on `GET`. Opening an
  e-mailed link shows a confirmation button and the event is recorded only on `POST`, so mail security scanners
  and link previewers can no longer trigger the workflow or burn the one-time link. Webhook senders must use
  `POST`.
- **Hotfix Rollback Protection**: A signed hotfix carried no base release and no expiry, so any hotfix ever signed
  stayed valid on every later release and could be replayed to revert files to an older revision. Hotfix manifests
  now sign `from_version` and `valid_until` (default 90 days, at most 180), and the updater applies a hotfix only
  to the exact release it was built for and only before it expires. Hotfix packages built before this change are
  rejected and must be rebuilt (`build_hotfix.js --base-version=<release>`).
- **Ingress Rate Limits**: The sign-in rate limit of the static Nginx gateway never applied (regex locations were
  shadowed by `^~ /panel`, `^~ /crm`, `^~ /helpdesk`, `^~ /shop`), and the installer-generated gateway used by real
  Docker installations had no request limits at all. Both now share one policy (`NginxRateLimitPolicy`): sign-in
  pages and API sign-in endpoints 10 requests/minute, telemetry 20/minute, API 30/second and `/w/gate.php`
  10/second per client address, answered with HTTP 429. The generated gateway also gained the sandboxed
  `/uploads/` headers and the `Permissions-Policy` header.
- **Secrets in Docker Image Layers**: `.dockerignore` did not exclude `config/settings/*.php`, `.env*`, secret
  env files or the generated compose and gateway files, so rebuilding the image on an installed host baked the
  database password, the application key and the API token into image layers. They are now excluded, and the
  release audit fails when a secret path hidden by `.gitignore` is missing from `.dockerignore`.
- **LIKE Wildcard Injection**: Search and filter values were bound into `LIKE` patterns without escaping in 21
  places (ticket actions, webmail recipients, e-mail association, menu and lockout lists, comment mentions,
  shop services and others), so typing `%` or `_` matched every row and forced full scans. All patterns are now
  built by `SqlParameterSanitizer::likeContains()`, and a guard test fails on any unescaped pattern.

### Changed
- **List Status Counts On Large Modules**: The status counts shown above a list are computed inside the
  record-access scope of the signed-in user. Only 13 of 345 record tables had an index that scope could use, so
  on a module with one million records the count took about 5.5 s for every user who is not a superuser. Every
  record table of every tier now has one index over status, owner and id (about 0.25 s for the same count). The
  index has a single definition, is added to existing tables during install and update, and is part of every
  newly created module table.
- **Tier-Neutral Module Manifests**: 80 module manifests (`Config/module.php`) spelled table names with a literal
  tier prefix (`'c_mod_contacts_records'`, `'p_core_module_records'`). They now build every table name through
  `AppTier` (`AppTier::from('crm')->moduleTable('contacts')`), so the prefix of a tier is defined in one place only.
  The loaded manifests are byte-identical to the previous ones.
- **Tier-Neutral Storefront SQL**: 52 storefront classes spelled the shop table prefix inside SQL strings
  (`` FROM `s_mod_orders_records` ``). They now take the prefix from `AppTier` (`{$shopPrefix}mod_orders_records`,
  `AppTier::shop()->moduleTable('orders')`); the generated SQL is unchanged.
- **Tier-Neutral Table Names in Core and Modules**: 167 further classes (sync, engine, installer, updater, record
  widgets and CRM/helpdesk/panel modules) no longer spell a tier prefix in SQL strings or table-name arguments; they
  take it from `AppTier`. The generated SQL is unchanged. The literal-prefix ratchet baseline is down to 122 files.
- **Central Security-Row Reader**: Record lock, pin, tag, many-to-many relation and inventory-parent checks each
  carried a private SELECT of the ownership columns and read co-owners from the JSON copy in the record row. They
  now call one reader (`RecordSecurityRowReader`), which defines the column allowlist once and reports co-owners
  (users and structures) from the co-owner table in the same statement.
  Record label lookups (reference fields, relation pickers) and e-mail edit checks read co-owners the same way, so
  a co-owner granted only in the co-owner table is now recognised there too. The same applies to the record
  timeline sources (comments, calendar, checklists, e-mails, audit entries) and to document access metadata.
- **360° Record View Catalog Lookups**: The 360° view read the module catalog once for the source module, once per
  relation target and once per parent link. It now reads the active modules of the tier in one query per request.
- **Global Search by Full-Text Index**: The word-based search modes (smart, all words, any word, partial) scanned
  every searchable module table with `LIKE '%term%'`. Each module table now has one full-text index over its
  searchable text columns and these modes match the beginning of words through it ("kowal" finds "Kowalski",
  "owal" does not). The exact-phrase mode keeps matching a character sequence anywhere in a field. Terms the
  index cannot answer faithfully (very short words, e-mail addresses, document numbers, quoted phrases) and
  users who may not read every indexed field are served by the previous substring scan. The index is created
  on installation, when a field is marked searchable and by the post-update finalizer, where it rebuilds the
  affected tables once.
- **Session Validation Query**: Every authenticated request read the signed-in user's row twice, once for the
  account and once for its organization scope. Both are now selected in one statement, still without caching,
  so a deactivated account or a changed password takes effect on the very next request.
- **Request Performance**: Shared-owner access checks are asked once per owner instead of once per listed record
  and use a single query; session validation, the menu and relation joins read table structure from
  the shared schema cache instead of querying the database catalog on every request; compiled
  translation catalogs are now used by the web bootstrap and are invalidated automatically when any translation
  source changes; the JS translation bundle is verified against its sources once per five minutes
  instead of on every page; the administrator login map resolves locations in one batch and shows
  the 200 most recent addresses.
- **Sync Transport Retention**: Delivered sync outbox, inbox and queue rows are removed after 30 days by the
  existing retention job (pending, claimed and failed rows are never removed), and the outbox claim reads rows in
  index order so a backlog no longer locks every pending row.
- **Record Lists**: Changing the page or the sort order no longer recounts the whole filtered record set; the
  list keeps the totals and status counts it already shows and refreshes them on every filter, search or data
  change.
- **Global Search**: A single non-numeric character is no longer searched across all modules, also for API and
  assistant callers.
- **Session Validation**: The organization attributes and structure memberships of the signed-in user are read
  with one statement instead of two on every request; the check stays live, nothing is cached.
- **Co-owner Table as Source of Truth**: Every update now copies co-owners that existed only in the legacy JSON
  column into the co-owner table (it only adds missing rows), and the helpdesk customer and structure
  repositories keep the table in step on every save, for every module that shares the records table.
- **Co-owner Access Checks Read the Table Only**: List and record permissions, owner-scope filters, bulk
  actions and widget aggregations no longer evaluate `JSON_CONTAINS` on the `co_owners` column; they use the
  indexed co-owner table. Record merge and the initial-user ownership transfer write the table as well.
- **Co-owner Substring Match in Process Analytics**: The reduced owner filter of process analytics matched
  co-owners with `LIKE '%5%'`, so user 5 was treated as a co-owner of records shared with user 15 or 50. Kanban,
  scoped calendar, import deduplication, process rhythm and process analytics now use one exact co-owner table
  predicate (`CoOwnerClauseBuilder::buildTablePredicate`).
- **Saved Filter Sharing**: A shared saved filter is offered to its co-owners from the co-owner table. The
  previous SQLite branch matched `LIKE '%7%'` on the JSON column, so it also matched users 17 and 70. No SQL
  statement in the application reads the `co_owners` JSON column any more; a guard test keeps it that way.
- **Co-owners in the Central Record Read**: The Engine record snapshot, which every CRUD module uses for access
  checks and update diffs, now reports co-owners from the co-owner table in the same statement that reads the
  record. Mailbox and e-mail visibility use the table as well. The update diff treats `[5,7]`, `["5","7"]` and
  an array with the same items as one value, so re-saving a record no longer logs a co-owner change.
- **Structure Co-owners**: An organization unit chosen as a co-owner was stored only in the JSON column, so its
  members could open the record but never saw it on lists. Structure co-owners are now written to the co-owner
  table on every save, copied there from existing records during the update, and returned by the record read.
  Merging records keeps the structure co-owners of all merged records instead of dropping them.
- **Co-owner Review Report**: `php bin/co-owner-report --tier=<tier>` lists co-owner table rows whose record has
  no co-owners in the legacy JSON column (left behind by the removal bug above). It is read-only; `--exclude`
  skips modules that keep co-owners in the table only and `--csv` prints the rows.

### Removed
- **Dead Authentication and Updater Code**: Removed the unused `LoginHandler`/`LoginCommand` pair (real sign-in
  runs through `AuthApiController`), the unused legacy manifest payload builder and the duplicated ZIP entry-name
  validator. A new ratchet (`unreferenced_class_guard.js`) fails when a production class is referenced only by
  its own tests.

### Fixed
- **Guest Sessions In The Sessions List**: A session nobody signed in to is stored with the authentication
  method `guest`, but the authentication-method dictionary had no such value, so the sessions list showed an
  unknown value for every anonymous visitor. The dictionary now has a `Guest (not signed in)` value on every
  tier, and the methods the code can store are defined in one place that a test compares with the seeded
  dictionary.
- **Account Lockout Search**: The lockout list search escapes `%` and `_` in the typed text but relied on the
  database default escape character; the escape is now stated in the query, so a login containing an
  underscore is found on every supported database driver.
- **Co-owner Removal**: Clearing all co-owners of a record left their rows in the co-owner table, so a removed
  co-owner kept access to the record; the table is now emptied together with the field.
- **MFA Device Sync**: The fallback check for registered security keys read a table name that no installation
  has, so on code paths without the dedicated credential repository a user who still had a security key was
  treated as having no second factor; the check now reads the real credentials table. Mail and PDF template lookups no
  longer probe table names that do not exist and use one table name on every tier.
- **SAML Pretty-Printed Assertions**: Signed SAML responses containing whitespace between elements (the default
  output of several identity providers) were rejected with a digest mismatch because blank text nodes were
  dropped before signature verification. The document is now loaded byte-faithfully.
- **Panel-Managed Layout Plugin Dictionaries on Isolated Workload Tiers**: Added `HostedModulePicklistSqlResolver` so
  `MetadataCatalogSyncService` applies the canonical picklist SQL of Panel-owned modules hosted on a workload tier
  (e.g. `layout_widgets` picklists `1304`/`1308`) with the tier prefix in missing-only mode. Upgraded `helpdesk`,
  `crm`, and `shop` nodes that cannot read `p_*` catalogs now receive new options such as `head-scripts`,
  `body-start`, and `google_tag`, so full `layout_widgets` saves no longer fail with `422`.
- **Isolated Workload-Node Dictionary Convergence**: Added `WorkloadDictionarySqlApplier`; workload tiers now also
  rebuild Panel profile dictionaries and picklists declared in any metadata SQL of hosted Panel modules (missing-only),
  matching fresh-install parity without reading `p_*`. Added the missing `ai_copilot_launcher` plugin type (picklist
  `1308`) used by the baseline AI Copilot plugins on all tiers.
- **Storefront Products & Services Engine Metadata**: Added declarative sections and field metadata for
  `shop_products` (`#120`) and `shop_services` (`#121`), so `POST /api/v1/shop/user/engine/shop_services` no longer
  fails with `500` on stripped `service_name` / `slug`; upgraded tiers receive the rows missing-only.
- **Single Service Storefront Template**: `/service/{slug}` now resolves `shop/service.twig` with theme inheritance;
  added view type `shop_service` to picklist `1295` and the default `shop_service_detail` view template on fresh
  installs and upgrades.
- **Compiled Metadata Cache Invalidation**: Mutating `system_fields`, `system_modules`, `system_sections`, or
  `system_picklists` through the Engine now purges the tier's compiled module metadata cache automatically.
- **Analytical Report Picklist Parameters**: `SqlReportParameterOptionsResolver` queried the non-existent
  `core_picklist_values` table, so picklist-backed report parameters rendered without options; it now reads
  `core_picklist_value_records`.
- **Seeded Records vs. Picklist Dictionaries**: Shipped menu entries, settings, UI types, actions, widgets, PDF
  templates, integrations, automation rules and storefront pages stored `single_select` values missing from their
  picklists, so a full-record save was rejected or silently dropped the value. The missing options now ship on
  fresh installs and upgrades, and CRON execution status fields use the boolean `auth_log_status` picklist.
- **Grace Window Add-On Currency**: An accessory added to an order held in a non-base currency was charged at the
  raw base-currency price. Add-ons are now converted with the order's frozen exchange rate, while B2B spend limits
  and trade credit are evaluated on base-currency amounts.
- **B2B Quote Currency**: Accepting a CRM quote issued in a non-base currency locked its prices as base-currency
  amounts. Quote lines are now converted to the base currency before they are locked into the cart, quotes in a
  currency the storefront does not sell are rejected, and storefront RFQs are stored in the base currency.
- **Payment Webhook Replay**: A re-delivered "paid" notification could settle a later Grace Window surcharge.
  Settled gateway transactions are now recorded per order (`s_mod_order_payment_transactions_records`) and a
  transaction id settles an order only once; "paid" notifications without a transaction id are rejected.
- **Concurrent Return Requests**: Return creation now locks the order row inside its transaction before the
  returned-quantity and refund-cap checks.
- **VAT ID Autofill Poisoning**: Companies self-declared at checkout are stored as unverified
  (`s_mod_companies_records.is_verified`) and are no longer served by the checkout VAT ID lookup; only companies
  shared from the CRM are verified.
- **Grace Window Tax Identity**: The billing VAT ID and company name can no longer be changed on reverse-charge,
  tax-exempt or VIES-verified orders, and the address update runs under an order row lock.
- **Reused SQL Placeholders**: Customer returns, complaints, product reviews, coupon creation, workflow run start
  and auto-closing of pending tickets reused a named SQL placeholder, which MariaDB rejects with native prepares
  (`HY093`). Each occurrence now has its own placeholder.
- **Picklist Value Id Collisions**: Several options reused the id of another picklist's option, which overwrote
  labels (SLA levels, ticket categories) and removed `inactive` / `testing` / `error` from `integration_status` on
  the CRM tier. Colliding options received unique ids.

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
