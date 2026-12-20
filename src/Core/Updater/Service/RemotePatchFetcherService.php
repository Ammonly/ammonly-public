<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Updater\Exception\UpdaterException;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Closure;
use InvalidArgumentException;

/**
 * Downloads remote hotfix `.zip` archives over HTTPS with strict SSRF IP-pinning on every redirect hop.
 *
 * Enforces:
 * - Zero hardcoded external domains; optional operator host allowlist.
 * - Mandatory `https://` scheme (port 443) and rejection of embedded URL credentials.
 * - Hop-by-hop `SsrfGuard::buildPinnedCurlOptions()` (`CURLOPT_RESOLVE`) up to 3 redirects.
 * - Streaming byte cap (`25 MiB` default), ZIP magic-byte verification, and query-string stripping for audit logs.
 *
 * @phpstan-type RemoteFetchResult array{
 *     temp_path: string,
 *     filename: string,
 *     sanitized_url: string,
 *     size_bytes: int,
 *     sha256: string
 * }
 * @package App\Core\Updater\Service
 */
final readonly class RemotePatchFetcherService
{
    public const int DEFAULT_MAX_BYTES = 26_214_400;
    public const int MAX_RELEASE_BYTES = 104_857_600;
    private const int MAX_REDIRECTS = 3;
    private const string HTTPS_PREFIX = 'https://';
    private const string ZIP_LOCAL_HEADER_MAGIC = "PK\x03\x04";
    private const string ZIP_EMPTY_ARCHIVE_MAGIC = "PK\x05\x06";

    private ?Closure $dnsResolver;
    private ?Closure $transportRunner;

    /**
     * @param list<string> $allowedHosts Optional lowercase host allowlist from instance settings; empty allows any
     *                                   public HTTPS host (cryptographic Ed25519 verification remains mandatory).
     * @param (callable(string): list<string>)|null $dnsResolver Optional deterministic DNS resolver for unit tests.
     * @param callable|null $transportRunner Optional HTTP transport runner override for unit tests.
     */
    public function __construct(
        private string $projectRoot,
        private array $allowedHosts = [],
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?callable $dnsResolver = null,
        ?callable $transportRunner = null,
    ) {
        $this->dnsResolver = $dnsResolver !== null ? Closure::fromCallable($dnsResolver) : null;
        $this->transportRunner = $transportRunner !== null ? Closure::fromCallable($transportRunner) : null;
    }

    public function withMaxBytes(int $maxBytes): self
    {
        return new self(
            $this->projectRoot,
            $this->allowedHosts,
            max(1024, $maxBytes),
            $this->dnsResolver,
            $this->transportRunner
        );
    }

    /**
     * @return RemoteFetchResult
     * @throws UpdaterException
     */
    public function fetchToTempArchive(string $rawUrl, ?string $expectedSha256 = null): array
    {
        $cleanUrl = trim($rawUrl);
        $this->assertHttpsTargetAllowed($cleanUrl);

        $tempDir = rtrim($this->projectRoot, '/\\') . '/storage/temp';
        SafeDirectory::ensure($tempDir, 0750);
        $tempPath = $tempDir . '/remote_hotfix_' . bin2hex(random_bytes(8)) . '.zip';

        try {
            $finalUrl = $this->downloadWithPinnedRedirects($cleanUrl, $tempPath);
            @chmod($tempPath, 0600);
            $sizeBytes = max(0, (int) (@filesize($tempPath) ?: 0));
            $this->assertValidZipArchive($tempPath, $sizeBytes);

            $actualSha = strtolower((string) (hash_file('sha256', $tempPath) ?: ''));
            if ($expectedSha256 !== null && trim($expectedSha256) !== '') {
                $normExpected = strtolower(trim($expectedSha256));
                if (preg_match('/\A[a-f\d]{64}\z/', $normExpected) !== 1 || !hash_equals($normExpected, $actualSha)) {
                    throw new UpdaterException(
                        sprintf('Downloaded hotfix SHA-256 (%s) does not match expected digest.', $actualSha)
                    );
                }
            }

            return [
                'temp_path'     => $tempPath,
                'filename'      => $this->deriveSafeFilename($cleanUrl, $finalUrl),
                'sanitized_url' => $this->stripQueryAndFragment($cleanUrl),
                'size_bytes'    => $sizeBytes,
                'sha256'        => $actualSha,
            ];
        } catch (UpdaterException $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw $e;
        }
    }

    private function downloadWithPinnedRedirects(string $initialUrl, string $destPath): string
    {
        $currentUrl = $initialUrl;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $this->assertHttpsTargetAllowed($currentUrl);
            try {
                $pinnedOpts = SsrfGuard::buildPinnedCurlOptions($currentUrl, false, $this->dnsResolver);
            } catch (InvalidArgumentException $e) {
                throw new UpdaterException('Remote hotfix URL rejected by SSRF guard: ' . $e->getMessage(), 0, $e);
            }
            $pinnedOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;

            $hopResult = $this->executeSingleHop($currentUrl, $pinnedOpts, $destPath);
            $status = $hopResult['status'];
            if ($status >= 200 && $status < 300) {
                return $currentUrl;
            }
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($hop === self::MAX_REDIRECTS) {
                    throw new UpdaterException('Remote hotfix URL exceeded maximum allowed HTTPS redirects (3).');
                }
                $location = trim((string) ($hopResult['headers']['location'] ?? ''));
                if ($location === '') {
                    throw new UpdaterException('Remote server returned redirect without Location header.');
                }
                $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);
                continue;
            }

            throw new UpdaterException(sprintf('Remote hotfix download failed with HTTP status %d.', $status));
        }

        throw new UpdaterException('Remote hotfix download failed.');
    }

    /**
     * @param array<int, mixed> $pinnedOpts
     * @return array{status: int, headers: array<string, string>}
     */
    private function executeSingleHop(string $url, array $pinnedOpts, string $destPath): array
    {
        $limitMib = max(1, (int) round($this->maxBytes / 1_048_576));
        if ($this->transportRunner !== null) {
            $sim = ($this->transportRunner)($url, $pinnedOpts, $this->maxBytes);
            if (strlen($sim['body']) > $this->maxBytes) {
                throw new UpdaterException(
                    sprintf('Remote hotfix archive exceeds maximum allowed download size (%d MiB).', $limitMib)
                );
            }
            file_put_contents($destPath, $sim['body']);

            return ['status' => $sim['status'], 'headers' => array_change_key_case($sim['headers'], CASE_LOWER)];
        }

        return $this->streamCurlHop($url, $pinnedOpts, $destPath, $limitMib);
    }

    /**
     * @param array<int, mixed> $pinnedOpts
     * @return array{status: int, headers: array<string, string>}
     */
    private function streamCurlHop(string $url, array $pinnedOpts, string $destPath, int $limitMib): array
    {
        $fp = @fopen($destPath, 'wb');
        if ($fp === false) {
            throw new UpdaterException('Unable to open temporary file for remote hotfix download.');
        }

        /** @var array<string, string> $respHeaders */
        $respHeaders = [];
        $downloaded = 0;
        $maxBytes = $this->maxBytes;
        $overflowed = false;

        $totalTimeout = max(60, min(600, (int) ceil($this->maxBytes / 262_144)));
        $ch = curl_init();
        curl_setopt_array($ch, $pinnedOpts + [
            CURLOPT_URL            => $url,
            CURLOPT_HTTPGET        => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_LOW_SPEED_LIMIT => 10_240,
            CURLOPT_LOW_SPEED_TIME => 30,
            CURLOPT_TIMEOUT        => $totalTimeout,
            CURLOPT_USERAGENT      => 'Ammonly-Hotfix-Updater/1.0',
            CURLOPT_HTTPHEADER     => ['Accept: application/zip, application/octet-stream'],
        ]);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function (mixed ...$args) use (&$respHeaders): int {
            $line = isset($args[1]) && is_string($args[1]) ? $args[1] : '';
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        });
        curl_setopt(
            $ch,
            CURLOPT_WRITEFUNCTION,
            static function (mixed ...$args) use ($fp, &$downloaded, $maxBytes, &$overflowed): int {
                $chunk = isset($args[1]) && is_string($args[1]) ? $args[1] : '';
                $len = strlen($chunk);
                if ($downloaded + $len > $maxBytes) {
                    $overflowed = true;
                    return 0;
                }
                $written = fwrite($fp, $chunk);
                if ($written !== $len) {
                    return 0;
                }
                $downloaded += $written;
                return $written;
            }
        );

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);
        fclose($fp);

        if ($overflowed) {
            throw new UpdaterException(
                sprintf('Remote hotfix archive exceeds maximum allowed download size (%d MiB).', $limitMib)
            );
        }
        if ($ok === false) {
            throw new UpdaterException('Remote hotfix HTTPS download error: ' . $err);
        }

        return ['status' => $status, 'headers' => $respHeaders];
    }

    private function assertHttpsTargetAllowed(string $url): void
    {
        if (
            $url === ''
            || strlen($url) > 2000
            || preg_match('/[\x00-\x20;&|$\`"\'<>\\\\()]/', $url) === 1
        ) {
            throw new UpdaterException('Invalid or unsafe characters in remote package URL.');
        }
        $afterScheme = str_starts_with(strtolower($url), 'https://') ? substr($url, 8) : '';
        $authority = explode('/', $afterScheme, 2)[0];
        if ($authority === '' || str_contains($authority, '@')) {
            throw new UpdaterException('Only credential-free https:// URLs are permitted for remote hotfix downloads.');
        }

        $parsed = SafeUriParser::parse($url);
        if ($parsed === null || $parsed->scheme !== 'https' || $parsed->host === null || $parsed->host === '') {
            throw new UpdaterException('Remote hotfix URL must use a valid https:// host.');
        }
        if ($parsed->port !== null && $parsed->port !== 443) {
            throw new UpdaterException('Remote hotfix URL must use standard HTTPS port 443.');
        }

        if ($this->allowedHosts !== []) {
            $normHost = strtolower(trim($parsed->host, '.'));
            $normalizedAllowed = array_map(
                static fn(string $h): string => strtolower(trim($h, " \t\n\r\0\x0B.")),
                $this->allowedHosts
            );
            if (!in_array($normHost, $normalizedAllowed, true)) {
                throw new UpdaterException(sprintf('Host "%s" is not in the configured patch allowlist.', $normHost));
            }
        }
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (str_starts_with(strtolower($location), self::HTTPS_PREFIX)) {
            return $location;
        }
        if (str_starts_with($location, '//') || preg_match('#\A[a-z][a-z\d+.-]*:#i', $location) === 1) {
            throw new UpdaterException('Non-HTTPS or protocol-relative redirect target rejected.');
        }

        $parsed = SafeUriParser::parse($baseUrl);
        if ($parsed === null || $parsed->host === null) {
            throw new UpdaterException('Unable to resolve relative redirect URL.');
        }
        $origin = self::HTTPS_PREFIX . $parsed->host;

        return str_starts_with($location, '/') ? ($origin . $location) : ($origin . '/' . $location);
    }

    private function assertValidZipArchive(string $filePath, int $sizeBytes): void
    {
        if ($sizeBytes < 22 || $sizeBytes > $this->maxBytes) {
            throw new UpdaterException('Downloaded hotfix file is empty or outside valid ZIP size bounds.');
        }
        $fp = @fopen($filePath, 'rb');
        $magic = is_resource($fp) ? (string) fread($fp, 4) : '';
        if (is_resource($fp)) {
            fclose($fp);
        }
        if ($magic !== self::ZIP_LOCAL_HEADER_MAGIC && $magic !== self::ZIP_EMPTY_ARCHIVE_MAGIC) {
            throw new UpdaterException('Downloaded URL resource is not a valid ZIP archive (magic bytes mismatch).');
        }
    }

    private function deriveSafeFilename(string $initialUrl, string $finalUrl): string
    {
        foreach ([$initialUrl, $finalUrl] as $candidate) {
            $path = (string) parse_url($candidate, PHP_URL_PATH);
            $base = basename($path);
            if ($base !== '' && str_ends_with(strtolower($base), '.zip')) {
                $clean = (string) preg_replace('/[^\w.-]/', '_', $base);

                return substr($clean, 0, 180);
            }
        }

        return 'remote-hotfix.zip';
    }

    private function stripQueryAndFragment(string $url): string
    {
        $parsed = SafeUriParser::parse($url);
        if ($parsed === null || $parsed->host === null) {
            return 'https://invalid';
        }
        $path = $parsed->path ?? '/';

        return self::HTTPS_PREFIX . $parsed->host . ($path !== '' ? $path : '/');
    }
}
