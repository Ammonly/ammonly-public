---
name: build-workflow-automation
description: >-
  Create automated business workflows (DAG triggers, conditions, field updates, notifications) and scheduled Cron jobs.
---

# Build Workflows & Scheduled Automations (`build-workflow-automation`)

Use this playbook when the user wants the system to react automatically to business events (e.g., notify a manager when
a high-value quote is created, escalate overdue support tickets, auto-assign leads, or run nightly background jobs).

---

## 1. Declarative DAG Workflows (`t1_mod_workflows_records` / Tier Workflows)

Ammonly includes a visual and declarative **Directed Acyclic Graph (DAG) Workflow Engine**
(`src/Modules/Panel/Automation/Workflows/`):

### Supported Triggers
- **`on_record_create`**: Fires immediately after a new record is created in the target module.
- **`on_record_update`**: Fires when a record is edited (supports `field_changed` checks, e.g., `status` changed to
  `approved`).
- **`on_status_transition`**: Fires on specific lifecycle or stage transitions.
- **`on_inbound_email`**: Converts matching inbound emails into support tickets or Workspace activities.
- **`scheduled`**: Periodic batch evaluation triggered by `bin/cron`.

### Supported Condition Operators
Combine conditions in `AND` / `OR` groups:
`equals`, `not_equals`, `contains`, `starts_with`, `greater_than`, `less_than`, `in_list`, `is_empty`, `is_not_empty`,
`changed_to`, `changed_from`.

### Supported Workflow Actions
1. **Update Record Fields**: Set column values on the current record or related parent record.
2. **Create Related Record**: Automatically spawn a follow-up Task, Calendar Event, Invoice draft, or Support Ticket.
3. **Send Templated Email / Notification**: Render a template from `mod_mail_template_records` and dispatch via
   `SystemMailSenderService`.
4. **Cross-Tier Sync Dispatch**: Push record updates through `SyncExecutionContext`.
5. **Outbound Webhook**: Send an HMAC-signed JSON payload to an external HTTPS endpoint (protected by `SsrfGuard`).

---

## 2. Creating a Workflow Rule via SQL or REST API

1. Insert the workflow rule into `t1_mod_workflows_records` using standard `AUTO_INCREMENT` (or manage via
   `POST /panel/api/v1/engine/workflows`).
2. Define the `trigger_type`, `target_tier`, `target_module`, `is_active = 1`, `special_access = 1`, and the DAG nodes
   definition (`conditions_json` / `actions_json` / `declarative_rules`).
3. Clear caches so the active trigger registry reloads:
   ```bash
   php bin/clear-cache
   ```

---

## 3. Adding a Custom Scheduled Cron Task (`<prefix>mod_cron_records`)

Background tasks run per tier via `php bin/cron --tier=<panel|workspace|cms>`:

1. **Implement Task Handler Class**:
   Create a class in `extensions/custom/overlay/Modules/<Tier>/<Pack>/<Module>/Application/Task/<Name>Task.php`
   implementing the cron task contract (keep execution idempotent and bounded per batch) and bind it in `Config/di.php`.
2. **Register Cron Schedule in SQL (`t2_mod_cron_records`)**:
   ```sql
   INSERT INTO `t2_mod_cron_records`
   (`name`, `label`, `handler_class`, `cron_expression`, `is_active`,
    `timeout_seconds`, `special_access`, `created_by`, `owner`)
   VALUES
   ('fleet_inspection_alerts', 'Daily Fleet Inspection Expiry Alerts',
    'App\\Modules\\Workspace\\Operations\\FleetVehicles\\Application\\Task\\FleetInspectionAlertTask',
    '0 7 * * *', 1, 120, 1, 1, 1)
   ON DUPLICATE KEY UPDATE `cron_expression` = VALUES(`cron_expression`);
   ```
3. **Test Execution**:
   ```bash
   php bin/yii system:update --sync-metadata
   php bin/cron --tier=workspace
   ```
   Inspect execution history in `/panel/logs/cron`.
