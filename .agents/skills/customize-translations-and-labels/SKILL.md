---
name: customize-translations-and-labels
description: >-
  Rename module and field labels for specific industries or add new language packs across PHP, Twig, and JS.
---

# Customize Terminology, Labels & Language Packs (`customize-translations-and-labels`)

Use this playbook when tailoring Ammonly terminology for a vertical industry (e.g., renaming *Companies* to *Patients*,
*Tenants*, or *Clients*; *Quotes* to *Treatment Plans*) or adding a new UI language pack.

---

## 1. Translation Catalog Structure (`resources/translations/`)

Ammonly ships with modular PHP translation shards organized per locale (`en/`, `pl/`):
```text
resources/translations/
├── en/   (English baseline catalog shards: app.php, app_part2.php, module.php, line_items.php, cms.php, ...)
└── pl/   (Polish catalog shards mirroring en/ keys)
```
- Source code (`.php`, `.twig`, `.js`) uses English translation keys (`t('companies.title')` / Twig `{{ __('key') }}`).
- Keep individual translation shard files concise (`<= 400` lines per file) and return a flat `array<string, string>`.

---

## 2. Customizing Labels for an Industry Without Breaking Updates

1. **Runtime Translation Overrides (`storage/translations/` & `extensions/custom/overlay/resources/translations/`)**:
   Instance-level label overrides saved through **Panel -> System -> Languages / Translations** (or placed inside
   `extensions/custom/overlay/resources/translations/<locale>/`) take precedence over default
   `resources/translations/<locale>/*.php` entries and survive system updates untouched (`storage/` and `extensions/`
   are protected by `ZipSecurityGuard`).
2. **Module & Field Metadata Labels**:
   Update `label` in `t1_core_module_records`, `t1_core_section_records`, `t1_core_field_records`, and
   `<prefix>core_menu_records` (followed by `php bin/yii system:update --sync-metadata && php bin/clear-cache`) or bind
   their translation keys in `extensions/custom/overlay/resources/translations/<locale>/`.

---

## 3. Adding a New Language Pack (e.g., `es`, `fr`, `cs`, `uk`)

1. **Copy Baseline Shards**:
   Copy `resources/translations/en/` to `extensions/custom/overlay/resources/translations/<lang_code>/` and translate
   every string value while preserving exact array keys and placeholders (e.g., `{count}`, `%s`, `:name`).
2. **Register Language in Control Plane (`t1_core_language_records`)**:
   ```sql
   INSERT INTO `t1_core_language_records`
   (`id`, `code`, `name`, `native_name`, `is_default`, `is_active`, `special_access`, `created_by`, `owner`)
   VALUES (10001, 'es', 'Spanish', 'Espanol', 0, 1, 1, 1, 1)
   ON DUPLICATE KEY UPDATE `is_active` = VALUES(`is_active`);
   ```
3. **Sync Across Tiers & Clear Cache**:
   ```bash
   php bin/yii system:update --sync-metadata
   php bin/clear-cache
   ```
   Frontend JavaScript translation bundles (`public/assets/vendor/ammonly/i18n-<lang>.min.js`) and server-side catalogs
   will serve the newly enabled language across `panel`, `workspace`, and `cms`.
