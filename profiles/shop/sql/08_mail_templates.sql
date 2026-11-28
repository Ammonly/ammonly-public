-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Profile: Shop (Tier 4) - Customer Registration & Password Reset Mail Templates
-- ============================================================================

INSERT INTO `s_mod_mail_template_records`
(`code`, `name`, `category`, `subject`, `body_html`, `body_text`, `language_code`,
 `dispatch_mode`, `description`, `status`, `special_access`, `created_by`, `owner`)
VALUES
('SHOP_WELCOME_REGISTRATION', 'Powitanie nowego klienta sklepu (PL)', 'customer_auth',
 '{{ email_subject|default("Witamy w sklepie " ~ app_name) }}',
 CONCAT(
   '<!DOCTYPE html><html lang="pl"><head><meta charset="utf-8">',
   '<meta name="viewport" content="width=device-width,initial-scale=1.0"></head>',
   '<body style="margin:0;padding:24px 12px;background:#f8fafc;font-family:Inter,Arial,sans-serif;color:#0f172a;">',
   '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center">',
   '<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" ',
   'style="max-width:600px;width:100%;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;">',
   '<tr><td style="padding:28px 32px 12px 32px;border-bottom:1px solid #f1f5f9;">',
   '<div style="font-size:13px;font-weight:700;letter-spacing:0.04em;color:#2563eb;text-transform:uppercase;">',
   '{{ app_name }}</div>',
   '<h1 style="margin:8px 0 0 0;font-size:22px;line-height:1.35;color:#0f172a;">',
   '{{ email_heading|default("Twoje konto zostało utworzone") }}</h1>',
   '</td></tr><tr><td style="padding:24px 32px;">',
   '<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#334155;">',
   '{{ email_greeting|default("Dzień dobry,") }}</p>',
   '<p style="margin:0 0 20px 0;font-size:15px;line-height:1.6;color:#334155;">',
   '{{ email_intro|default("Dziękujemy za rejestrację w naszym sklepie.") }}</p>',
   '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 20px 0;"><tr><td>',
   '<a href="{{ account_url }}" style="display:inline-block;padding:12px 24px;background:#2563eb;color:#ffffff;',
   'font-size:15px;font-weight:600;text-decoration:none;border-radius:8px;">',
   '{{ email_cta_label|default("Przejdź do konta") }}</a>',
   '</td></tr></table>',
   '<p style="margin:0;font-size:12px;line-height:1.5;color:#64748b;">{{ email_security_note }}</p>',
   '</td></tr></table></td></tr></table></body></html>'
 ),
 CONCAT(
   '{{ app_name }} - {{ email_heading|default("Twoje konto zostało utworzone") }}\n\n',
   '{{ email_greeting|default("Dzień dobry,") }}\n\n{{ email_intro|default("Dziękujemy za rejestrację.") }}\n\n',
   '{{ email_cta_label|default("Przejdź do konta") }}: {{ account_url }}\n\n{{ email_security_note }}'
 ),
 'pl', 'automatic', 'Welcome notification sent upon new storefront customer registration (PL)', 'active', 1, 1, 1),

('SHOP_WELCOME_REGISTRATION', 'Storefront Customer Welcome Email (EN)', 'customer_auth',
 '{{ email_subject|default("Welcome to " ~ app_name) }}',
 CONCAT(
   '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">',
   '<meta name="viewport" content="width=device-width,initial-scale=1.0"></head>',
   '<body style="margin:0;padding:24px 12px;background:#f8fafc;font-family:Inter,Arial,sans-serif;color:#0f172a;">',
   '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center">',
   '<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" ',
   'style="max-width:600px;width:100%;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;">',
   '<tr><td style="padding:28px 32px 12px 32px;border-bottom:1px solid #f1f5f9;">',
   '<div style="font-size:13px;font-weight:700;letter-spacing:0.04em;color:#2563eb;text-transform:uppercase;">',
   '{{ app_name }}</div>',
   '<h1 style="margin:8px 0 0 0;font-size:22px;line-height:1.35;color:#0f172a;">',
   '{{ email_heading|default("Your account is ready") }}</h1>',
   '</td></tr><tr><td style="padding:24px 32px;">',
   '<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#334155;">',
   '{{ email_greeting|default("Hello,") }}</p>',
   '<p style="margin:0 0 20px 0;font-size:15px;line-height:1.6;color:#334155;">',
   '{{ email_intro|default("Thank you for registering an account with us.") }}</p>',
   '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 20px 0;"><tr><td>',
   '<a href="{{ account_url }}" style="display:inline-block;padding:12px 24px;background:#2563eb;color:#ffffff;',
   'font-size:15px;font-weight:600;text-decoration:none;border-radius:8px;">',
   '{{ email_cta_label|default("Open my account") }}</a>',
   '</td></tr></table>',
   '<p style="margin:0;font-size:12px;line-height:1.5;color:#64748b;">{{ email_security_note }}</p>',
   '</td></tr></table></td></tr></table></body></html>'
 ),
 CONCAT(
   '{{ app_name }} - {{ email_heading|default("Your account is ready") }}\n\n',
   '{{ email_greeting|default("Hello,") }}\n\n{{ email_intro|default("Thank you for registering.") }}\n\n',
   '{{ email_cta_label|default("Open my account") }}: {{ account_url }}\n\n{{ email_security_note }}'
 ),
 'en', 'automatic', 'Welcome notification sent upon new storefront customer registration (EN)', 'active', 1, 1, 1),

