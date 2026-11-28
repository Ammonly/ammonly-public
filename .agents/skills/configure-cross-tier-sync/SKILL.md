---
name: configure-cross-tier-sync
description: >-
  Configure declarative cross-tier record and custom-field synchronization between CRM, Helpdesk, and Shop.
---

# Configure Cross-Tier Data Synchronization (`configure-cross-tier-sync`)

Use this playbook when the user wants records or custom fields created in `crm` (`c_`) to synchronize automatically to
`helpdesk` (`h_`) or `shop` (`s_`), or when orders/inquiries/tickets from `shop` and `helpdesk` should flow back into
`crm`.

---

## 1. How Cross-Tier Synchronization Works in Ammonly

1. **Physical Prefix Isolation**: Even in a single MariaDB database, `crm` never queries `s_*` or `h_*` tables directly
   at presentation time. Instead, cross-tier workflows replicate mapped fields between tier tables and track linked
   entity pairs in `p_core_sync_id_map` (`source_tier`, `source_module`, `source_id` <-> `target_tier`, `target_module`,
   `target_id`).
2. **Loop Prevention (`SyncExecutionContext`)**: Synchronized writes execute inside `SyncExecutionContext` so
   bi-directional mappings (`crm <-> helpdesk` or `crm <-> shop`) never trigger infinite ping-pong loops.
3. **Shop Catalog Visibility Guard**: Products in `crm` synchronize to `shop` (`s_mod_products_records`), but **only
   products with `is_for_sale = 1` and `special_access = 1`** are visible to storefront customers.

---

## 2. Inspecting & Extending Declarative Field Mappings

Cross-tier synchronization rules are managed through **Panel -> Automation -> Workflows** (`p_mod_workflows_records` and
`p_core_data_mapping_records`):

- **Built-in Sync Workflows**:
  - **CRM <-> Helpdesk** (Companies, Contacts, Service Contracts, Support Tickets).
  - **CRM <-> Shop** (Categories, Suppliers, Products, Services, B2B Companies, Customer Orders, Inquiries).
- **Declarative Mapping Syntax (`tier.module.field > tier.module.field`)**:
  Mappings pair a source column/UIType with a compatible target column/UIType:
  ```text
  crm.products.manufacturer_warranty_months > shop.products.manufacturer_warranty_months
  crm.companies.vip_sla_tier                > helpdesk.companies.vip_sla_tier
  shop.orders.delivery_gate_notes           > crm.orders.delivery_gate_notes
  ```

---

## 3. Step-by-Step: Syncing a New Custom Field Across Tiers (e.g., `crm` -> `shop`)

1. **Add the Column & Field Metadata on Both Tiers**:
   Follow `customize-fields-and-picklists` to add the identical column (e.g., `technical_datasheet_url VARCHAR(255)`,
   UIType `1007`) to both the CRM product schema and the Shop catalog product schema, using custom field IDs `>= 10000`.
2. **Apply Schema & Metadata**:
   ```bash
   php bin/yii system:update --fix-schema
   php bin/yii system:update --sync-metadata
   ```
3. **Register the Field Pair in Data Mapping (`p_core_data_mapping_records` / Workflow JSON)**:
   Add the field mapping entry linking `source_field = 'technical_datasheet_url'` to
   `target_field = 'technical_datasheet_url'` on the active `crm -> shop` product sync mapping (or export/update via
   `/panel/api/v1/workflows/<id>`).
4. **Trigger Queue Processing & Cache Refresh**:
   ```bash
   php bin/clear-cache
   php bin/yii sync:worker --once
   ```
   To re-synchronize an existing record on demand from CLI:
   ```bash
   php bin/yii sync:record --source-tier=crm --module=products --id=42
   ```
