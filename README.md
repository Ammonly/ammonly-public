# Ammonly — Unified Business Operating System & Extensible Multi-Tier Platform

[![Status: v0.0.23 Preview — Not for Production][status-badge]](#early-public-preview-status-v0023)
[![PHP 8.6+][php-badge]](https://www.php.net/)
[![Database: MariaDB 12.3 LTS][db-badge]](https://mariadb.org/)
[![Framework: Yii3 + DDD][yii-badge]](https://yiiframework.com/)
[![API: OpenAPI 3.1][oas-badge]](#universal-no-code-engine-automation--ai-builder-sdk)
[![UI Themes: Light · Dark · High-Contrast 7:1][ui-badge]](#defense-in-depth-security--inclusive-ui-themes)
[![Security: Zero-Trust Tiers · CBAC · Ed25519][sec-badge]](#defense-in-depth-security--inclusive-ui-themes)
[![License: BUSL-1.1 → GPL-3.0][lic-badge]](LICENSE)

[status-badge]: public/assets/images/badges/status-preview.svg
[php-badge]: public/assets/images/badges/php-8.6.svg
[db-badge]: public/assets/images/badges/mariadb-12.3.svg
[yii-badge]: public/assets/images/badges/yii3-ddd.svg
[oas-badge]: public/assets/images/badges/openapi-3.1.svg
[ui-badge]: public/assets/images/badges/ui-themes.svg
[sec-badge]: public/assets/images/badges/security-zero-trust.svg
[lic-badge]: public/assets/images/badges/license-busl-gpl.svg
[terms-doc]: licenses/TERMS.md

> [!WARNING]
> **Early Public Preview (`v0.0.23`) — Testing & Evaluation Only (NOT for Production):**
> This is an **early public preview** of Ammonly, released specifically for **testing, community feedback, and early security & architectural review** — **do not deploy `v0.0.23` in live production environments**. While core multi-tier isolation, CBAC/BOLA security, the metadata engine, 360° record workspaces, installer, and signed updater are in place for inspection, several domain UI/UX refinements and workflow surfaces are still under active development.

---

> **Replace fragmented SaaS subscriptions, per-user seat fees, and fragile glue integrations with one self-hosted, sovereign business platform.**

**Ammonly** is a modular, multi-tier business operating system uniting **CRM**, **Customer Helpdesk**, **B2B/B2C E-Commerce & CMS**, and **Central Platform Governance** in a single, clean codebase powered by **PHP 8.6**, **Yii3**, **MariaDB 12.3 LTS**, **Twig 3.31**, and **HTMX**.

Deploy all **4 ready-to-run business tiers** out of the box — or start with just the subset you need today — onboard **unlimited employees, operators, and external clients** under predictable company-size pricing, and extend the platform with **any number of custom domain tiers** as your business evolves, without ever rewriting the core.

### Early Public Preview Status (`v0.0.23`)
- **Why We Published Early**: To open up our multi-tier architecture (`p_` / `h_` / `c_` / `s_`), universal metadata engine, API-First contracts, console cluster installer, and `Ed25519` updater for transparent **community feedback, architectural critique, and security testing** from day one.
- **What Is Ready to Test**: Multi-tier runtime & SQL isolation, capability-based authorization (`CBAC` + `BOLA` + Profile MFA), `54` `UITypes`, 3-column 360° record workspaces, CRUD/DataGrid/Kanban/Calendar engines, Webmail/CalDAV/CardDAV, Storefront/CMS foundations, `./install.sh` topologies, versionless hotfixes, and signed update rollbacks.
- **What Is Not Finished Yet**: **Do not use `v0.0.23` on production data.** Several user-experience layers — including additional visual UI polish across domain modules and final workflow ergonomics — are still being refined for upcoming releases.
- **KSeF e-Invoicing Status (Intentionally Hard-Blocked Draft Skeleton)**: Outbound communication with official production endpoints of the Polish National e-Invoice System (**KSeF**) is **unconditionally blocked in code** (`KsefEnvironmentSafetyGuard` permits only `mock`, `test`, and `demo` sandboxes). The FA(3) XML serializers, self-contained offline XSD validation subset (`resources/schemas/ksef/FA_3_v1-0E.xsd`, validated with `LIBXML_NONET` and zero external `xs:import` fetches), visualization layouts, and temporary storefront tax configuration included in `v0.0.23` are an **early architectural draft/skeleton** for community review only — full statutory KSeF 2.0 support (official full-tree XSD validation, production certificates, offline24/emergency modes, and cross-tier tax synchronization) requires deeper legal and technical analysis scheduled for a dedicated future milestone.
- **Where to Share Findings**: Post architecture, UX, and roadmap feedback in **[GitHub Discussions](https://github.com/Ammonly/ammonly-public/discussions)**, file reproducible bugs in **[GitHub Issues](https://github.com/Ammonly/ammonly-public/issues)**, and report security vulnerabilities privately to **`security@ammonly.com`** (see [`SECURITY.md`](SECURITY.md)).

---

## Why Download & Deploy Ammonly?

| Strategic Advantage | Business Value in Practice |
| :--- | :--- |
| **Stop Paying the "Per-User" SaaS Tax** | Flat subscription pricing based strictly on overall company size (`$0` Personal, from `$19/mo` Micro) — **unlimited** internal staff, operators, API tokens, helpdesk clients, and B2B buyers across every tier. |
| **4 Systems in One Cohesive Ecosystem** | Sales, invoicing, inventory, projects, IMAP/SMTP Webmail, CalDAV/CardDAV groupware, SLA support portal, and B2B/B2C e-commerce work natively together without costly, fragile third-party connectors. |
| **4 Built-In Tiers + Unlimited Custom Layers** | Ship immediately with **Panel**, **Helpdesk**, **CRM**, and **Shop**, then add new isolated business layers (Supplier Portal, Partner Hub, WMS/MES, HR Portal, Vertical Client Portals) on the exact same engine. |
| **100% Data Sovereignty & Zero Lock-In** | Self-host on a single VPS or a distributed multi-server cluster. Zero mandatory telemetry, zero DRM, full source-code transparency, 100% copyright ownership of custom modules, and automatic `GPL-3.0` transition. |
| **Tailor to Any Industry (No-Code + AI-Ready)** | Visual builders for modules, `54` built-in field archetypes (`UITypes`), layouts, KPI widgets, PDF printouts, and DAG workflows — plus **10 built-in AI Builder Playbooks** (`AGENTS.md`) for rapid customization. |
| **Enterprise Security & Zero-Migration Updates** | Strict per-tier container/session/SQL isolation, fail-close CBAC + BOLA authorization, MFA/SSO, S/MIME, **High-Contrast (`>= 7:1`)** & keyboard-friendly UI, declarative AST schema updates, and `Ed25519`-signed rollback-safe releases. |

---

## Multi-Tier Architecture: 4 Ready-to-Run Layers + Unlimited Custom Tiers

Most business software forces an uncomfortable trade-off: either a **monolithic all-in-one suite** (where external customers and storefront traffic share the same runtime and database credentials as internal financial data) or **disconnected SaaS silos** held together by brittle webhooks.

Ammonly eliminates that trade-off by separating business domains into **strictly isolated application tiers** that share a universal metadata engine and communicate exclusively over a controlled, signed data bus:

```mermaid
flowchart TB
    Ingress["Nginx 1.30 Ingress Gateway & TLS Termination"]

    subgraph BuiltIn["4 Built-In Business Tiers (Ready Out of the Box)"]
        P["1. Panel (/panel) — Governance & No-Code Builders"]
        H["2. Helpdesk (/helpdesk) — Client Support & SLA Portal"]
        C["3. CRM (/crm) — Sales, Billing, Projects & Mail"]
        S["4. Shop & CMS (/shop) — B2B/B2C Storefront & Content"]
    end

    subgraph Custom["Unlimited Custom Domain Tiers (Tier 5..N)"]
        N["+ Any Custom Tier (/vendor, /partner, /wms, /hr, /portal...)"]
    end

    subgraph Sync["Controlled Cross-Tier Boundary"]
        API["Signed REST Gateway (/api/v1/*) & Loop-Guarded Sync Engine"]
    end

    subgraph DB["Single Shared Database (Prefix-Isolated) OR Dedicated Per-Tier Servers"]
        DBP["p_* tables (usr_panel)"]
        DBH["h_* tables (usr_helpdesk)"]
        DBC["c_* tables (usr_crm)"]
        DBS["s_* tables (usr_shop)"]
        DBN["<x>_* tables (usr_<tier>)"]
    end

    Ingress --> P & H & C & S & N
    P & H & C & S & N <--> API
    P --> DBP
    H --> DBH
    C --> DBC
    S --> DBS
    N --> DBN
```

### 1. Four Ready-to-Run Tiers Included Out of the Box

Install the full 4-tier platform at once, or deploy a selective subset (such as `Panel + CRM` or `Panel + Shop`) on a modest VPS and activate or migrate remaining tiers onto dedicated servers whenever your workload demands it:

| Built-In Tier | Default Path | Runtime & DB Isolation | What It Delivers for Teams & Customers |
| :--- | :--- | :--- | :--- |
| **1. Panel** | `/panel` | `app_panel` · `p_*` · `usr_panel` | **Central Governance & Builder Studio**: Visual module, field, picklist, and layout builders; CBAC permission profiles & MFA policies; cross-tier sync rules; multi-server cluster pairing; security, session, and audit logs. |
| **2. Helpdesk** | `/helpdesk` | `app_helpdesk` · `h_*` · `usr_helpdesk` | **Customer Support & SLA Portal**: Dedicated external client portal strictly isolated by organization (`company_id`) for ticket submission, SLA contract tracking, service-time accounting, and structured support workflows. |
| **3. CRM** | `/crm` | `app_crm` · `c_*` · `usr_crm` | **Commercial & Workspace Operations**: Companies, contacts, sales pipelines, quotes, orders, invoicing, inventory, projects, Kanban boards, work-time tracking, **IMAP/SMTP Webmail (`S/MIME`)**, **CalDAV/CardDAV**, and GPS maps. |
| **4. Shop & CMS** | `/shop` | `app_shop` · `s_*` · `usr_shop` | **B2B/B2C E-Commerce & Web Presence**: High-speed storefront synchronized with live catalog, pricing, and stock; B2B/B2C checkout & customer portals; visual CMS page/layout builder (`?tp=1`), `Schema.org` SEO, and merchant feeds. |

### 2. Add Any Additional Layer (`Tier 5..N`) as Your Business Grows

The 4 built-in tiers are **not a hardcoded architectural limit**. Every tier is instantiated through Ammonly's declarative **Tier Profile Contract** (`profiles/<tier>/` for built-in tiers and `extensions/<slug>/tiers/<tier>/` for custom extension tiers — see [`EXTENDING.md`](EXTENDING.md)). Without modifying core engine classes, your team or implementation partner can spin up entirely new, isolated business layers that automatically inherit universal CRUD, 54 UITypes, CBAC permissions, DataGrid/Kanban/Calendar views, REST APIs, and cross-tier synchronization:

| Example Custom Tier | Path & Prefix | Typical Business Scenario |
| :--- | :--- | :--- |
| **Supplier & Procurement Portal** | `/vendor` (`v_*`) | Vendor onboarding, RFQ bidding, purchase-order confirmations, delivery slot booking, and supplier invoice submission — completely isolated from internal CRM data. |
| **Partner, Dealer & Franchise Hub** | `/partner` (`pt_*`) | Deal registration, partner-tier wholesale pricing, rebate/commission statements, and co-branded sales enablement for external channel networks. |
| **Warehouse, Production & Field Ops** | `/wms` / `/mes` (`w_*`) | Touch- and scanner-friendly interfaces for warehouse picking, batch traceability, manufacturing work orders, quality inspections, and mobile field-service protocols. |
| **Employee Self-Service & HR Portal** | `/hr` (`hr_*`) | Leave requests, shift schedules, expense claims, onboarding checklists, and internal policy acknowledgments without exposing commercial CRM modules. |
| **Industry-Specific Client Portals** | `/portal` (`x_*`) | Dedicated portals for healthcare patients, university students, real-estate tenants, logistics shippers, or association members running under their own domain and security boundary. |

---

## Complete Business Capabilities (`121` Modules Out of the Box)

### Sales, CRM, Finance & Inventory
- **360° Commercial Lifecycle**: Lead capture, organizations & contacts, sales opportunities, configurable multi-currency quotes (`brick/money`), orders, invoices, tax & discount matrices, and automated numbering prefixes.
- **Products, Stock & Field Operations**: Product and service catalogs (with strict `is_for_sale` storefront gating), multi-warehouse inventory movements, supplier records, project management, work-time logs, and interactive GeoIP / GPS map views.

### Built-In Omnichannel Communications, Groupware & PDF Engine
- **Enterprise Webmail Client**: Multi-mailbox IMAP pipelining & SMTP, OAuth2 PKCE authentication, **S/MIME digital signing & encryption**, ManageSieve server-side filtering, and sender reputation telemetry (SPF / RBL / CERT feeds).
- **Native CalDAV & CardDAV Sync**: Synchronize calendars, meetings, and business contacts natively with macOS, iOS (instant `.mobileconfig` profile), Android, Thunderbird, and Outlook.
- **Print-Ready Document Generation**: Visual template compiler with isolated headless Chromium / Gotenberg PDF rendering for invoices, commercial offers, contracts, and service reports.

### Universal No-Code Engine, Automation & AI Builder SDK
- **6-Surface UIType Pipeline (`54` Built-In Archetypes)**: Every business field type (currencies, decimal & tax rates, phone, encrypted secrets, `1:M` / `M:M` / polymorphic relations, shared-email external ACLs, sanitized HTML, multi-image galleries) works seamlessly across SQL DDL, DTO validation, Twig forms, live DataGrid filters/tabs, KPI widgets, OpenAPI 3.1 endpoints, and CSV/XLSX DataExchange.
- **Declarative Workflows & Internationalization**: Visual DAG workflow automation, scheduled per-tier CRON tasks, and installable sharded language packs (`EN`, `PL` + custom industry terminology).

### Defense-in-Depth Security & Inclusive UI Themes
- **Zero-Bypass Capability Authorization (CBAC + BOLA)**: Fine-grained permissions across **Access**, **Profiles**, **Actions**, and **Users** (`canView`, `canTool`, `canField`, `canAction`, `canRecord`) with declarative step-up Profile MFA (`TOTP`), SSO providers, and audited impersonation.
- **OWASP-Aligned Hardening & High-Contrast UI**: Recursive PSR-15 input sanitization, DTO hydration (`yiisoft/hydrator-validator`), `AES-256-GCM` secret storage, `SsrfGuard` IP-pinning, CSP Level 3, semantic HTML5 landmarks with keyboard navigation, and built-in **Light, Dark & High-Contrast (`>= 7:1`)** WCAG-oriented themes.

---

## System & Infrastructure Requirements

> [!TIP]
> **Zero Host Dependencies in Docker Mode (`./install.sh`):**
> On a clean **Ubuntu 24.04 LTS** or **Debian 12+** server, you do **not** need PHP, Composer, or MariaDB pre-installed on the host. Running `sudo ./install.sh` automatically installs Docker Engine and launches the pre-tuned **PHP 8.6-FPM + MariaDB 12.3 LTS + Nginx 1.30** container stack in minutes.

| Infrastructure Layer | Recommended Production Stack | Minimum Supported Specification |
| :--- | :--- | :--- |
| **Operating System** | **64-bit Linux** (`Ubuntu 24.04 LTS` / `Debian 12+` with `systemd`) | Any modern 64-bit Linux; **Windows 10/11 + WSL 2** for local development |
| **CPU & Memory (RAM)** | **`>= 2 vCPU`** · **`>= 4 GB RAM`** | `1 vCPU` · `2 GB RAM` (`PHP memory_limit >= 128M` FPM; `512M` recommended for CLI) |
| **Disk Storage** | **`>= 10 GB` SSD / NVMe** free space | `5 GB` free space |
| **PHP Runtime** | **PHP `8.6`** (`>= 8.6.0`, Zend Engine 4.6 with built-in OPcache, JIT & APCu) | Native Host CLI/FPM: **PHP `8.6+`** (`>= 8.6.0`, `strict_types=1`; Docker mode requires zero host PHP) |
| **PHP Extensions** *(Native)* | `pdo_mysql`, `intl`, `mbstring`, `openssl`, `sodium`, `curl`, `zip`, `gd`, `bcmath`, `fileinfo`, `opcache` (`>= 128M`), `apcu` (`>= 32M`) | Core extensions required (`apcu` optional — automatically falls back to file cache) |
| **Database Engine** | **MariaDB `12.3 LTS`** (or **MySQL `>= 8.4 LTS`**), `InnoDB`, `utf8mb4` | MariaDB `10.6+` / MySQL `8.0+` (`InnoDB`, `utf8mb4`, `>= 100` max connections) |
| **Web Server & TLS** | **Nginx `1.30+`** · **HTTPS (`TLS 1.2+` / `HTTP/2`)** (Let's Encrypt ACME, 4096-bit Cluster CA, or custom PEM) | Nginx or Apache with PHP-FPM · HTTPS (`TLS 1.2+`) |
| **Frontend & Browser** | SSR **Twig `3.31`** + **HTMX** + **Bootstrap `5.3.9` / Tabler Fluid UI** · Evergreen Browser (`>= 1920x1080` & Mobile) | Any modern `ES2022+` browser with Cookies & WebStorage enabled (`>= 1280x720`) |

---

## Distribution Layout & Built-In AI Builder Playbooks

```text
ammonly/
├── .agents/skills/             # Task-driven AI Agent playbooks (add-module, fields, sync, PDF, shop...)
├── AGENTS.md                   # Root AI Builder Guide recognized automatically by AI coding assistants
├── bin/                        # Production CLI tools: install, clear-cache, cron, backup-db, logs, yii
├── config/                     # Yii3 DI container providers, HTTP/console runners, routes & keyring
├── licenses/                   # Production use & subscription terms (TERMS.md) + target GNU GPL-3.0
├── profiles/                   # Per-tier bootstrap & declarative base SQL (panel, helpdesk, crm, shop...)
├── public/                     # Webroot (index.php) & bundled static assets (Tabler, Ammonly CSS/JS)
├── resources/                  # SSR Twig templates, themes, OpenAPI 3.1 contract & sharded i18n catalogs
├── src/
│   ├── Core/                   # Shared infrastructure & domain subsystems (Engine, Access, Sync, Updater...)
│   └── Modules/                # 121 modular business & platform domains (Admin, Helpdesk, User/CRM, Shop...)
└── LICENSE                     # Business Source License 1.1 (BUSL-1.1) primary license text
```

> [!NOTE]
> **AI-Ready Platform Customization (`AGENTS.md` & `.agents/skills/`):**
> Every Ammonly release includes clean, self-contained **Agent Builder Playbooks** (`add-module`, `customize-fields-and-picklists`, `configure-roles-and-permissions`, `configure-cross-tier-sync`, `build-workflow-automation`, `customize-pdf-and-email-templates`, `customize-shop-storefront-and-cms`, `add-api-and-integrations`, `customize-translations-and-labels`, `deploy-and-cluster-setup`) so AI coding assistants can extend modules, fields, workflows, and layouts directly for your organization using collision-free IDs (`>= 10000`).

---

## Quick Start & Deployment

Ammonly supports **3 production topologies** out of the box — **`single-server`** (shared prefix-isolated MariaDB 12.3), **`distributed-ssh`** (automated multi-server provisioning), and **`standalone-node`** (independent per-tier servers paired via `AMMONLY-JOIN-v1` tokens). See [`.agents/skills/deploy-and-cluster-setup/SKILL.md`](.agents/skills/deploy-and-cluster-setup/SKILL.md) for the complete cluster guide.

### Option A: Unified Console Installer (`./install.sh` — Interactive Wizard or Blueprint)
```bash
sudo unzip ammonly-v*.zip -d /opt && cd /opt/ammonly
sudo chmod +x install.sh && sudo ./install.sh
# Or unattended CI/IaC blueprint with non-destructive preflight verification:
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --dry-run
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --non-interactive
```

### Option B: Direct Native Host CLI Installation (`php bin/install`)
```bash
sudo unzip ammonly-v*.zip -d /var/www && cd /var/www/ammonly
# Note: vendor/ is pre-bundled in release ZIPs; run composer install --no-dev only on Git checkouts.

# Non-interactive clean multi-tier installation (all 4 built-in tiers):
AMMONLY_DB_ADMIN_PASS="YourRootDbPassword!" \
AMMONLY_ADMIN_PASS="YourStrongAdminPass123!" \
php bin/install --default --email="admin@company.local" --db-admin-user=root -v

# Optional: remove one-shot installer entrypoints (install.sh and bin/install) while retaining runtime Updater & cluster CLI tools
# (after cleanup, use `php bin/yii cluster:status` and `php bin/yii system:update <archive.zip> --force`):
php bin/post-install-cleanup.php
```

### Option C: Local Evaluation on Windows 10/11 via WSL 2 (Ubuntu 24.04 LTS)
```powershell
# 1. Install WSL 2 with Ubuntu 24.04 LTS (PowerShell as Administrator; reboot if prompted):
wsl --install -d Ubuntu-24.04

# 2. Inside Ubuntu WSL 2, unpack the release archive and launch the unified installer:
wsl -d Ubuntu-24.04 -- bash -lc "sudo unzip ammonly-v*.zip -d /opt && cd /opt/ammonly && sudo chmod +x install.sh && sudo ./install.sh"
```

### Per-Tier Scheduled Jobs (CRON) & Unified Backup
```cron
* * * * * php /var/www/ammonly/bin/cron --tier=panel >/dev/null 2>&1
* * * * * php /var/www/ammonly/bin/cron --tier=helpdesk >/dev/null 2>&1
* * * * * php /var/www/ammonly/bin/cron --tier=crm >/dev/null 2>&1
* * * * * php /var/www/ammonly/bin/cron --tier=shop >/dev/null 2>&1
0 2 * * * php /var/www/ammonly/bin/backup-db >/dev/null 2>&1
```

---

## Declarative Schema Evolution & CLI Administration

Ammonly applies schema, metadata, and platform updates without sequential migration files:

```bash
# Check and apply declarative SQL schema changes without losing data:
php bin/yii system:update --check-schema
php bin/yii system:update --fix-schema

# Synchronize module/field/menu metadata across tiers and clear caches:
php bin/yii system:update --sync-metadata
php bin/clear-cache

# Inspect cluster/tier status (use `php bin/yii cluster:status` after `post-install-cleanup.php` removes `bin/install`):
php bin/install --status
php bin/yii cluster:status

# Apply an Ed25519-signed universal release archive sequentially version-by-version
# (via ./install.sh, `php bin/yii system:update` when `install.sh` was removed by `post-install-cleanup.php`, or /panel/system/updates):
sudo AMMONLY_DB_ADMIN_PASS="YourSchemaAdminPass!" ./install.sh ammonly-v0.0.23.zip --force
sudo ./install.sh ammonly-v0.0.23.zip --secrets=.secrets.env --force
AMMONLY_DB_ADMIN_PASS="YourSchemaAdminPass!" php bin/yii system:update ammonly-v0.0.23.zip --force
```

### Zero-Legacy Core & Source-Version Transition Hotfixes

- **Clean Universal Releases**: Core `src/` and universal `ammonly-v{VERSION}.zip` archives remain 100% free of
  historical version-specific migration classes (`extensions/release/transitions/` is intentionally empty in git and in
  universal release archives).
- **Signed Transition Hotfixes (`ammonly-hotfix-v{A}-<slug>.zip`)**: Whenever a supported `v{A} -> v{B}` upgrade step
  requires a one-shot data or schema bridge, a lightweight signed hotfix (`from_version: "{A}"`, optionally enforced via
  `required_hotfixes` in `v{B}`'s signed `manifest.json`) is attached to the **source** release `v{A}`. Applying the
  hotfix on `v{A}` stages `UpgradeTransitionInterface` hooks in `extensions/release/transitions/*.php`, which execute
  during the `v{B}` update and are automatically purged back to `0` files upon finalization:
  ```bash
  php bin/yii system:update ammonly-hotfix-v{A}-<slug>.zip --force
  AMMONLY_DB_ADMIN_PASS="YourSchemaAdminPass!" php bin/yii system:update ammonly-v{B}.zip --force
  ```
- **`0.0.x` Early Public Preview Policy (Forward-Only)**: Because `0.0.x` releases are strictly for non-production
  sandbox evaluation, schema changes evolve forward without shipping retroactive data-migration hotfixes for retired
  `0.0.x` preview tables.

---

## Licensing & Security

### Licensing (`BUSL-1.1` → `GNU GPL v3.0`)
Ammonly is licensed under the **[Business Source License 1.1 (`BUSL-1.1`)](LICENSE)**, combining full source-code freedom with sustainable commercial development and an automatic open-source transition:

- **[`LICENSE`](LICENSE) — Primary License (`BUSL-1.1`)**: Grants everyone unrestricted rights to copy, modify, create derivative works, and run Ammonly for **non-production use** (development, CI/CD, evaluation, staging, and agency or freelancer implementation work for clients), plus an Additional Use Grant for free production tiers.
- **[`licenses/TERMS.md`](licenses/TERMS.md) — Production Use & Subscription Terms**:
  - **Flat Per-Company-Size Pricing (Never Per User)**: Subscription fees depend strictly on overall entity size — **never** per user, seat, operator, or customer account. Every tier includes **unlimited user accounts**.
  - **Free (`$0`) Production Use**: **Personal** (natural persons exclusively for personal, household, hobby, or educational non-commercial use).
  - **Commercial Subscriptions (Net USD)**: **Micro** (`< 10` staff, `<= EUR 2M`): `$19/mo` or `$190/yr` · **Small** (`< 50` staff, `<= EUR 10M`): `$69/mo` or `$690/yr` · **Medium** (`< 250` staff, `<= EUR 50M` turnover / `EUR 43M` balance): `$249/mo` or `$2,490/yr` · **Large** (`>= 250` staff): `$799/mo` or `$7,990/yr` via **https://ammonly.com**.
  - **Zero DRM & 100% Ownership of Custom Code**: Zero mandatory telemetry; one subscription covers **unlimited** users and internal production instances per legal entity, and you retain 100% copyright to your custom modules and plugins (keep `LICENSE`, `licenses/TERMS.md`, and `licenses/LICENSE-GPL` intact).
- **[`licenses/LICENSE-GPL`](licenses/LICENSE-GPL) — Open-Source Transition (`GPL-3.0-or-later`)**: On the **fourth anniversary** of first publication of each specific version, that version automatically transitions to the **GNU General Public License v3.0 or later**.

### Vulnerability Disclosure
- Never report security issues in public issue trackers. Contact **`security@ammonly.com`** directly for responsible disclosure.
