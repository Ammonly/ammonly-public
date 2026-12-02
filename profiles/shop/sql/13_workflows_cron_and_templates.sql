-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile: Shop (Tier 4) - Pre-Seeded #65 Workflows, #7 CRON & #22 Templates
-- ============================================================================

INSERT INTO `s_mod_workflows_records`
(`id`, `name`, `target_module`, `trigger_type`, `execution_frequency`, `execution_mode`,
 `status`, `special_access`, `description`, `graph_data`, `compiled_flow`, `total_runs`, `owner`, `created_by`)
VALUES
(401, 'Storefront Order Confirmation Notification', 'shop_orders', 'after_create', 'once',
 'automatic', 'active', 1,
 'Admin-editable storefront order confirmation email workflow (#22 SHOP_ORDER_CONFIRMATION).',
 CONCAT('{"drawflow":{"Home":{"data":{',
  '"1":{"id":1,"name":"trigger_Event","data":{"node_type":"trigger_Event","trigger_type":"after_create"},',
  '"class":"trigger_Event","html":"Start: after_create","typenode":false,"inputs":{},',
  '"outputs":{"output_1":{"connections":[{"node":"2","output":"input_1"}]}},"pos_x":80,"pos_y":180},',
  '"2":{"id":2,"name":"action_send_email","data":{"node_type":"action_send_email",',
  '"template_code":"SHOP_ORDER_CONFIRMATION"},"class":"action_send_email",',
  '"html":"Send: SHOP_ORDER_CONFIRMATION","typenode":false,"inputs":{"input_1":{"connections":[]}},',
  '"outputs":{"output_1":{"connections":[]}},"pos_x":420,"pos_y":180}',
  '}}}}'),
 CONCAT('{"schema_version":"2.0","format":"AmmonlyWorkflowSpec","nodes":[',
  '{"id":"1","type":"trigger_Event","label":"Start: after_create","parameters":{"trigger_type":"after_create"}},',
  '{"id":"2","type":"action_send_email","label":"Send: SHOP_ORDER_CONFIRMATION",',
  '"parameters":{"template_code":"SHOP_ORDER_CONFIRMATION"}}],',
  '"connections":{"1":{"output_1":[{"node":"2","input":"input_1"}]}}}'),
 0, 1, 1),
(402, 'Storefront Abandoned Cart Recovery Campaign', 'carts', 'scheduled', 'once',
 'automatic', 'active', 1,
 'Scheduled abandoned cart recovery workflow paired with #7 shop_abandoned_cart_recovery CRON.',
 CONCAT('{"drawflow":{"Home":{"data":{',
  '"1":{"id":1,"name":"trigger_Schedule","data":{"node_type":"trigger_Schedule","trigger_type":"scheduled"},',
  '"class":"trigger_Schedule","html":"Schedule: */30 * * * *","typenode":false,"inputs":{},',
  '"outputs":{"output_1":{"connections":[{"node":"2","output":"input_1"}]}},"pos_x":80,"pos_y":180},',
  '"2":{"id":2,"name":"action_send_email","data":{"node_type":"action_send_email",',
  '"template_code":"SHOP_ABANDONED_CART"},"class":"action_send_email",',
  '"html":"Send: SHOP_ABANDONED_CART","typenode":false,"inputs":{"input_1":{"connections":[]}},',
  '"outputs":{"output_1":{"connections":[]}},"pos_x":420,"pos_y":180}',
  '}}}}'),
 CONCAT('{"schema_version":"2.0","format":"AmmonlyWorkflowSpec","nodes":[',
  '{"id":"1","type":"trigger_Schedule","label":"Schedule: */30 * * * *","parameters":{"trigger_type":"scheduled"}},',
  '{"id":"2","type":"action_send_email","label":"Send: SHOP_ABANDONED_CART",',
  '"parameters":{"template_code":"SHOP_ABANDONED_CART"}}],',
  '"connections":{"1":{"output_1":[{"node":"2","input":"input_1"}]}}}'),
 0, 1, 1),
