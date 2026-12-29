<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;
use InvalidArgumentException;

/**
 * SSRF IP-Pinned IMAP TLS/TCP Stream Socket Dialer and STARTTLS Upgrader.
 */
readonly class ImapTlsSocketOpener
{
    private const array ALLOWED_MAIL_PORTS = [110, 143, 993, 995];

    public function __construct(
        private bool $allowPrivateHosts = false,
    ) {
    }

    /**
     * Opens an SSRF-validated, IP-pinned TCP or implicit SSL stream socket with SNI preserved.
     *
     * @return array{0: resource, 1: bool} `[socket, isDirectSsl]`
     */
    public function openSocket(
        string $host,
        int $port,
        string $encryption,
        bool $allowSelfSigned,
        int $connectTimeoutSeconds,
        int $streamTimeoutSeconds,
    ): array {
        [$pinnedSocketHost, $cleanHost] = $this->resolveSafeImapEndpoint($host, $port);
        $isDirectSsl = strtolower($encryption) === 'ssl' || $port === 993;
        $remoteUri = sprintf('%s://%s:%d', $isDirectSsl ? 'ssl' : 'tcp', $pinnedSocketHost, $port);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => !$allowSelfSigned,
                'verify_peer_name'  => !$allowSelfSigned,
                'allow_self_signed' => $allowSelfSigned,
                'SNI_enabled'       => true,
                'peer_name'         => $cleanHost,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remoteUri,
            $errno,
            $errstr,
            $connectTimeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new WebmailProtocolException(
                sprintf('Failed to connect to IMAP server "%s": %s', $remoteUri, $errstr)
            );
        }

        stream_set_timeout($socket, $streamTimeoutSeconds);

        return [$socket, $isDirectSsl];
    }

    /**
     * Opens an SSRF-validated, IP-pinned non-blocking async TCP socket for multiplexed `stream_select()` probing.
     *
     * @param array<string, array{0: string, 1: string}> $endpointMemo Optional per-batch host:port SSRF memo cache.
     * @return array{0: resource, 1: bool} `[socket, isDirectSsl]`
     */
    public function openAsyncTcpSocket(
        string $host,
        int $port,
        string $encryption,
        bool $allowSelfSigned,
        int $connectTimeoutSeconds,
        array &$endpointMemo = [],
    ): array {
        $memoKey = strtolower(trim($host)) . ':' . $port;
        if (!isset($endpointMemo[$memoKey])) {
            $endpointMemo[$memoKey] = $this->resolveSafeImapEndpoint($host, $port);
        }
        [$pinnedSocketHost, $cleanHost] = $endpointMemo[$memoKey];
        $isDirectSsl = strtolower($encryption) === 'ssl' || $port === 993;
        $remoteUri = sprintf('tcp://%s:%d', $pinnedSocketHost, $port);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => !$allowSelfSigned,
                'verify_peer_name'  => !$allowSelfSigned,
                'allow_self_signed' => $allowSelfSigned,
                'SNI_enabled'       => true,
                'peer_name'         => $cleanHost,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remoteUri,
            $errno,
            $errstr,
            $connectTimeoutSeconds,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new WebmailProtocolException(
                sprintf('Failed to initiate async IMAP connection to "%s": %s', $remoteUri, $errstr)
            );
        }
        stream_set_blocking($socket, false);

        return [$socket, $isDirectSsl];
    }

    /**
     * Advances a non-blocking TLS 1.2/1.3 handshake (`true` = ready, `null` = wants I/O, throws on error).
     *
     * @param resource $socket
     */
    public function pollEnableCrypto($socket): ?bool
    {
        $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLS_CLIENT')
            ? STREAM_CRYPTO_METHOD_TLS_CLIENT
            : (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        $res = @stream_socket_enable_crypto($socket, true, $cryptoMethod);
        if ($res === true) {
            return true;
        }
        if ($res === 0) {
            return null;
        }

        throw new WebmailProtocolException('Non-blocking TLS cryptographic handshake failed.');
    }

    /**
     * Enables TLS 1.2/1.3 stream cryptography after a successful `STARTTLS` command response.
     *
     * @param resource $socket
     */
    public function enableStarttlsCrypto($socket): void
    {
        $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLS_CLIENT')
            ? STREAM_CRYPTO_METHOD_TLS_CLIENT
            : (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        if (@stream_socket_enable_crypto($socket, true, $cryptoMethod) !== true) {
            throw new WebmailProtocolException('STARTTLS cryptographic handshake failed.');
        }
    }

    /** @return array{0: string, 1: string} */
    private function resolveSafeImapEndpoint(string $host, int $port): array
    {
        $isPortAllowed = in_array($port, self::ALLOWED_MAIL_PORTS, true)
            || ($this->allowPrivateHosts && $port >= 1 && $port <= 65535);
        if (!$isPortAllowed) {
            throw new WebmailProtocolException(sprintf('Disallowed or invalid IMAP server port: %d.', $port));
        }

        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if (
            $cleanHost === '' || str_contains($host, "\r") || str_contains($host, "\n")
            || SsrfGuard::isCloudMetadataTarget($cleanHost)
        ) {
            throw new WebmailProtocolException('SSRF protection blocked restricted IMAP server host.');
        }

        try {
            $pinnedIp = SsrfGuard::resolveAndValidateHost($cleanHost, $this->allowPrivateHosts);
        } catch (InvalidArgumentException) {
            throw new WebmailProtocolException('SSRF protection blocked unresolvable or private IMAP server host.');
        }

        return [str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp, $cleanHost];
    }
}
