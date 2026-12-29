# Contributing to Ammonly

Thank you for your interest in contributing to **Ammonly**! Ammonly welcomes focused bug fixes, security hardening,
accessibility improvements, translations, documentation updates, and well-scoped platform capabilities.

For setup questions, self-hosting troubleshooting, or open-ended brainstorming, start in
**[GitHub Discussions](https://github.com/Ammonly/ammonly-public/discussions)** first (`SUPPORT.md`). For security
vulnerabilities, never open a public issue or PR — follow [`SECURITY.md`](SECURITY.md).

---

## Contribution Scope

Before proposing a feature or opening a Pull Request, verify how your change fits Ammonly's architectural boundaries:

### 1. Clean Core (`origin = 'core'`) vs. Organization Extensions (`extensions/<slug>/`)
- **In Scope for Core**: Universal multi-tier engine improvements, bug fixes across the 3 built-in tiers (`panel`,
  `workspace`, `cms`, declared in `config/tiers.php`), universal `UITypes` (`UiTypeId` `1001..9001`), OpenAPI 3.1
  parity, installer/cluster reliability, two-phase `Ed25519` updater safety, WCAG 2.2 AA/AAA accessibility, performance
  optimizations, and language packs.
- **Keep as Custom Extensions (`extensions/custom/` or `extensions/<slug>/`)**: Organization-specific tables, bespoke
  vertical workflows, country-only proprietary connectors, or custom branding belong in isolated extension packages with
  `origin = 'custom' | 'extension'` metadata rows (see `AGENTS.md`, `EXTENDING.md`, and `.agents/skills/*`). Share those
  in [Discussions -> Show and tell](https://github.com/Ammonly/ammonly-public/discussions/categories/show-and-tell)!
- **Zero Demo Bloat in Core**: Core schemas and classes must never include demo seed rows, mock accounts, hardcoded
  credentials, or external CDN dependencies.

### 2. Fail-Closed Security & Multi-Tier Isolation Rules
Every change must preserve Ammonly's defense-in-depth invariants; PRs that weaken any boundary below cannot be merged:
1. **Strict Tier Isolation (`t1_`, `t2_`, `t3_`)**: Presentation and domain layers of one tier never query another
   tier's tables directly. Cross-tier data exchange flows strictly through Panel-orchestrated `/api/v1/{tier}/system/*`
   gateways (`OneWayPanelSyncHubService` + `LocalTierSyncOutboxInboxService`) and loop-guarded `SyncExecutionContext`.
2. **Unified Record Lifecycle (`special_access`)**: Entity tables use `special_access` (`UIType 6010`, Picklist `80`:
   `1 = Available`, `0 = Blocked`, `2 = Archived`, `3 = Deleted`). Never introduce `is_active` or `is_deleted` columns.
3. **API-First & Centralized DTO Validation**: Controllers must never inject `PDO`/`Sql*Repository` directly or parse
   raw `php://input` / `json_decode()`. Validate inputs through `final readonly` DTOs (`RequestValidationService`) and
   keep `ApiMethodCatalog` (`Baseline*MethodRegistrar`) synchronized 1:1 with `/api/v1/*` routes.
4. **Capability-Based Authorization (`PermissionGuard` CBAC + BOLA)**: Enforce `canView`, `canTool`, `canField`,
   `canAction`, and `canRecord()` (including capability-driven `company_isolation` and Profile MFA step-up) before any
   mutation. Hardcoded role names or superuser bypasses outside `PermissionGuard` are forbidden.
5. **SSRF, SQL & Path Safety**: Pin outbound network sockets via `SsrfGuard`, bind SQL parameters (`:param`) and quote
   identifiers via `SqlIdentifierValidator`, resolve filesystem paths via `SafeStoragePathResolver`, and sanitize rich
   HTML via `HtmlSanitizerService` (never alias unescaped `|raw` variables in Twig).
6. **Zero Sequential Migrations & 3-Level Module Packs**: Never create `migrations/*.php` files. Author idempotent
   declarative DDL directly in `profiles/<tier>/sql/*.sql` and `src/Modules/*/*/*/Infrastructure/Sql/*.sql` reconciled
   by `DeclarativeSchemaSynchronizer` (with zero optional cross-pack SQL foreign keys).

---

## Code Standards & Verification

1. **English Only**: All PHP, SQL, JS, CSS, Twig, comments, commit messages, and Markdown files must be in **English**.
2. **Strict Size & Complexity Budgets**:
   - Maximum **120 characters per line** across PHP, Twig, JS, CSS, SQL, YAML, and Markdown.
   - Maximum **400 lines per file** (proactive target `<= 385` lines) and Cognitive Complexity `<= 15` per method.
   - `declare(strict_types=1);` and `defined('AMMONLY_APP') || exit(...);` in every PHP class file.
3. **Local Verification Before Opening a PR**:
   ```bash
   composer validate --strict
   composer audit --locked
   php bin/yii system:update --check-schema
   find src profiles -name "*.php" -print0 | xargs -0 -n1 php -l
   ```
   > **Note on Clean Core Release Packaging (`--no-dev`)**: Public release archives and `ammonly-public` snapshots ship
   > strictly as a **Clean Core** production tree (`composer install --no-dev`, with `tests/`, `require-dev`, and
   > internal QA runners intentionally stripped to minimize attack surface and archive footprint). Contributors may
   > verify PHP syntax (`php -l`), schema parity (`--check-schema`), and runtime reproduction steps locally; when you
   > submit a PR, core maintainers execute the full automated PHPStan, PHPUnit, MariaDB integration, and multi-tier
   > HTTP security contract matrix against your branch prior to merge. Include clear reproduction steps for both
   > positive and negative (`401`/`403`/BOLA/`422`) paths in your Pull Request description.

---

## Reporting Issues

Choose the structured Issue Form in [New Issue](https://github.com/Ammonly/ammonly-public/issues/new/choose) that fits
your report:
- Report **one primary behavior per issue** and ground expectations in documented contracts or observed output.
- Distinguish clearly between **executed reproductions** and **source-only observations** (never claim runtime results
  you did not execute; write `NOT_ENOUGH_INFO` where details are unavailable).
- **Redact all secrets**: never paste `.secrets.env`, `config/settings/*.php`, `storage/app.key`, API tokens, or real
  customer data.

---

## Pull Request Ownership, AI Assistance & Licensing

- **Human Ownership**: AI-assisted contributions are welcome, provided a human author reviews every line of the final
  diff, verifies runtime behavior against edge cases, and takes full responsibility for accuracy and security.
- **Conventional Commits**: Format commit titles as `feat(scope): ...`, `fix(scope): ...`, `refactor(scope): ...`,
  `docs(scope): ...`, or `perf(scope): ...`.
- **Licensing & Relicensing Grant ([`licenses/CLA.md`](licenses/CLA.md))**: Pull Requests without an accepted CLA
  checkbox will not be merged. By submitting a contribution and checking the **CLA & Relicensing Grant** box in the Pull
  Request template, you confirm that you hold all necessary legal and licensing rights to the submitted code and
  irrevocably grant `ammonly.com` permission to include, modify, and distribute it under the current licensing model
  (`LICENSE`, `licenses/TERMS.md`, and `licenses/LICENSE-GPL`) as well as under **any other license** under which
  `ammonly.com` distributes the system in the future, in accordance with [`licenses/CLA.md`](licenses/CLA.md).
