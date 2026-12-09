<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Removes the query string and fragment from a URL before it is written to a log.
 *
 * Links opened from e-mails carry one-time secrets in the query string (password reset, preview, RSVP, CSAT tokens).
 * Logs are read by more people than those secrets are meant for, so a logged URL keeps only scheme, host and path.
 */
final readonly class LoggedUrlRedactor
{
    public static function stripQueryAndFragment(string $url): string
    {
        $cut = strcspn($url, '?#');

        return substr($url, 0, $cut);
    }
}
