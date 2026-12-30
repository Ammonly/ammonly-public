<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefLogRedactor;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport\KsefTransportInterface;

/**
 * Low-level KSeF API v2.0 session transport client (token auth, online session open/upload/close, UPO download).
 */
final readonly class KsefV2SessionClient
{
    private const string BEARER_PREFIX = 'Bearer ';
    private const string PATH_TOKEN_REDEEM = '/v2/auth/token/redeem';
    private const string PATH_ONLINE_SESSION = '/v2/sessions/online';

    public function __construct(
        private KsefTransportInterface $transport,
        private KsefSyncProgressLogger $progressLogger,
        private KsefCryptographyService $crypto,
        private KsefLogRedactor $redactor,
    ) {
    }

    /** @return array{0: string, 1: string} */
    public function authenticateKsefToken(string $baseUrl, string $nip, string $apiToken, int $logId): array
    {
        $certRes = $this->transport->sendJson($baseUrl, 'GET', '/v2/security/public-key-certificates');
        $this->assertHttpSuccess($certRes, '/v2/security/public-key-certificates');
        $certs = is_array($certRes['body']['certificates'] ?? null) ? $certRes['body']['certificates'] : [];
        $tokenPublicKeyPem = $this->selectCertificatePemByUsage($certs, 'KsefTokenEncryption');
        $symmetricPublicKeyPem = $this->selectCertificatePemByUsage($certs, 'SymmetricKeyEncryption');

        $chalRes = $this->transport->sendJson($baseUrl, 'POST', '/v2/auth/challenge');
        $this->assertHttpSuccess($chalRes, '/v2/auth/challenge');
        $timestampMs = (int) ($chalRes['body']['timestampMs'] ?? (time() * 1000));
        $challenge = (string) ($chalRes['body']['challenge'] ?? '');

        $encryptedToken = base64_encode(
            $this->crypto->encryptRsaOaepSha256($apiToken . '|' . $timestampMs, $tokenPublicKeyPem)
        );
        $tokRes = $this->transport->sendJson($baseUrl, 'POST', '/v2/auth/ksef-token', [], [
            'challenge' => $challenge,
            'contextIdentifier' => ['type' => 'Nip', 'value' => $nip],
            'encryptedToken' => $encryptedToken,
        ]);
        $this->assertHttpSuccess($tokRes, '/v2/auth/ksef-token');
        $opToken = (string) ($tokRes['body']['authenticationToken']['token'] ?? '');

        $redeemRes = $this->transport->sendJson(
            $baseUrl, 'POST', self::PATH_TOKEN_REDEEM, ['Authorization' => self::BEARER_PREFIX . $opToken], []
        );
        $this->assertHttpSuccess($redeemRes, self::PATH_TOKEN_REDEEM);
        $accessToken = (string) ($redeemRes['body']['accessToken']['token'] ?? '');

        $this->progressLogger->updateProgress($logId, 'token_redeem', 35, [
            'http_method' => 'POST', 'endpoint_path' => self::PATH_TOKEN_REDEEM,
            'http_status' => $redeemRes['status'], 'duration_ms' => $redeemRes['duration_ms'],
            'metadata' => $redeemRes['body'],
        ]);

        return [$accessToken, $symmetricPublicKeyPem];
    }

    /**
     * Queries inbound purchase metadata across the requested KSeF subject roles and hydrates XML when omitted.
     *
     * @param list<string> $subjectTypes
     * @return list<array<string, mixed>>
     */
    public function queryInboundInvoicesForRoles(string $baseUrl, string $accessToken, array $subjectTypes): array
    {
        $roles = array_values(array_intersect($subjectTypes, ['Subject2', 'Subject3', 'SubjectAuthorized']));
        if ($roles === []) {
            $roles = ['Subject2'];
        }
        $items = [];
        foreach ($roles as $role) {
            $queryRes = $this->transport->sendJson(
                $baseUrl,
                'POST',
                '/v2/invoices/query/metadata',
                ['Authorization' => self::BEARER_PREFIX . $accessToken],
                ['subjectType' => $role]
            );
            $this->assertHttpSuccess($queryRes, '/v2/invoices/query/metadata');
            foreach (is_array($queryRes['body']['invoices'] ?? null) ? $queryRes['body']['invoices'] : [] as $row) {
                if (is_array($row)) {
                    $items[] = $this->hydrateInboundMetadataRow($row, $role, $baseUrl, $accessToken);
                }
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateInboundMetadataRow(
        array $row,
        string $role,
        string $baseUrl,
        string $accessToken,
    ): array {
        $ksefNo = trim((string) ($row['ksef_number'] ?? $row['ksefNumber'] ?? ''));
        if ($ksefNo !== '' && empty($row['ksef_number'])) {
            $row['ksef_number'] = $ksefNo;
        }
        if (empty($row['fa3_xml']) && $ksefNo !== '') {
            $row['fa3_xml'] = $this->fetchInvoiceXmlByKsefNumber($baseUrl, $accessToken, $ksefNo);
        }
        $row['subject_type'] = $row['subject_type'] ?? $role;

        return $row;
    }

    /**
     * Downloads a single structured invoice XML by its 35-character KSeF number (`GET /v2/invoices/ksef/{ksefNumber}`).
     */
    public function fetchInvoiceXmlByKsefNumber(string $baseUrl, string $accessToken, string $ksefNumber): string
    {
        $safeKsefNo = $this->encodeSafeRef($ksefNumber, 'ksef_number');
        $path = "/v2/invoices/ksef/{$safeKsefNo}";
        $res = $this->transport->sendJson(
            $baseUrl,
            'GET',
            $path,
            ['Authorization' => self::BEARER_PREFIX . $accessToken]
        );
        $this->assertHttpSuccess($res, $path);
        $body = $res['body'];

        return trim((string) ($body['fa3_xml'] ?? $body['invoiceXml'] ?? $body['xml'] ?? ''));
    }

    /** @param list<mixed> $certificates */
    private function selectCertificatePemByUsage(array $certificates, string $requiredUsage): string
    {
        $fallbackPem = '';
        foreach ($certificates as $cert) {
            if (!is_array($cert)) {
                continue;
            }
            $pem = trim((string) ($cert['publicKeyPem'] ?? $cert['certificate'] ?? ''));
            if ($pem === '') {
                continue;
            }
            if ($fallbackPem === '') {
                $fallbackPem = $pem;
            }
            $usages = is_array($cert['usage'] ?? null) ? $cert['usage'] : [];
            if (in_array($requiredUsage, $usages, true)) {
                return $pem;
            }
        }

        return $fallbackPem;
    }

    /** @param array{aes_key: string, iv: string} $sessionMaterial */
    public function openOnlineSession(
        string $baseUrl,
        string $accessToken,
        string $publicKeyPem,
        array $sessionMaterial,
        int $logId,
    ): string {
        $encryptedKey = base64_encode(
            $this->crypto->encryptRsaOaepSha256($sessionMaterial['aes_key'], $publicKeyPem)
        );
        $openRes = $this->transport->sendJson(
            $baseUrl,
            'POST',
            self::PATH_ONLINE_SESSION,
            ['Authorization' => self::BEARER_PREFIX . $accessToken],
            [
                'formCode' => ['systemCode' => 'FA (3)', 'schemaVersion' => '1-0E', 'value' => 'FA'],
                'encryption' => [
                    'encryptedSymmetricKey' => $encryptedKey,
                    'initializationVector' => base64_encode($sessionMaterial['iv']),
                ],
            ]
        );
        $this->assertHttpSuccess($openRes, self::PATH_ONLINE_SESSION);
        $sessionRef = (string) ($openRes['body']['referenceNumber'] ?? '');

        $this->progressLogger->updateProgress($logId, 'session_open', 55, [
            'ksef_session_ref' => $sessionRef, 'http_method' => 'POST',
            'endpoint_path' => self::PATH_ONLINE_SESSION, 'http_status' => $openRes['status'],
            'duration_ms' => $openRes['duration_ms'],
        ]);

        return $sessionRef;
    }

    /**
     * @param array{aes_key: string, iv: string} $sessionMaterial
     * @return array{0: string, 1: string}
     */
    public function uploadEncryptedInvoice(
        string $baseUrl,
        string $accessToken,
        string $sessionRef,
        string $xml,
        array $sessionMaterial,
        int $logId,
    ): array {
        $envelope = $this->crypto->encryptInvoiceXmlAes256Cbc(
            $xml,
            $sessionMaterial['aes_key'],
            $sessionMaterial['iv']
        );
        unset($envelope['ciphertext_raw']);

        $safeSessionRef = $this->encodeSafeRef($sessionRef, 'session');
        $path = self::PATH_ONLINE_SESSION . "/{$safeSessionRef}/invoices";
        $uploadRes = $this->transport->sendJson(
            $baseUrl, 'POST', $path, ['Authorization' => self::BEARER_PREFIX . $accessToken], $envelope
        );
        $this->assertHttpSuccess($uploadRes, $path);

        $invRef = (string) ($uploadRes['body']['referenceNumber'] ?? '');
        $ksefNo = (string) ($uploadRes['body']['ksefNumber'] ?? '');

        $this->progressLogger->updateProgress($logId, 'invoice_encrypt_upload', 80, [
            'ksef_session_ref' => $sessionRef, 'ksef_invoice_ref' => $invRef, 'ksef_number' => $ksefNo,
            'http_method' => 'POST', 'endpoint_path' => $path,
            'http_status' => $uploadRes['status'], 'duration_ms' => $uploadRes['duration_ms'],
        ]);

        return [$invRef, $ksefNo];
    }

    /** @return array{0: string, 1: string} */
    public function closeSessionAndFetchUpo(
        string $baseUrl,
        string $accessToken,
        string $sessionRef,
        int $logId,
    ): array {
        $safeSessionRef = $this->encodeSafeRef($sessionRef, 'session');
        $closePath = self::PATH_ONLINE_SESSION . "/{$safeSessionRef}/close";
        $closeRes = $this->transport->sendJson(
            $baseUrl, 'POST', $closePath, ['Authorization' => self::BEARER_PREFIX . $accessToken], []
        );
        $this->assertHttpSuccess($closeRes, $closePath);
        $upoRef = (string) ($closeRes['body']['upoReferenceNumber'] ?? '');

        $upoXml = '';
        if ($upoRef !== '') {
            $safeUpoRef = $this->encodeSafeRef($upoRef, 'upo');
            $upoRes = $this->transport->sendJson(
                $baseUrl,
                'GET',
                "/v2/sessions/{$safeSessionRef}/upo/{$safeUpoRef}",
                ['Authorization' => self::BEARER_PREFIX . $accessToken]
            );
            if ($upoRes['status'] >= 200 && $upoRes['status'] < 300) {
                $upoXml = (string) ($upoRes['body']['upoXml'] ?? '');
            }
        }

        $this->progressLogger->updateProgress($logId, 'upo_download', 95, ['upo_reference_number' => $upoRef]);

        return [$upoRef, $upoXml];
    }

    /** @param array{status: int, body: array<string, mixed>, duration_ms: int} $res */
    public function assertHttpSuccess(array $res, string $path): void
    {
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return;
        }
        $problem = $this->redactor->extractProblemDetails($res['body'], $res['status']);
        throw KsefIntegrationException::apiProblem(
            $res['status'],
            sprintf('KSeF v2 %s failed: %s', $path, $problem['message']),
            $problem['code']
        );
    }

    private function encodeSafeRef(string $ref, string $label): string
    {
        $trimmed = trim($ref);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $trimmed) !== 1) {
            throw KsefIntegrationException::apiProblem(502, "Invalid KSeF {$label} reference.", 'KSEF_INVALID_REF');
        }

        return rawurlencode($trimmed);
    }
}
