---
name: configure-cross-tier-sync
description: >-
  Configure Panel-orchestrated cross-tier synchronization and Persistent vs. On-Demand tier residency across tiers.
---

# Configure Cross-Tier Data Synchronization & Tier Residency (`configure-cross-tier-sync`)

Use this playbook when configuring Panel-orchestrated synchronization across `Persistent` tiers (such as `workspace`
`t2_`) and `On-Demand` edge tiers (such as `cms` `t3_` or custom DMZ portals `t{id}_` declared in `config/tiers.php`).

---

## 1. Hub-and-Spoke Topology & Tier Residency Modes (`TierResidencyMode`)

1. **Always `Control Plane -> Tier` (`Zero Persistent <-> On-Demand`)**:
   `panel` (`t1_`, `control_plane`) is the sole orchestrator calling subordinate tiers via `OneWayPanelSyncHubService`
   and `PanelOnDemandHydrationOrchestrator` over signed System-Plane endpoints (`/api/v1/{tier}/system/sync/*` handled
   by `LocalTierSyncOutboxInboxService`, and `/api/v1/{tier}/system/vault/*`). `workspace` and `cms` never call each
   other directly and never query another tier's table prefix; surrogate IDs map in `t1_core_sync_identity_map`.
2. **`Persistent` Tiers vs. `On-Demand` Tiers (`t1_core_tiers.residency_mode`)**:
   - **`persistent`** (`workspace` `t2_`, backoffice custom tiers): System-of-Record tiers storing business records
     permanently at rest with full CBAC-guarded `/api/v1/{tier}/user/engine/*` access.
   - **`on_demand`** (`cms` `t3_` DMZ, public form/quote/document portals): store **zero private customer/business
     records at rest** (retaining only public catalog/CMS/KB, PII-free `*_mod_public_product_faq_records`, and user
     login/session tables). Public submissions use `Write-Only` intake and auto-evict on `ACK`; authenticated customer
     sessions and signed `AMMONLY-SHARE-v1` links (`Link` or `Link + Password`) hydrate scoped data on demand via
     `panel` for the duration of an active lease (`*_core_ephemeral_leases`) and evict immediately on logout or expiry.
3. **Loop & Eviction Prevention (`SyncExecutionContext`)**:
   Synchronized writes run inside `SyncExecutionContext`, and local cache purges on `on_demand` tiers run inside
   `SyncExecutionContext::runLocalEviction()` so `DELETE` events never cascade back to the `persistent` tier.
4. **CMS Catalog Visibility Guard**: Only products with `is_for_sale = 1` and `special_access = 1` replicate to public
   CMS e-commerce catalog tables (`t3_mod_products_records`).

---

## 2. Inspecting & Extending Declarative Field Mappings

Cross-tier synchronization policies are managed in **Panel -> Automation -> Sync Profiles / Workflows**
(`t1_mod_sync_profiles_records`, `t1_mod_workflows_records`, and `t1_core_data_mapping_records`) and **Panel -> Server
Instances** (`t1_core_tiers.residency_mode`):

- **Declarative Mapping Syntax (`tier.module.field > tier.module.field`)**:
  ```text
  workspace.products.manufacturer_warranty_months > cms.cms_catalog.manufacturer_warranty_months
  cms.cms_checkout.delivery_gate_notes            > workspace.orders.delivery_gate_notes
  ```

---

## 3. Step-by-Step: Syncing a New Custom Catalog Field & Operating On-Demand Watchers

1. **Add the Column & Field Metadata on Both Tiers**:
   Follow `customize-fields-and-picklists` to add the identical column (e.g., `technical_datasheet_url VARCHAR(255)`,
   UIType `1007`, `origin = 'custom'`) to both source (`t2_`) and target (`t3_`) module schemas.
2. **Apply Schema & Metadata**:
   ```bash
   php bin/yii system:update --fix-schema
   php bin/yii system:update --sync-metadata
   ```
3. **Register the Field Pair in Data Mapping (`t1_core_data_mapping_records`)**:
   Link `source_field = 'technical_datasheet_url'` to `target_field = 'technical_datasheet_url'` on the active sync
   profile/workflow in Panel.
4. **Run Queue Processing or Low-Latency Panel Outbox Watcher**:
   ```bash
   php bin/clear-cache
   php bin/yii sync:process-queue --limit=50
   php bin/yii sync:panel-watch-outbox --once
   ```
