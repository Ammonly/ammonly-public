<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Sieve;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use InvalidArgumentException;
use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;

/**
 * Native RFC 5804 ManageSieve Stream Client (TCP 4190).
 *
 * Enforces mandatory `SsrfGuard` IP-pinning against DNS rebinding, negotiates `STARTTLS`
 * with SNI peer verification, supports `SASL PLAIN` and `SASL XOAUTH2`, and validates
 * scripts via `CHECKSCRIPT` prior to `PUTSCRIPT` + `SETACTIVE`.
 */
final class ManageSieveSocketClient
{
    private const array ALLOWED_SIEVE_PORTS = [4190, 2000];
    private const int MAX_LITERAL_BYTES = 1048576; // 1 MiB literal read ceiling
    private const int MAX_SCRIPT_BYTES = 65536;    // 64 KiB outbound script ceiling

    /** @var resource|null */
    private $socket = null;

    /** @var array<string, string> */
    private array $capabilities = [];

    private bool $tlsActive = false;
    private bool $requireTlsOnAuth = false;
    private int $connectTimeoutSeconds = 5;
    private int $streamTimeoutSeconds = 15;

    public function __construct(
        private readonly bool $allowPrivateHosts = false,
    ) {
    }

    /**
     * Attaches a pre-opened stream (used in deterministic unit tests).
     *
     * @param resource              $stream
     * @param array<string, string> $capabilities
     */
    public function attachStream($stream, array $capabilities = [], bool $tlsActive = true): void
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('ManageSieve stream must be a valid resource.');
        }
        $this->socket = $stream;
        $this->capabilities = $capabilities;
        $this->tlsActive = $tlsActive;
        $this->requireTlsOnAuth = false;
    }

    public function hasCapability(string $name): bool
    {
        return isset($this->capabilities[strtoupper(trim($name))]);
    }

    /** @return list<string> Lowercase Sieve extension tokens advertised in `SIEVE` banner. */
    public function getSupportedSieveExtensions(): array
    {
        $raw = strtolower(trim($this->capabilities['SIEVE'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/\s+/', $raw);

        return array_values(array_unique(array_filter($parts ?: [], static fn(string $ext): bool => $ext !== '')));
    }

    /** Connects to ManageSieve server with SSRF IP-pinning and mandatory/optional TLS. */
    public function connect(
        string $host,
        int $port = 4190,
        string $encryption = 'starttls',
        bool $allowSelfSigned = false,
        bool $requireTls = true,
    ): void {
        $this->disconnect();
        $sec = strtolower(trim($encryption));
        if ($requireTls && $sec === 'none') {
            throw new WebmailProtocolException('ManageSieve server policy requires TLS encryption.');
        }
        [$pinnedHost, $cleanHost] = $this->resolveSafeEndpoint($host, $port);
        $isDirectSsl = $sec === 'ssl';
        $uri = sprintf('%s://%s:%d', $isDirectSsl ? 'ssl' : 'tcp', $pinnedHost, $port);

        $ctx = stream_context_create([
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
        $sock = @stream_socket_client($uri, $errno, $errstr, $this->connectTimeoutSeconds, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($sock)) {
            throw new WebmailProtocolException(sprintf('ManageSieve connection failed (%s): %s', $uri, $errstr));
        }
        stream_set_timeout($sock, $this->streamTimeoutSeconds);
        $this->socket = $sock;
        $this->tlsActive = $isDirectSsl;
        $this->requireTlsOnAuth = $requireTls;
        $this->readCapabilityBanner();

        if (!$isDirectSsl && ($sec === 'starttls' || $sec === 'tls')) {
            if (!$this->hasCapability('STARTTLS')) {
                $this->disconnect();
                throw new WebmailProtocolException('ManageSieve server does not advertise STARTTLS capability.');
            }
            $this->negotiateStarttls();
        }
    }

    public function authenticatePlain(string $username, string $password): void
    {
        if ($this->requireTlsOnAuth && !$this->tlsActive) {
            throw new WebmailProtocolException('Refusing ManageSieve SASL PLAIN authentication without active TLS.');
        }
        $this->assertCleanCredential($username);
        $this->assertCleanCredential($password);
        $token = base64_encode("\x00" . $username . "\x00" . $password);
        $this->sendCommand(sprintf('AUTHENTICATE "PLAIN" "%s"', $token));
        $this->assertResponseOk($this->readResponse());
    }

    public function authenticateOAuth2(string $username, string $accessToken): void
    {
        if ($this->requireTlsOnAuth && !$this->tlsActive) {
            throw new WebmailProtocolException('Refusing ManageSieve SASL XOAUTH2 authentication without active TLS.');
        }
        $this->assertCleanCredential($username);
        $this->assertCleanCredential($accessToken);
        $token = base64_encode("user={$username}\x01auth=Bearer {$accessToken}\x01\x01");
        $this->sendCommand(sprintf('AUTHENTICATE "XOAUTH2" "%s"', $token));
        $this->assertResponseOk($this->readResponse());
    }

    /** @return array{scripts: list<string>, active: ?string} */
    public function listScripts(): array
    {
        $this->sendCommand('LISTSCRIPTS');
        $scripts = [];
        $active = null;
        while (true) {
            $line = $this->readLine();
            if (preg_match('/^(OK|NO|BYE)\b/i', $line) === 1) {
                $this->consumeStatusTrailingLiteral($line);
                if (!str_starts_with(strtoupper($line), 'OK')) {
                    throw new WebmailProtocolException('ManageSieve LISTSCRIPTS rejected: ' . $line);
                }
                return ['scripts' => $scripts, 'active' => $active];
            }
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(\s+ACTIVE)?$/i', trim($line), $m) === 1) {
                $name = stripcslashes($m[1]);
                $scripts[] = $name;
                if (!empty($m[2])) {
                    $active = $name;
                }
            }
        }
    }

    public function getScript(string $scriptName): string
    {
        $safeName = $this->escapeQuoted($scriptName);
        $this->sendCommand(sprintf('GETSCRIPT "%s"', $safeName));
        $resp = $this->readResponse();
        if (str_starts_with(strtoupper($resp['status']), 'NO')) {
            return '';
        }
        $this->assertResponseOk($resp);

        return $resp['literal'] ?? '';
    }

    public function checkScript(string $scriptContent): void
    {
        $normalized = $this->normalizeCrlf($scriptContent);
        if (strlen($normalized) > self::MAX_SCRIPT_BYTES) {
            throw new InvalidArgumentException('ManageSieve script exceeds maximum allowed size (64 KB).');
        }
        $this->writeRaw(sprintf("CHECKSCRIPT {%d+}\r\n%s\r\n", strlen($normalized), $normalized));
        $this->assertResponseOk($this->readResponse());
    }

    public function putAndActivateScript(string $scriptName, string $scriptContent, bool $activate = true): void
    {
        $this->checkScript($scriptContent);
        $safeName = $this->escapeQuoted($scriptName);
        $normalized = $this->normalizeCrlf($scriptContent);
        $this->writeRaw(sprintf("PUTSCRIPT \"%s\" {%d+}\r\n%s\r\n", $safeName, strlen($normalized), $normalized));
        $this->assertResponseOk($this->readResponse());

        $activeTarget = $activate ? $safeName : '';
        $this->sendCommand(sprintf('SETACTIVE "%s"', $activeTarget));
        $this->assertResponseOk($this->readResponse());
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            try {
                @fwrite($this->socket, "LOGOUT\r\n");
            } catch (Exception $e) {
                error_log('[ManageSieveSocketClient] Logout write ignored: ' . $e->getMessage());
            }
            @fclose($this->socket);
            $this->socket = null;
        }
        $this->tlsActive = false;
        $this->requireTlsOnAuth = false;
    }

    private function negotiateStarttls(): void
    {
        $this->sendCommand('STARTTLS');
        $this->assertResponseOk($this->readResponse());
        $crypto = defined('STREAM_CRYPTO_METHOD_TLS_CLIENT')
            ? STREAM_CRYPTO_METHOD_TLS_CLIENT
            : (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        if (!is_resource($this->socket) || @stream_socket_enable_crypto($this->socket, true, $crypto) !== true) {
            throw new WebmailProtocolException('ManageSieve STARTTLS handshake failed.');
        }
        $this->tlsActive = true;
        $this->readCapabilityBanner();
    }

    private function readCapabilityBanner(): void
    {
        $this->capabilities = [];
        while (true) {
            $line = $this->readLine();
            if (preg_match('/^"([^"]+)"(?:\s+"([^"]*)")?/', $line, $m) === 1) {
                $this->capabilities[strtoupper($m[1])] = $m[2] ?? '';
                continue;
            }
            if (str_starts_with(strtoupper($line), 'OK')) {
                return;
            }
            throw new WebmailProtocolException('Unexpected ManageSieve greeting line: ' . $line);
        }
    }

    /** @return array{status: string, literal: ?string} */
    private function readResponse(): array
    {
        $literal = null;
        while (true) {
            $line = $this->readLine();
            if (preg_match('/^\{(\d+)\+?\}$/', trim($line), $m) === 1) {
                $literal = $this->readBytes((int) $m[1]);
                $this->readLine();
                continue;
            }
            if (preg_match('/^(OK|NO|BYE)\b/i', $line) === 1) {
                $trailing = $this->consumeStatusTrailingLiteral($line);
                return ['status' => $line, 'literal' => $literal ?? $trailing];
            }
        }
    }

    private function consumeStatusTrailingLiteral(string $statusLine): ?string
    {
        if (preg_match('/\{(\d+)\+?\}\s*$/', $statusLine, $m) !== 1) {
            return null;
        }
        $bytes = $this->readBytes((int) $m[1]);
        $this->readLine();
        return $bytes;
    }

    /** @param array{status: string, literal: ?string} $resp */
    private function assertResponseOk(array $resp): void
    {
        if (!str_starts_with(strtoupper($resp['status']), 'OK')) {
            throw new WebmailProtocolException('ManageSieve command rejected: ' . $resp['status']);
        }
    }

    private function sendCommand(string $cmd): void
    {
        if (str_contains($cmd, "\r") || str_contains($cmd, "\n")) {
            throw new InvalidArgumentException('ManageSieve command cannot contain CR/LF.');
        }
        $this->writeRaw($cmd . "\r\n");
    }

    private function writeRaw(string $payload): void
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException('ManageSieve socket is not connected.');
        }
        $total = strlen($payload);
        $offset = 0;
        while ($offset < $total) {
            $written = @fwrite($this->socket, substr($payload, $offset));
            if ($written === false || $written === 0) {
                throw new WebmailProtocolException('Failed to write ManageSieve payload.');
            }
            $offset += $written;
        }
    }

    private function readLine(): string
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException('ManageSieve socket is closed.');
        }
        $line = fgets($this->socket, 16384);
        if ($line === false) {
            throw new WebmailProtocolException('ManageSieve socket EOF or timeout.');
        }

        return rtrim($line, "\r\n");
    }

    private function readBytes(int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        if ($length > self::MAX_LITERAL_BYTES) {
            throw new WebmailProtocolException('ManageSieve literal exceeds 1 MiB ceiling.');
        }
        $buf = '';
        $rem = $length;
        while ($rem > 0 && is_resource($this->socket) && !feof($this->socket)) {
            $chunk = fread($this->socket, min($rem, 8192));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
            $rem -= strlen($chunk);
        }

        return $buf;
    }

    /** @return array{0: string, 1: string} */
    private function resolveSafeEndpoint(string $host, int $port): array
    {
        $portOk = in_array($port, self::ALLOWED_SIEVE_PORTS, true)
            || ($this->allowPrivateHosts && $port >= 1 && $port <= 65535);
        if (!$portOk) {
            throw new WebmailProtocolException(sprintf('Disallowed ManageSieve TCP port: %d.', $port));
        }
        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($cleanHost === '' || SsrfGuard::isCloudMetadataTarget($cleanHost)) {
            throw new WebmailProtocolException('SSRF protection blocked ManageSieve server host.');
        }
        try {
            $pinnedIp = SsrfGuard::resolveAndValidateHost($cleanHost, $this->allowPrivateHosts);
        } catch (InvalidArgumentException) {
            throw new WebmailProtocolException('SSRF protection blocked unresolvable or private ManageSieve host.');
        }

        return [str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp, $cleanHost];
    }

    private function escapeQuoted(string $val): string
    {
        $clean = str_replace(["\r", "\n", "\0"], '', trim($val));
        if ($clean === '') {
            throw new InvalidArgumentException('ManageSieve script name cannot be empty.');
        }
        return addcslashes($clean, '"\\');
    }

    private function assertCleanCredential(string $val): void
    {
        if ($val === '' || preg_match('/[\r\n\x00\x01]/', $val) === 1) {
            throw new InvalidArgumentException('Invalid ManageSieve SASL credential.');
        }
    }

    private function normalizeCrlf(string $text): string
    {
        return preg_replace("/(?<!\r)\n/", "\r\n", $text) ?? $text;
    }
}
