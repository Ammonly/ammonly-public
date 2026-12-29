<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;

/**
 * SSRF-hardened HTTPS cURL transport implementation for KSeF API v2.0 JSON operations.
 */
final readonly class HttpKsefTransport implements KsefTransportInterface
{
    public function __construct(
        private int $timeoutSeconds = 15,
        private int $connectTimeoutSeconds = 5,
    ) {
    }

    /** {@inheritdoc} */
    public function sendJson(
        string $baseUrl,
        string $method,
        string $endpointPath,
        array $headers = [],
        ?array $jsonBody = null,
    ): array {
        $url = rtrim($baseUrl, '/') . '/' . ltrim($endpointPath, '/');
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw KsefIntegrationException::apiProblem(
                502,
                'KSeF transport strictly requires an HTTPS URL.',
                'KSEF_TRANSPORT_HTTPS_REQUIRED'
            );
        }

        $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: false);

        $httpHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $val) {
            $cleanName = str_replace(["\r", "\n"], '', $name);
            $cleanVal = str_replace(["\r", "\n"], '', $val);
            $httpHeaders[] = $cleanName . ': ' . $cleanVal;
        }

        $encodedBody = null;
        if ($jsonBody !== null) {
            $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            $encodedBody = json_encode($jsonBody, $jsonFlags);
            $httpHeaders[] = 'Content-Type: application/json';
        }

        $startedNs = hrtime(true);
        $ch = curl_init();
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => max(1, $this->timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => max(1, min($this->timeoutSeconds, $this->connectTimeoutSeconds)),
            CURLOPT_HTTPHEADER => $httpHeaders,
        ]);

        if ($encodedBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encodedBody);
        }

        $raw = curl_exec($ch);
        $durationMs = (int) round((hrtime(true) - $startedNs) / 1_000_000);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($raw === false || $status === 0) {
            throw KsefIntegrationException::transportError(
                $curlErr !== '' ? $curlErr : 'KSeF HTTPS transport connection failed.'
            );
        }

        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];

        return [
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : [],
            'duration_ms' => max(0, $durationMs),
        ];
    }
}