('SHOP_REGISTRATION_EXISTING_ACCOUNT', 'Powiadomienie o istniejącym koncie sklepu (PL)', 'customer_auth',
 '{{ email_subject|default("Próba rejestracji istniejącego adresu w " ~ app_name) }}',
 CONCAT(
   '<p>{{ email_greeting|default("Dzień dobry,") }}</p>',
   '<p>{{ email_intro|default("Ktoś próbował zarejestrować konto dla Twojego adresu e-mail.") }}</p>',
   '<p><a href="{{ reset_url }}">{{ email_cta_label|default("Zresetuj hasło") }}</a></p>',
   '<p>{{ email_ttl_notice }}</p><p>{{ email_ignore_notice }}</p>'
 ),
 CONCAT(
   '{{ app_name }} - {{ email_heading|default("Odzyskiwanie dostępu") }}\n\n',
   '{{ email_greeting|default("Dzień dobry,") }}\n\n{{ email_cta_label|default("Zresetuj hasło") }}:\n{{ reset_url }}'
 ),
 'pl', 'automatic', 'Anti-enumeration recovery email when registering an existing shop email (PL)', 'active', 1, 1, 1),

('SHOP_REGISTRATION_EXISTING_ACCOUNT', 'Storefront Existing Email Password Reset Notice (EN)', 'customer_auth',
 '{{ email_subject|default("Account access notice for " ~ app_name) }}',
 CONCAT(
   '<p>{{ email_greeting|default("Hello,") }}</p>',
   '<p>{{ email_intro|default("A registration attempt was made for an email that already has an account.") }}</p>',
   '<p><a href="{{ reset_url }}">{{ email_cta_label|default("Reset password") }}</a></p>',
   '<p>{{ email_ttl_notice }}</p><p>{{ email_ignore_notice }}</p>'
 ),
 CONCAT(
   '{{ app_name }} - {{ email_heading|default("Account access") }}\n\n',
   '{{ email_greeting|default("Hello,") }}\n\n{{ email_cta_label|default("Reset password") }}:\n{{ reset_url }}'
 ),
 'en', 'automatic', 'Anti-enumeration recovery email when registering an existing shop email (EN)', 'active', 1, 1, 1),

('PASSWORD_RESET', 'Resetowanie hasła klienta sklepu (PL)', 'customer_auth',
 'Prośba o reset hasła - {{ app_name }}',
 CONCAT(
   '<p>Witaj {{ user_name }},</p>',
   '<p>Otrzymaliśmy prośbę o zresetowanie hasła do konta w <strong>{{ app_name }}</strong>.</p>',
   '<p><a href="{{ reset_url }}">Zresetuj hasło</a></p>',
   '<p>Link wygasa za {{ token_lifetime_minutes }} min (ważny do {{ expires_at }} UTC).</p>'
 ),
 CONCAT(
   'Witaj {{ user_name }},\n\nLink do resetu hasła w {{ app_name }}:\n{{ reset_url }}\n\n',
   'Ważny przez {{ token_lifetime_minutes }} min (do {{ expires_at }} UTC).'
 ),
 'pl', 'automatic', 'Password reset email template for storefront customer accounts (PL)', 'active', 1, 1, 1),

('PASSWORD_RESET', 'Storefront Customer Password Reset (EN)', 'customer_auth',
 'Password reset request - {{ app_name }}',
 CONCAT(
   '<p>Hello {{ user_name }},</p>',
   '<p>We received a request to reset the password for your account at <strong>{{ app_name }}</strong>.</p>',
   '<p><a href="{{ reset_url }}">Reset password</a></p>',
   '<p>This link expires in {{ token_lifetime_minutes }} minutes (valid until {{ expires_at }} UTC).</p>'
 ),
 CONCAT(
   'Hello {{ user_name }},\n\nPassword reset link for {{ app_name }}:\n{{ reset_url }}\n\n',
   'Valid for {{ token_lifetime_minutes }} minutes (until {{ expires_at }} UTC).'
 ),
 'en', 'automatic', 'Password reset email template for storefront customer accounts (EN)', 'active', 1, 1, 1),

('PASSWORD_CHANGED', 'Potwierdzenie zmiany hasła klienta (PL)', 'customer_auth',
 'Twoje hasło zostało zmienione - {{ app_name }}',
 CONCAT(
   '<p>Witaj {{ user_name }},</p>',
   '<p>Twoje hasło w <strong>{{ app_name }}</strong> zostało zaktualizowane {{ changed_at }} UTC ',
   '(IP: {{ ip_address }}).</p>'
 ),
 'Witaj {{ user_name }},\n\nTwoje hasło w {{ app_name }} zmieniono {{ changed_at }} UTC (IP: {{ ip_address }}).',
 'pl', 'automatic', 'Security notification after storefront password change (PL)', 'active', 1, 1, 1),

('PASSWORD_CHANGED', 'Storefront Customer Password Changed Alert (EN)', 'customer_auth',
 'Your password has been updated - {{ app_name }}',
 CONCAT(
   '<p>Hello {{ user_name }},</p>',
   '<p>Your password for <strong>{{ app_name }}</strong> was updated at {{ changed_at }} UTC ',
   '(IP: {{ ip_address }}).</p>'
 ),
 CONCAT(
   'Hello {{ user_name }},\n\nYour password for {{ app_name }} was updated at {{ changed_at }} UTC ',
   '(IP: {{ ip_address }}).'
 ),
 'en', 'automatic', 'Security notification after storefront password change (EN)', 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `subject` = VALUES(`subject`),
  `body_html` = VALUES(`body_html`),
  `body_text` = VALUES(`body_text`),
  `status` = 'active',
  `special_access` = 1;
