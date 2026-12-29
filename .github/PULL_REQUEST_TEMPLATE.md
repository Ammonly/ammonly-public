## Summary
<!-- Concisely describe the problem solved or capability introduced by this Pull Request. -->

## Related Issue or Discussion
<!-- Link using Refs #123 so issues stay open on main until the next release (never use Fixes/Closes #N on main). -->

## Type of Change
- [ ] `fix`: Bug fix (non-breaking fix with regression verification)
- [ ] `feat`: New capability or enhancement aligned with `CONTRIBUTING.md#contribution-scope`
- [ ] `security`: Authorization, validation, cryptography, or transport hardening
- [ ] `refactor` / `perf`: Internal architecture or query/bundle optimization
- [ ] `docs` / `i18n`: Documentation, OpenAPI 3.1 contract, AI Builder skill, or translation update
- [ ] `test` / `ci` / `chore`: Tests, CI workflows, build tooling, or maintenance

## Affected Tiers & Subsystems
- [ ] `panel` (`t1_*`) — Control Plane, Builders, Access, Updater, Cluster
- [ ] `workspace` (`t2_*`) — Sales, Accounting, LineItems, Catalog, Projects, Support, Desk/Webmail, DAV
- [ ] `cms` (`t3_*`) — Public Website, CMS Pages, Forms, B2B/B2C E-Commerce, Layout Positions (`?tp=1`), SEO
- [ ] Shared Core Engine / Installer / Declarative SQL / UITypes
- [ ] Custom Tier (`config/tiers.php` or `extensions/<slug>/tiers/<tier>/`, `t{id}_`)
- [ ] CI / Tooling / Documentation / Packaging

## Architectural & Security Checklist
- [ ] **Contribution Scope & Human Review**: Reviewed the full diff personally and verified alignment with
      [`CONTRIBUTING.md#contribution-scope`](CONTRIBUTING.md#contribution-scope).
- [ ] **Code Limits & Strict Types**: All touched files obey `<= 120` chars/line, `<= 400` lines/file (`<= 385`
      target), Cognitive Complexity `<= 15`, English-only identifiers/comments, `declare(strict_types=1);`, and
      `defined('AMMONLY_APP') || exit(...);`.
- [ ] **Tier Isolation & Lifecycle**: Zero cross-tier SQL joins; entity tables use `special_access` (`UIType 6010`);
      zero sequential migration files; zero `Legacy*` migration classes in `src/`.
- [ ] **Validation, CBAC & BOLA**: Inputs hydrated via DTOs (`RequestValidationService`); endpoints enforce
      `PermissionGuard` (`canView`/`canAction`/`canRecord`), CSRF protection, `SafeStoragePathResolver`,
      `HtmlSanitizerService`, `ClientIpResolver`, and `SsrfGuard` where applicable.
- [ ] **OpenAPI & UI Themes**: Any `/api/v1/*` change matches `ApiMethodCatalog` (`OpenApiCatalogSpecBuilder`) 1:1; UI
      changes work in Light, Dark, and High-Contrast (`wcag`) themes.
- [ ] **Zero Secrets**: Confirmed zero credentials, tokens, private keys, or live domain/IP leaks in the diff.

## Contributor License Agreement & Relicensing Grant (Required)
<!-- Pull Requests cannot be merged unless this verbatim declaration is checked [x] and any co-authors sign off. -->
- [ ] **CLA & Relicensing Grant (`licenses/CLA.md` v1.0)**: I confirm that I hold all necessary legal and licensing
      rights to submit this contribution, and I irrevocably grant `ammonly.com` permission to include, modify, and
      distribute it under the current repository license (`LICENSE`, `licenses/TERMS.md`, `licenses/LICENSE-GPL`) as
      well as under any other open-source, source-available, or commercial license under which `ammonly.com` distributes
      the system, in accordance with [`licenses/CLA.md`](licenses/CLA.md).

## Verification Evidence
<!-- Paste the exact commands executed, test results (including 401/403/BOLA/422 negative checks), or screenshots. -->
```text
Paste verification commands and observed output here
```
