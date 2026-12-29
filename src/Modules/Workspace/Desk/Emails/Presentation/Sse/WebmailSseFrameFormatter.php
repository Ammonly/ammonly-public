<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Sse;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Formats RFC 8895 Server-Sent Events (SSE) frames for Webmail live notification streams.
 */
final readonly class WebmailSseFrameFormatter
{
    public static function formatInitialStateFrame(
        int $userId,
        int $mailboxesCount,
        ?int $timestamp = null,
    ): string {
        $encoded = json_encode([
            'user_id'         => $userId,
            'mailboxes_count' => $mailboxesCount,
            'timestamp'       => $timestamp ?? time(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return sprintf(
            ": connected\r\nretry: 60000\r\nevent: initial_state\r\ndata: %s\r\n\r\n",
            is_string($encoded) ? $encoded : '{}'
        );
    }
}
