<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Session\SessionInterface;

/**
 * Manages ephemeral session-bound nonces (`server_nonce`, 60s single-use anti-replay) and one-time
 * `.zip` download tickets (`120s` TTL, immediately wiping `raw_pairing_key` upon consumption).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\Service
 */
final readonly class BrowserExtensionSessionStateService
{
    private const string KEY_HANDSHAKE_NONCES = 'bext_handshake_nonces_v1';
    private const string KEY_DOWNLOAD_TICKETS = 'bext_download_tickets_v1';
    public const int HANDSHAKE_TTL_SECONDS = 60;
    public const int DOWNLOAD_TTL_SECONDS = 120;

    public function __construct(private SessionInterface $session)
    {
    }

    /**
     * Issues a single-use 128-bit `server_nonce` bound to `$userId` and `$crmOrigin`.
     *
     * @return array{server_nonce: string, issued_at: int}
     */
    public function issueHandshakeNonce(int $userId, string $crmOrigin, ?int $now = null): array
    {
        $ts = $now ?? time();
        $map = $this->pruneExpired($this->readMap(self::KEY_HANDSHAKE_NONCES), $ts);
        $nonce = bin2hex(random_bytes(16));
        $map[$nonce] = [
            'user_id'    => $userId,
            'origin'     => $crmOrigin,
            'issued_at'  => $ts,
            'expires_at' => $ts + self::HANDSHAKE_TTL_SECONDS,
        ];
        if (count($map) > 16) {
            $map = array_slice($map, -16, null, true);
        }
        $this->session->set(self::KEY_HANDSHAKE_NONCES, $map);

        return ['server_nonce' => $nonce, 'issued_at' => $ts];
    }

    /**
     * Atomically consumes and validates a single-use `server_nonce` (replay-resistant per OWASP ASVS 5.0 V2).
     */
    public function consumeHandshakeNonce(int $userId, string $crmOrigin, string $nonce, ?int $now = null): bool
    {
        $ts = $now ?? time();
        $map = $this->pruneExpired($this->readMap(self::KEY_HANDSHAKE_NONCES), $ts);
        $entry = $map[$nonce] ?? null;
        unset($map[$nonce]);
        $this->session->set(self::KEY_HANDSHAKE_NONCES, $map);

        return is_array($entry)
            && (int) ($entry['user_id'] ?? 0) === $userId
            && (string) ($entry['origin'] ?? '') === $crmOrigin
            && (int) ($entry['expires_at'] ?? 0) >= $ts;
    }

    /**
     * Stores a one-time `.zip` download ticket holding `raw_pairing_key` in volatile session memory (`120s` TTL).
     */
    public function issueOneTimeDownloadTicket(
        int $userId,
        string $crmOrigin,
        string $pairingId,
        string $rawPairingKey,
        string $keyHint,
        ?int $now = null,
    ): string {
        $ts = $now ?? time();
        $map = $this->pruneExpired($this->readMap(self::KEY_DOWNLOAD_TICKETS), $ts);
        $token = bin2hex(random_bytes(16));
        $map[$token] = [
            'user_id'    => $userId,
            'origin'     => $crmOrigin,
            'pairing_id' => $pairingId,
            'raw_key'    => $rawPairingKey,
            'key_hint'   => $keyHint,
            'expires_at' => $ts + self::DOWNLOAD_TTL_SECONDS,
        ];
        $this->session->set(self::KEY_DOWNLOAD_TICKETS, $map);

        return $token;
    }

    /**
     * Atomically consumes a one-time download ticket and permanently erases `raw_key` from session state.
     *
     * @return array{pairing_id: string, raw_key: string, key_hint: string, origin: string}|null
     */
    public function consumeOneTimeDownloadTicket(int $userId, string $token, ?int $now = null): ?array
    {
        if (preg_match('/^[a-f\d]{32}$/', $token) !== 1) {
            return null;
        }
        $ts = $now ?? time();
        $map = $this->pruneExpired($this->readMap(self::KEY_DOWNLOAD_TICKETS), $ts);
        $entry = $map[$token] ?? null;
        unset($map[$token]);
        $this->session->set(self::KEY_DOWNLOAD_TICKETS, $map);

        $isValid = is_array($entry)
            && (int) ($entry['user_id'] ?? 0) === $userId
            && (int) ($entry['expires_at'] ?? 0) >= $ts;

        return $isValid
            ? [
                'pairing_id' => (string) ($entry['pairing_id'] ?? ''),
                'raw_key'    => (string) ($entry['raw_key'] ?? ''),
                'key_hint'   => (string) ($entry['key_hint'] ?? ''),
                'origin'     => (string) ($entry['origin'] ?? ''),
            ]
            : null;
    }

    /** @return array<string, mixed> */
    private function readMap(string $key): array
    {
        $raw = $this->session->get($key);

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function pruneExpired(array $map, int $now): array
    {
        $clean = [];
        foreach ($map as $k => $v) {
            if (is_string($k) && is_array($v) && (int) ($v['expires_at'] ?? 0) >= $now) {
                $clean[$k] = $v;
            }
        }

        return $clean;
    }
}
