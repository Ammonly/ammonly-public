<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Resolves SPF, DKIM, and DMARC verification statuses from raw MIME headers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client
 */
final readonly class MimeSecurityHeaderResolver
{
    /**
     * Resolves SPF check status from Authentication-Results or Received-SPF headers.
     *
     * @param array<string, string> $headers Normalized headers.
     * @return string SPF status ('pass', 'fail', 'softfail', 'neutral', 'none').
     */
    public function resolveSpfStatus(array $headers): string
    {
        $authRes = (string) ($headers['authentication-results'] ?? '');
        $recSpf  = (string) ($headers['received-spf'] ?? '');

        if (preg_match('/spf=(pass|fail|softfail|neutral)/i', $authRes, $m)
            || preg_match('/^(pass|fail|softfail|neutral)/i', $recSpf, $m)) {
            return strtolower($m[1]);
        }

        return 'none';
    }

    /**
     * Resolves DKIM signature check status.
     *
     * @param array<string, string> $headers Normalized headers.
     * @return string DKIM status ('pass', 'fail', 'present', 'none').
     */
    public function resolveDkimStatus(array $headers): string
    {
        $authRes = (string) ($headers['authentication-results'] ?? '');
        if (preg_match('/dkim=(pass|fail)/i', $authRes, $m)) {
            return strtolower($m[1]);
        }

        return isset($headers['dkim-signature']) ? 'present' : 'none';
    }

    /**
     * Resolves DMARC policy validation status.
     *
     * @param array<string, string> $headers Normalized headers.
     * @return string DMARC status ('pass', 'fail', 'none').
     */
    public function resolveDmarcStatus(array $headers): string
    {
        $authRes = (string) ($headers['authentication-results'] ?? '');
        if (preg_match('/dmarc=(pass|fail)/i', $authRes, $m)) {
            return strtolower($m[1]);
        }

        return 'none';
    }
}
