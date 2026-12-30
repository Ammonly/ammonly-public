---
name: add-api-and-integrations
description: >-
  Build custom REST API v1 endpoints, OpenAPI specs, API key scopes, outbound integrations, and HMAC webhooks.
---

# Build REST API Endpoints & External Integrations (`add-api-and-integrations`)

Use this playbook when connecting Ammonly to external systems (ERP, accounting, couriers, payment gateways, SMS/VoIP,
WMS) or exposing custom `/api/v1/*` endpoints.

---

## 1. Using Built-In Universal CRUD REST APIs First

Every `crud` module registered in Ammonly (including custom modules created with `add-module`) automatically exposes
versioned REST endpoints under its tier prefix (`/panel/api/v1/*`, `/workspace/api/v1/*`, `/cms/api/v1/*`):

- `GET /<tier>/api/v1/engine/<module>?page=1&per_page=25&sort=id&order=desc`
- `GET /<tier>/api/v1/engine/<module>/{id}`
- `POST /<tier>/api/v1/engine/<module>` (JSON payload validated by `UiTypeValidator`)
- `PUT /<tier>/api/v1/engine/<module>/{id}`
- `DELETE /<tier>/api/v1/engine/<module>/{id}`

Authenticate external clients using Bearer API keys managed in Panel/Tier API Keys (`Authorization: Bearer <token>`),
restricted by CIDR allowlist and granular `scopes`.

---

## 2. Adding a Custom `/api/v1/*` Endpoint

When custom domain logic beyond standard CRUD is required:
1. **Input DTO (`final readonly class`)**:
   Define a typed request DTO in `Application/DTO/` with `yiisoft/validator` attributes (`#[Required]`, `#[Length]`,
   `#[Number]`, `#[In]`). Hydrate via `RequestValidationService` — never read `php://input` or call `json_decode()`
   inside controllers.
2. **Authorization & BOLA Check**:
   Verify `$currentUser->isAuthenticated()`, check API key `scopes`, and enforce `PermissionGuard` (`canView`,
   `canAction`, and `canRecord()` for any ID lookup) before executing business logic.
3. **Standard JSON Envelope, Extension Routes & Declarative OpenAPI (`Config/api.php`)**:
   Return consistent JSON responses (`{"success": true, "data": ...}` or RFC 9457 error envelope with HTTP `400`/`401`/
   `403`/`404`/`422`). Register custom routes and controllers in `extensions/custom/Config/routes.php` +
   `extensions/custom/Config/di.php` (scoped by `extensions/custom/Config/extension.php` `['profiles' => [...]]`), and
   declare custom endpoints in `extensions/custom/Config/api.php` (`method_code`, `http_method`, `route_pattern`,
   `module_name`, `required_scope`, `allowed_tiers`) so `ExtensionApiMethodRegistrar` exposes them in the compiled
   OpenAPI 3.1 catalog and enforces API key scopes automatically. Validate via `php bin/yii extension:validate`.

---

## 3. Building an Outbound Integration Provider (`extensions/custom/` / `#80 Integrations`)

1. **Zero Hardcoded Credentials or Endpoints**:
   Read base URLs, API tokens, and timeouts from `<prefix>mod_integrations_records` (encrypted secrets) or
   `<prefix>core_settings_records`. Return a safe empty/unconfigured result when disabled.
2. **Mandatory SSRF Protection (`SsrfGuard`)**:
   Every outbound HTTP / cURL / socket call to user-configurable or webhook URLs MUST validate and pin resolved public
   IPs through `App\Core\Security\Http\SsrfGuard` so internal metadata (`169.254.169.254`) and LAN addresses can never
   be reached.
3. **Register Integration Metadata (`t1_mod_integrations_records`)**:
   Insert the integration definition into `t1_mod_integrations_records` (using standard `AUTO_INCREMENT` ID and unique
   integration `code` / `name`) so administrators can configure credentials and toggle activation directly in
   **Panel -> Automation -> Integrations**.

---

## 4. Inbound Webhooks (Payment Gateways, Couriers, Forms)

- Verify cryptographic signatures (`HMAC-SHA256` with `hash_equals()`) against raw payload bytes validated in dedicated
  webhook middleware/service.
- Enforce idempotency using external event IDs inside an atomic database transaction (`SELECT ... FOR UPDATE` or unique
  key constraint) so duplicate webhook retries never double-book payments or stock.
