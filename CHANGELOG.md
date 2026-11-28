# Changelog

All notable changes to the **Ammonly** platform are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
