<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise Email HTML Body Sanitizer Contract.
 *
 * Enforces OWASP ASVS 5.0 sanitization against XSS, CSS bleeding, and privacy leaks (web bugs).
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Contract
 */
interface MailHtmlSanitizerInterface
{
    /**
     * Sanitizes raw untrusted email HTML body for safe isolated rendering.
     *
     * @param string $rawHtml           Raw HTML from email payload.
     * @param bool   $allowRemoteImages Whether external remote images are permitted.
     * @return array{html: string, hasBlockedImages: bool} Sanitized HTML and blocked status.
     */
    public function sanitize(string $rawHtml, bool $allowRemoteImages = false): array;
}
