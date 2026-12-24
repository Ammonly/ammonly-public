---
name: configure-cross-tier-sync
description: >-
  Configure Panel-orchestrated cross-tier synchronization and Persistent vs. On-Demand tier residency across tiers.
---

# Configure Cross-Tier Data Synchronization & Tier Residency (`configure-cross-tier-sync`)

Use this playbook when configuring Panel-orchestrated synchronization across `Persistent` tiers (such as `crm` `c_` and
internal `helpdesk` `h_`) and `On-Demand` edge tiers (such as `shop` `s_` or custom DMZ portals `Tier 5..N`).

---

## 1. Hub-and-Spoke Topology & Tier Residency Modes (`TierResidencyMode`)

1. **Always `Control Plane -> Tier` (`Zero Persistent <-> On-Demand`)**:
   `panel` (`p_`, `control_plane`) is the sole orchestrator calling subordinate tiers via signed System-Plane endpoints
   (`/api/v1/{tier}/system/sync/*` and `/api/v1/{tier}/system/vault/*`). `crm` and `shop` never call each other directly
   and never query another tier's table prefix at presentation time; surrogate IDs map in `p_core_sync_identity_map`.
2. **`Persistent` Tiers vs. `On-Demand` Tiers (`p_core_tiers.residency_mode`)**:
   - **`persistent`** (`crm`, internal `helpdesk`): System-of-Record tiers storing business records permanently at rest
     with full CBAC-guarded `/api/v1/{tier}/user/engine/*` access.
   - **`on_demand`** (`shop` DMZ, public form/quote/document portals): store **zero private customer/business records at
     rest** (retaining only public catalog/CMS/KB, PII-free `*_mod_public_product_faq_records`, and user login/session
     tables). Public submissions use `Write-Only` intake and auto-evict on `ACK`; authenticated customer sessions and
     signed `AMMONLY-SHARE-v1` links (`Link` or `Link + Password`) hydrate scoped data on demand via `panel` for the
     duration of an active lease (`*_core_ephemeral_leases`) and evict immediately on logout or TTL expiry.
3. **Loop & Eviction Prevention (`SyncExecutionContext`)**:
   Synchronized writes run inside `SyncExecutionContext`, and local cache purges on `on_demand` tiers run inside
   `SyncExecutionContext::runLocalEviction()` so `DELETE` events never cascade back to the `persistent` tier.
4. **Shop Catalog Visibility Guard**: Only products with `is_for_sale = 1` and `special_access = 1` replicate to
   public storefront catalog tables (`s_mod_products_records`).

---

## 2. Inspecting & Extending Declarative Field Mappings

Cross-tier synchronization rules are managed in **Panel -> Automation -> Workflows** (`p_mod_workflows_records` and
`p_core_data_mapping_records`) and **Panel -> Server Instances** (`p_core_tiers.residency_mode`):

- **Declarative Mapping Syntax (`tier.module.field > tier.module.field`)**:
  ```text
  crm.products.manufacturer_warranty_months > shop.products.manufacturer_warranty_months
  crm.companies.vip_sla_tier                > helpdesk.companies.vip_sla_tier
  shop.orders.delivery_gate_notes           > crm.orders.delivery_gate_notes
  ```

---

## 3. Step-by-Step: Syncing a New Custom Catalog Field & Operating On-Demand Watchers

1. **Add the Column & Field Metadata on Both Tiers**:
   Follow `customize-fields-and-picklists` to add the identical column (e.g., `technical_datasheet_url VARCHAR(255)`,
   UIType `1007`, custom field ID `>= 10000`) to both source and target module schemas.
2. **Apply Schema & Metadata**:
   ```bash
   php bin/yii system:update --fix-schema
   php bin/yii system:update --sync-metadata
   ```
3. **Register the Field Pair in Data Mapping (`p_core_data_mapping_records`)**:
   Link `source_field = 'technical_datasheet_url'` to `target_field = 'technical_datasheet_url'` on the active sync
   mapping via `/panel/api/v1/workflows/<id>`.
4. **Run Queue Processing or Low-Latency Panel Outbox Watcher**:
   ```bash
   php bin/clear-cache
   php bin/yii sync:process-queue --limit=50
   php bin/yii sync:panel-watch-outbox --once
   ```
