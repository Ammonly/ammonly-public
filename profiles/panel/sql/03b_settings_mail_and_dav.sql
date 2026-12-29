-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Configurable Webmail, S/MIME, Inbound Scanner & DAV Security Parameters
-- ============================================================================

INSERT IGNORE INTO `t1_core_settings_records`
(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, `description`, `category`, `used_by`,
 `created_by`, `owner`)
VALUES
('mail.mime_max_depth', '16', 'integer', 1, 0,
 'Maximum recursion depth across multipart and nested message/rfc822 MIME parts',
 'mail', 'ImapMimeParser::parseMessage()', 1, 1),
('mail.mime_max_parts', '200', 'integer', 1, 0,
 'Maximum total MIME sections parsed across nested envelopes before treating extras as raw attachments',
 'mail', 'ImapMimeParser::parseMessage()', 1, 1),
('mail.smime_auto_harvest_policy', 'trusted_matching_no_overwrite', 'string', 0, 0,
 'S/MIME cert harvest policy (trusted_matching_no_overwrite, trusted_matching_allow_rotation, off)',
 'mail', 'WebmailMessageDetailReader::enrichWithSmimeProcessing()', 1, 1),
('mail.inbound_ticket_link_policy', 'verified_party_or_internal', 'string', 0, 0,
 'Inbound TICK-* linking policy (verified_party_or_internal, any_non_failing_sender, workflow_only, disabled)',
 'mail', 'EmailEntityMatcher::resolveEntities()', 1, 1),
('mail.inbound_calendar_rsvp_policy', 'ics_verified_sender', 'string', 0, 0,
 'Inbound calendar RSVP policy (ics_verified_sender, ics_or_subject_verified_sender, disabled)',
 'mail', 'InboundCalendarReplyProcessor::processInboundReply()', 1, 1),
('mail.inbound_co_owners_from_recipients', 'matched_mailboxes_only', 'string', 0, 0,
 'Inbound To/Cc co-owner policy (matched_mailboxes_only, all_internal_recipients, none)',
 'mail', 'EmailOwnershipResolver::resolveOwnership()', 1, 1),
('mail.inbound_missing_msgid_dedup_window_minutes', '60', 'integer', 0, 0,
 'Deduplication window in minutes for inbound e-mails lacking a Message-ID header (content hash verified)',
 'mail', 'EmailScannerMatcherService::findExistingEmailRecord()', 1, 1),
('mail.trusted_authserv_ids', '', 'string', 1, 0,
 'Comma-separated trusted MTA authserv-id hostnames accepted in Authentication-Results headers',
 'mail', 'SecurityIntegrationConfigLoader::loadTrustedMailServerHostnames()', 1, 1),
('dav.setup_token_ttl_minutes', '30', 'integer', 0, 0,
 'Validity window in minutes for single-onboarding CalDAV/CardDAV device setup links and QR codes',
 'security', 'SqlDavDeviceRepository::create()', 1, 1),
('pdf.allow_verified_remote_images', '0', 'boolean', 0, 0,
 'Allow IP-pinned non-redirecting server-side image prefetch into data:image URIs during PDF generation',
 'general', 'ChromiumDocumentAssembler::isVerifiedRemoteImagePrefetchEnabled()', 1, 1),
('mail.unconfirmed_recipient_cooldown_seconds', '300', 'integer', 0, 0,
 'Minimum cooldown in seconds between unconfirmed verification e-mails sent to the same recipient address',
 'mail', 'UnconfirmedRecipientMailGuard::tryAcquire()', 1, 1),
('mail.unconfirmed_recipient_max_per_hour', '3', 'integer', 0, 0,
 'Maximum unconfirmed verification e-mails sent to the same recipient address within 1 hour',
 'mail', 'UnconfirmedRecipientMailGuard::tryAcquire()', 1, 1);