(403, 'Storefront Post-Delivery Verified Review Invitation', 'orders', 'scheduled', 'once',
 'automatic', 'active', 1,
 'Scheduled verified purchase review invitation workflow paired with #7 shop_review_invitations CRON.',
 CONCAT('{"drawflow":{"Home":{"data":{',
  '"1":{"id":1,"name":"trigger_Schedule","data":{"node_type":"trigger_Schedule","trigger_type":"scheduled"},',
  '"class":"trigger_Schedule","html":"Schedule: 0 10 * * *","typenode":false,"inputs":{},',
  '"outputs":{"output_1":{"connections":[{"node":"2","output":"input_1"}]}},"pos_x":80,"pos_y":180},',
  '"2":{"id":2,"name":"action_send_email","data":{"node_type":"action_send_email",',
  '"template_code":"SHOP_REVIEW_INVITATION"},"class":"action_send_email",',
  '"html":"Send: SHOP_REVIEW_INVITATION","typenode":false,"inputs":{"input_1":{"connections":[]}},',
  '"outputs":{"output_1":{"connections":[]}},"pos_x":420,"pos_y":180}',
  '}}}}'),
 CONCAT('{"schema_version":"2.0","format":"AmmonlyWorkflowSpec","nodes":[',
  '{"id":"1","type":"trigger_Schedule","label":"Schedule: 0 10 * * *","parameters":{"trigger_type":"scheduled"}},',
  '{"id":"2","type":"action_send_email","label":"Send: SHOP_REVIEW_INVITATION",',
  '"parameters":{"template_code":"SHOP_REVIEW_INVITATION"}}],',
  '"connections":{"1":{"output_1":[{"node":"2","input":"input_1"}]}}}'),
 0, 1, 1)
ON DUPLICATE KEY UPDATE
 `name` = VALUES(`name`), `target_module` = VALUES(`target_module`),
 `trigger_type` = VALUES(`trigger_type`), `execution_mode` = VALUES(`execution_mode`),
 `description` = VALUES(`description`),
 `graph_data` = VALUES(`graph_data`), `compiled_flow` = VALUES(`compiled_flow`);

