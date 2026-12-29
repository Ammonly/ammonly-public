<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\CompromisedPasswordProviderInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;

/**
 * HaveIBeenPwned (HIBP) Password Security Provider.
 *
 * Implements NIST SP 800-63B §5.1.1.2 and OWASP ASVS v5 V2.1.7 using k-Anonymity SHA-1 prefix
 * queries against the Pwned Passwords API with local offline blacklist resilience.
 */
final readonly class HaveIBeenPwnedProvider implements CompromisedPasswordProviderInterface
{
    public const string DRIVER_NAME = 'haveibeenpwned';
    private const string DEFAULT_API_URL = '';
    private const int DEFAULT_TIMEOUT_SECONDS = 3;

    /**
     * Top high-risk breached passwords blacklist for instant offline rejection.
     *
     * @var list<string>
     */
    private const array OFFLINE_BLACKLIST = [
        'password', 'password123', '123456', '12345678', '123456789', '1234567890',
        'qwerty', 'qwerty123', 'admin', 'admin123', 'welcome', 'welcome123',
        'letmein', 'monkey', 'dragon', 'master', 'sunshine', 'princess', 'football',
        'iloveyou', 'ammonly', 'ammonly123', 'changeit', 'changeme', 'pass1234',
    ];

    public function __construct(
        private SsrfProtectionClientInterface $httpClient = new SsrfProtectionClient(),
        private string $defaultApiUrl = self::DEFAULT_API_URL
    ) {
    }

    public function getDriver(): string
    {
        return self::DRIVER_NAME;
    }

    /**
     * {@inheritdoc}
     */
    public function isCompromised(string $password, ?string $apiUrl = null, array $config = []): bool
    {
        $normalized = trim($password);
        if ($normalized === '') {
            return false;
        }

        $preliminaryStatus = $this->resolvePreliminaryStatus($normalized, $config);
        if ($preliminaryStatus !== null) {
            return $preliminaryStatus;
        }

        return $this->queryRemoteKAnonymity($normalized, $apiUrl, $config);
    }

    /**
     * Resolves offline blacklist or mock mode status before making network calls.
     *
     * @param array<string, mixed> $config
     */
    private function resolvePreliminaryStatus(string $normalized, array $config): ?bool
    {
        $offlineFallback = (bool) ($config['offline_fallback'] ?? true);
        if ($offlineFallback && in_array(strtolower($normalized), self::OFFLINE_BLACKLIST, true)) {
            return true;
        }

        if (!empty($config['mock_mode'])) {
            return str_contains(strtolower($normalized), 'compromised')
                || str_contains(strtolower($normalized), 'pwned');
        }

        return null;
    }

    /**
     * Queries remote k-Anonymity API using SHA-1 prefix mandated by NIST SP 800-63B / HIBP.
     *
     * @param array<string, mixed> $config
     */
    private function queryRemoteKAnonymity(string $normalized, ?string $apiUrl, array $config): bool
    {
        $baseUrl = trim((string) ($apiUrl ?? ($config['api_url'] ?? $this->defaultApiUrl)));
        if ($baseUrl === '') {
            return false;
        }

        // SHA-1 prefix hashing is mandated by the HIBP k-Anonymity API protocol (NIST SP 800-63B).
        $sha1 = strtoupper(hash('sha1', $normalized));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);
        $timeout = (int) ($config['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS);

        return $this->queryApiForSuffix($baseUrl, $prefix, $suffix, $timeout);
    }

    /**
     * Queries the k-Anonymity endpoint and checks whether the hash suffix exists.
     */
    private function queryApiForSuffix(string $baseUrl, string $prefix, string $suffix, int $timeout): bool
    {
        $url = rtrim($baseUrl, '/') . '/' . $prefix;

        try {
            $response = $this->httpClient->get(
                url: $url,
                headers: [
                    'User-Agent' => 'Ammonly-Security-Agent/1.0',
                    'Accept'     => 'text/plain',
                ],
                timeout: $timeout
            );

            if ($response['status'] !== 200 || empty($response['body'])) {
                return false;
            }

            return $this->hasMatchingHashSuffix((string) $response['body'], $suffix);
        } catch (Exception $e) {
            error_log('[HaveIBeenPwnedProvider] Request failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Scans body lines for matching k-Anonymity suffix.
     */
    private function hasMatchingHashSuffix(string $body, string $suffix): bool
    {
        $lines = explode("\n", str_replace("\r", '', $body));
        foreach ($lines as $line) {
            $parts = explode(':', trim($line));
            if (count($parts) >= 2 && hash_equals($parts[0], $suffix)) {
                return true;
            }
        }

        return false;
    }
}
