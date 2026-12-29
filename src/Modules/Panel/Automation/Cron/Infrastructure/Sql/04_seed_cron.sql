-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Baseline Data: Universal CRON Tasks (t1_mod_cron_records)
-- Profile-agnostic, central definition of system maintenance background jobs.
-- ============================================================================

INSERT INTO `t1_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(1, 'session_cleanup', 'Database Session Cleanup',
 'App\\Core\\Session\\Application\\Task\\CleanupExpiredSessionsTask', '*/15 * * * *', 300, 1, 1, 1),
(2, 'cron_log_cleanup', 'Cron Execution Logs Retention Purge',
 'App\\Core\\Cron\\Application\\Task\\CleanupCronLogsTask', '0 3 * * *', 300, 1, 1, 1),
(5, 'audit_log_cleanup', 'Audit & Security Logs Retention Purge',
 'App\\Core\\Audit\\Infrastructure\\Cron\\AuditRetentionCronJob', '0 4 * * *', 300, 1, 1, 1),
(6, 'api_log_cleanup', 'API Access & Error Logs Retention Purge',
 'App\\Core\\Cron\\Application\\Task\\CleanupApiLogsTask', '0 3 * * *', 300, 1, 1, 1),
(7, 'ticket_pending_sla_monitor', 'Ticket Pending Timers & SLA Compliance Monitor',
 'App\\Modules\\Workspace\\Support\\Tickets\\Application\\Task\\TicketPendingAndSlaMonitorTask', '*/5 * * * *', 180, 1,
 1, 1),
(8, 'shop_order_sync_reconcile', 'CMS <-> Workspace Order & Status Reconciliation',
 'App\\Core\\Sync\\Application\\Task\\ReconcileCmsOrdersTask', '* * * * *', 120, 1, 1, 1),
(9, 'shop_retention_cleanup', 'CMS Privacy & Retention Purge',
 'App\\Modules\\Cms\\Start\\Settings\\Infrastructure\\Cron\\CmsRetentionCleanupCronJob', '0 2 * * *', 300, 1, 1, 1),
(10, 'shop_newsletter_sync_reconcile', 'CMS <-> Workspace Newsletter & Category Reconciliation',
 'App\\Core\\Sync\\Application\\Task\\ReconcileCmsNewsletterTask', '*/5 * * * *', 120, 1, 1, 1),
(11, 'shop_carts_inquiries_sync_reconcile', 'CMS <-> Workspace Outbox, Carts & Inquiries Reconciliation',
 'App\\Core\\Sync\\Application\\Task\\ReconcileCmsCartsAndInquiriesTask', '* * * * *', 120, 1, 1, 1),
(12, 'shop_abandoned_cart_recovery', 'CMS Abandoned Cart Recovery & Marketing Re-engagement',
 'App\\Modules\\Cms\\Ecommerce\\Cart\\Infrastructure\\Cron\\CmsAbandonedCartRecoveryCronJob', '*/30 * * * *', 180, 1,
 1, 1),
(13, 'shop_post_delivery_review_invite', 'CMS Post-Delivery Verified Purchase Review Invitation',
 'App\\Modules\\Cms\\Ecommerce\\Reviews\\Infrastructure\\Cron\\CmsPostDeliveryReviewInviteCronJob', '0 10 * * *', 180,
 1, 1, 1),
(14, 'shop_ewallet_escrow_release', 'CMS eWallet Loyalty & Return Escrow Release',
 'App\\Modules\\Cms\\Ecommerce\\Cart\\Infrastructure\\Cron\\CmsEwalletEscrowReleaseCronJob', '0 * * * *', 180, 1, 1,
 1),
(15, 'shop_stock_alert_notifications', 'CMS Back-in-Stock Product Alert Notifications',
 'App\\Modules\\Cms\\Ecommerce\\Catalog\\Application\\Cron\\CmsStockAlertNotificationCronJob', '*/15 * * * *', 180, 1,
 1, 1),
(17, 'cert_pl_warning_sync', 'CERT Polska Warning List v2 Domain Feed Sync',
 'App\\Core\\Cron\\Application\\Task\\SyncCertPlWarningListTask', '*/5 * * * *', 120, 0, 1, 1),
(18, 'telemetry_geoip_backfill', 'Telemetry IP Geolocation Retroactive Backfill',
 'App\\Core\\Cron\\Application\\Task\\BackfillTelemetryGeoIpTask', '*/30 * * * *', 180, 1, 1, 1),
(19, 'ai_chat_log_cleanup', 'AI Copilot Logs & Expired Proposals Retention Purge',
 'App\\Core\\Assistant\\Application\\Task\\PruneAiChatLogsTask', '15 3 * * *', 300, 1, 1, 1),
(20, 'currency_rates_sync', 'Daily Exchange Rates Synchronization (NBP / ECB)',
 'App\\Modules\\Panel\\Finance\\Currencies\\Application\\Task\\SyncCurrencyRatesTask', '30 16 * * 1-5', 120, 1, 1, 1),
(21, 'eu_oss_vat_rates_sync', 'EU OSS VAT Rates Synchronization (EC TEDB)',
 'App\\Modules\\Panel\\Finance\\Taxes\\Application\\Task\\SyncEuOssVatRatesTask', '0 4 * * 1', 120, 1, 1, 1),
(22, 'on_demand_vault_lease_eviction', 'On-Demand Tier Ephemeral Lease & Cache TTL Eviction',
 'App\\Core\\Sync\\Vault\\Application\\Task\\EvictExpiredOnDemandLeasesTask', '* * * * *', 120, 1, 1, 1),
(23, 'webmail_password_queue_worker', 'Webmail Queued Password Change Control-Plane Worker',
 'App\\Modules\\Workspace\\Desk\\Emails\\Application\\Task\\ProcessWebmailPasswordRequestsTask', '* * * * *', 120, 1, 1,
 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);
