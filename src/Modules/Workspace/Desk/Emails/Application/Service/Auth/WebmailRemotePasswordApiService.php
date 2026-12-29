<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SecurityIntegrationConfigLoader;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailException;

/**
 * Control-Plane Generic HTTP/REST Adapter for Remote Mail Server Password Changes (`#80 integrations`).
 *
 * Executes outbound HTTPS calls strictly on the Panel tier using `SsrfProtectionClientInterface`
 * (IP-pinned `SsrfGuard`) with declarative URL, header, and JSON payload templates (`mail_password_api`),
 * zero hardcoded vendor domains, and zero secret leakage in error messages.
 */
final readonly class WebmailRemotePasswordApiService
{
    private const array ALLOWED_METHODS = ['POST', 'PUT', 'PATCH'];

    private SsrfProtectionClientInterface $httpClient;

    public function __construct(
        private SecurityIntegrationConfigLoader $integrationLoader,
        ?SsrfProtectionClientInterface $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? new SsrfProtectionClient();
    }

    /**
     * Executes the remote password change against the configured `#80 integrations` provider.
     *
     * @throws WebmailException When integration is missing, misconfigured, or rejected by the mail server API.
     */
    public function changePasswordOnRemoteServer(
        ?int $integrationId,
        string $email,
        string $username,
        string $currentPassword,
        string $newPassword,
    ): void {
        $provider = $this->integrationLoader->loadMailPasswordApiIntegrationById($integrationId);
        if ($provider === null) {
            throw new WebmailException('Active mail_password_api integration is not configured in Panel.');
        }

        $config = $provider['config'];
        $minLength = max(8, min(128, (int) ($config['min_password_length'] ?? 12)));
        if (mb_strlen($newPassword) < $minLength) {
            throw new WebmailException(sprintf(
                'Mail server policy requires at least %d characters for the new password.',
                $minLength
            ));
        }

        $tokens = $this->buildTokenMap($email, $username, $currentPassword, $newPassword);
        $targetUrl = $this->buildEndpointUrl($provider['api_url'], $config, $tokens);
        $method = strtoupper(trim((string) ($config['http_method'] ?? 'POST')));
        if (!in_array($method, self::ALLOWED_METHODS, true)) {
            $method = 'POST';
        }

        $headers = $this->buildHeaders($provider['api_key'], $config, $tokens);
        $body = $this->buildJsonPayload($config, $tokens);
        $timeout = max(2, min(10, (int) ($config['timeout_seconds'] ?? 8)));

        $response = $this->httpClient->request($targetUrl, $method, $headers, $body, $timeout);
        $this->assertRemoteSuccess($response['status'], $response['body'], $config);
    }

    /** @return array<string, string> */
    private function buildTokenMap(
        string $email,
        string $username,
        string $currentPassword,
        string $newPassword,
    ): array {
        $cleanEmail = trim($email);
        $atPos = strpos($cleanEmail, '@');
        $localPart = $atPos !== false ? substr($cleanEmail, 0, $atPos) : $cleanEmail;
        $domain = $atPos !== false ? substr($cleanEmail, $atPos + 1) : '';

        return [
            'email'            => $cleanEmail,
            'username'         => trim($username) !== '' ? trim($username) : $cleanEmail,
            'local_part'       => $localPart,
            'domain'           => $domain,
            'current_password' => $currentPassword,
            'new_password'     => $newPassword,
        ];
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $tokens
     */
    private function buildEndpointUrl(string $baseUrl, array $config, array $tokens): string
    {
        $template = trim((string) ($config['endpoint_template'] ?? ''));
        $rawUrl = $template !== ''
            ? rtrim($baseUrl, '/') . '/' . ltrim($template, '/')
            : $baseUrl;

        $resolved = preg_replace_callback(
            '/\{\{\s*(email|username|local_part|domain)\s*\}\}/',
            static fn(array $m): string => rawurlencode($tokens[$m[1]] ?? ''),
            $rawUrl
        ) ?? $rawUrl;

        if (!str_starts_with(strtolower($resolved), 'https://')) {
            throw new WebmailException('Mail server password change API URL must use HTTPS.');
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $tokens
     * @return array<string, string>
     */
    private function buildHeaders(string $apiKey, array $config, array $tokens): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
        $scheme = strtolower(trim((string) ($config['auth_scheme'] ?? 'bearer')));
        $headerName = trim((string) ($config['auth_header_name'] ?? 'X-API-Key'));

        if ($scheme === 'bearer' && $apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        } elseif ($scheme === 'header' && $apiKey !== '' && $headerName !== '') {
            $headers[$headerName] = $apiKey;
        } elseif ($scheme === 'basic_api_key' && $apiKey !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($apiKey);
        } elseif ($scheme === 'basic_mailbox') {
            $headers['Authorization'] = 'Basic ' . base64_encode(
                $tokens['username'] . ':' . $tokens['current_password']
            );
        }

        return $headers;
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $tokens
     */
    private function buildJsonPayload(array $config, array $tokens): string
    {
        $rawTemplate = $config['payload_template'] ?? null;
        if (is_array($rawTemplate)) {
            $substituted = $this->substituteArrayPlaceholders($rawTemplate, $tokens);

            return (string) json_encode($substituted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (is_string($rawTemplate) && trim($rawTemplate) !== '') {
            $decoded = json_decode($rawTemplate, true);
            if (is_array($decoded)) {
                $substituted = $this->substituteArrayPlaceholders($decoded, $tokens);

                return (string) json_encode($substituted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return (string) json_encode([
            'email'            => $tokens['email'],
            'username'         => $tokens['username'],
            'current_password' => $tokens['current_password'],
            'new_password'     => $tokens['new_password'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<mixed>          $node
     * @param array<string, string> $tokens
     * @return array<mixed>
     */
    private function substituteArrayPlaceholders(array $node, array $tokens): array
    {
        $result = [];
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->substituteArrayPlaceholders($value, $tokens);
            } elseif (is_string($value)) {
                $result[$key] = preg_replace_callback(
                    '/\{\{\s*(email|username|local_part|domain|current_password|new_password)\s*\}\}/',
                    static fn(array $m): string => $tokens[$m[1]] ?? '',
                    $value
                ) ?? $value;
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $config */
    private function assertRemoteSuccess(int $status, string $body, array $config): void
    {
        if ($status < 200 || $status >= 300) {
            throw new WebmailException(sprintf(
                'Mail server password API rejected request with HTTP %d.',
                $status
            ));
        }

        $expectedPath = trim((string) ($config['success_json_path'] ?? ''));
        if ($expectedPath === '') {
            return;
        }

        $decoded = json_decode($body, true);
        $current = is_array($decoded) ? $decoded : null;
        foreach (explode('.', $expectedPath) as $segment) {
            $current = is_array($current) && array_key_exists($segment, $current) ? $current[$segment] : null;
        }

        $expectedVal = $config['success_json_value'] ?? true;
        if ((string) $current !== (string) $expectedVal && $current !== $expectedVal) {
            throw new WebmailException('Mail server password API reported an unsuccessful result status.');
        }
    }
}