INSERT INTO `s_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(12, 'shop_abandoned_cart_recovery', 'Shop Abandoned Cart Recovery & Marketing Re-engagement',
 'App\\Modules\\Shop\\Cart\\Infrastructure\\Cron\\ShopAbandonedCartRecoveryCronJob', '*/30 * * * *', 180, 1, 1, 1),
(13, 'shop_review_invitations', 'Shop Post-Delivery Verified Purchase Review Invitation',
 'App\\Modules\\Shop\\Reviews\\Infrastructure\\Cron\\ShopPostDeliveryReviewInviteCronJob', '0 10 * * *', 180, 1, 1, 1),
(14, 'shop_ewallet_escrow_release', 'Shop eWallet Loyalty & Return Escrow Release',
 'App\\Modules\\Shop\\Cart\\Infrastructure\\Cron\\ShopEwalletEscrowReleaseCronJob', '0 * * * *', 180, 1, 1, 1),
(15, 'shop_stock_alert_notifications', 'Shop Back-in-Stock Product Alert Notifications',
 'App\\Modules\\Shop\\Catalog\\Application\\Cron\\ShopStockAlertNotificationCronJob', '*/15 * * * *', 180, 1, 1, 1),
(20, 'currency_rates_sync', 'Daily Exchange Rates Synchronization (NBP / ECB)',
 'App\\Modules\\Currencies\\Application\\Task\\SyncCurrencyRatesTask', '30 16 * * 1-5', 120, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);

INSERT INTO `s_mod_mail_template_records`
(`code`, `name`, `category`, `subject`, `body_html`, `body_text`, `language_code`,
 `dispatch_mode`, `description`, `status`, `special_access`, `created_by`, `owner`)
VALUES
('PASSWORD_RESET', 'System Password Reset (EN)', 'security',
 'Password reset request - {{ app_name }}',
 CONCAT('<p>Hello {{ user_name }},</p><p>We received a request to reset your password for ',
        '<strong>{{ app_name }}</strong>.</p><p><a href="{{ reset_url }}">Reset password</a></p>',
        '<p>Expires in {{ token_lifetime_minutes }} minutes ({{ expires_at }} UTC).</p>'),
 'Hello {{ user_name }},\n\nReset link: {{ reset_url }}\nValid for {{ token_lifetime_minutes }} minutes.',
 'en', 'automatic', 'System password reset link email (EN)', 'active', 1, 1, 1),
('PASSWORD_RESET', 'System Password Reset (PL)', 'security',
 'Password reset request - {{ app_name }}',
 CONCAT('<p>Hello {{ user_name }},</p><p>We received a request to reset your password for ',
        '<strong>{{ app_name }}</strong>.</p><p><a href="{{ reset_url }}">Reset password</a></p>',
        '<p>Expires in {{ token_lifetime_minutes }} minutes ({{ expires_at }} UTC).</p>'),
 'Hello {{ user_name }},\n\nReset link: {{ reset_url }}\nValid for {{ token_lifetime_minutes }} minutes.',
 'pl', 'automatic', 'System password reset link email (PL)', 'active', 1, 1, 1),
('PASSWORD_CHANGED', 'System Password Changed Alert (EN)', 'security',
 'Security notice: Your {{ app_name }} password was changed',
 CONCAT('<p>Hello {{ user_name }},</p><p>Your password for <strong>{{ app_name }}</strong> ',
        'was updated at {{ changed_at }} UTC (IP: {{ ip_address }}).</p>'),
 'Hello {{ user_name }},\n\nYour {{ app_name }} password was updated at {{ changed_at }} UTC ({{ ip_address }}).',
 'en', 'automatic', 'Security notification after password change (EN)', 'active', 1, 1, 1),
('PASSWORD_CHANGED', 'System Password Changed Alert (PL)', 'security',
 'Security notice: Your {{ app_name }} password was changed',
 CONCAT('<p>Hello {{ user_name }},</p><p>Your password for <strong>{{ app_name }}</strong> ',
        'was updated at {{ changed_at }} UTC (IP: {{ ip_address }}).</p>'),
 'Hello {{ user_name }},\n\nYour {{ app_name }} password was updated at {{ changed_at }} UTC ({{ ip_address }}).',
 'pl', 'automatic', 'Security notification after password change (PL)', 'active', 1, 1, 1),
('ACCOUNT_UNLOCK', 'Account Lockout Self-Service Unlock (EN)', 'security',
 'Security Alert: Unlock your {{ app_name }} account',
 CONCAT('<p>A temporary security lockout was placed on your account due to failed login attempts.</p>',
        '<p>Unlock now: <a href="{{ unlock_url }}">{{ unlock_url }}</a></p>',
        '<p>Expires in {{ ttl_minutes }} minutes.</p>'),
 'Account locked.\nUnlock link: {{ unlock_url }}\nExpires in {{ ttl_minutes }} minutes.',
 'en', 'automatic', 'Self-service account unlock token email (EN)', 'active', 1, 1, 1),
('ACCOUNT_UNLOCK', 'Account Lockout Self-Service Unlock (PL)', 'security',
 'Security Alert: Unlock your {{ app_name }} account',
 CONCAT('<p>A temporary security lockout was placed on your account due to failed login attempts.</p>',
        '<p>Unlock now: <a href="{{ unlock_url }}">{{ unlock_url }}</a></p>',
        '<p>Expires in {{ ttl_minutes }} minutes.</p>'),
 'Account locked.\nUnlock link: {{ unlock_url }}\nExpires in {{ ttl_minutes }} minutes.',
 'pl', 'automatic', 'Self-service account unlock token email (PL)', 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `subject` = VALUES(`subject`),
  `body_html` = VALUES(`body_html`),
  `body_text` = VALUES(`body_text`),
  `status` = 'active',
  `special_access` = 1;
