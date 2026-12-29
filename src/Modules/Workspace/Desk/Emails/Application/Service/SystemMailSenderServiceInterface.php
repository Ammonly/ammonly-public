<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for System Transactional Email Delivery Service.
 *
 * Dispatches automated transactional emails (password reset, security alerts, MFA notifications)
 * from the dedicated system mailbox with multi-language template resolution.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
interface SystemMailSenderServiceInterface
{
    /**
     * Sends transactional email based on localized database template.
     *
     * Resolves matching template for given code and recipient locale (PL/EN),
     * replaces placeholders, and transmits via the configured system SMTP mailbox.
     *
     * @param string $recipientEmail Target email address.
     * @param string $recipientName Target recipient full name.
     * @param string $templateCode Template code (e.g. PASSWORD_RESET, MFA_SECURITY_ALERT).
     * @param array<string, scalar> $variables Context variables for template substitution.
     * @param string $locale Preferred recipient locale ('pl', 'en').
     * @param array<string, string> $headers Optional RFC-compliant custom MIME headers (e.g. List-Unsubscribe).
     * @return bool True on successful transmission.
     */
    public function sendTemplateEmail(
        string $recipientEmail,
        string $recipientName,
        string $templateCode,
        array $variables,
        string $locale = 'pl',
        array $headers = []
    ): bool;

    /**
     * Sends raw transactional HTML/Text email directly from system mailbox.
     *
     * @param string $recipientEmail Target email address.
     * @param string $recipientName Target recipient full name.
     * @param string $subject Message subject.
     * @param string $htmlBody HTML body content.
     * @param string|null $textBody Optional plain text body.
     * @param array<string, string> $headers Optional RFC-compliant custom MIME headers.
     * @return bool True on successful transmission.
     */
    public function sendRawEmail(
        string $recipientEmail,
        string $recipientName,
        string $subject,
        string $htmlBody,
        ?string $textBody = null,
        array $headers = []
    ): bool;
}
