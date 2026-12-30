<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XsdValidatorService;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use App\Shared\Domain\Validation\KsefNumberValidator;
use PDO;

/**
 * Deterministic in-process KSeF API v2.0 (`v2.11.0`) local simulator for `ksef_environment = 'mock'`.
 *
 * Executes full RSA-OAEP / AES-256-CBC session cryptography, FA(3) 1-0E XSD validation, realistic KSeF number
 * assignment, UPO v4.3 generation, and metadata/hash queries without initiating any external network traffic.
 */
final class LocalMockKsefTransport implements KsefTransportInterface
{
    private string $privateKeyPem;
    private string $publicKeyPem;

    /**
     * @var array<string, array{
     *     aes_key: string,
     *     iv: string,
     *     closed: bool,
     *     invoices: array<string, array<string, string>>
     * }>
     */
    private array $sessions = [];

    /** @var list<array<string, mixed>> */
    private array $storedInvoices = [];

    private int $sequence = 1;
    private string $crmPrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly KsefCryptographyService $crypto = new KsefCryptographyService(),
        private readonly Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
        private readonly Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        ?string $crmPrefix = null,
    ) {
        $pair = $this->crypto->generateEphemeralKeyPair(OPENSSL_KEYTYPE_RSA);
        $this->privateKeyPem = $pair['private_key_pem'];
        $this->publicKeyPem = $pair['public_key_pem'];
        $this->crmPrefix = $crmPrefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->crmPrefix, '_'));
    }

    /**
     * Registers a simulated inbound or offline-uploaded FA(3) invoice in the local mock store.
     */
    public function registerMockInvoice(
        string $ksefNumber,
        string $sellerNip,
        string $sellerName,
        string $fa3Xml,
        string $subjectType = 'Subject2',
    ): void {
        $this->storedInvoices[] = [
            'ksef_number' => $ksefNumber,
            'seller_nip' => (string) preg_replace('/\D/', '', $sellerNip),
            'seller_name' => $sellerName,
            'subject_type' => $subjectType,
            'sha256_hex' => hash('sha256', $fa3Xml),
            'fa3_xml' => $fa3Xml,
        ];
    }

    /** {@inheritdoc} */
    public function sendJson(
        string $baseUrl,
        string $method,
        string $endpointPath,
        array $headers = [],
        ?array $jsonBody = null,
    ): array {
        unset($baseUrl, $headers);
        $verb = strtoupper($method);
        $path = '/' . ltrim($endpointPath, '/');
        $body = $jsonBody ?? [];

        return $this->dispatchStaticRoute($verb, $path, $body)
            ?? $this->dispatchDynamicSessionRoute($verb, $path, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}|null
     */
    private function dispatchStaticRoute(string $verb, string $path, array $body): ?array
    {
        return match ($verb . ' ' . $path) {
            'GET /v2/security/public-key-certificates' => $this->respond(200, [
                'certificates' => [[
                    'usage' => ['KsefTokenEncryption', 'SymmetricKeyEncryption'],
                    'publicKeyPem' => $this->publicKeyPem,
                ]],
            ]),
            'POST /v2/auth/challenge' => $this->respond(200, [
                'challenge' => gmdate('Ymd') . '-MOCK-' . strtoupper(bin2hex(random_bytes(4))),
                'timestampMs' => (int) round(microtime(true) * 1000),
            ]),
            'POST /v2/auth/ksef-token' => $this->handleTokenAuth($body),
            'POST /v2/auth/xades-signature' => $this->respond(202, [
                'referenceNumber' => 'MOCK-XADES-' . ($this->sequence++),
                'authenticationToken' => ['token' => 'mock-op-token-' . bin2hex(random_bytes(4))],
            ]),
            'POST /v2/auth/token/redeem' => $this->respond(200, [
                'accessToken' => ['token' => 'mock-jwt-access-' . bin2hex(random_bytes(4))],
                'refreshToken' => ['token' => 'mock-jwt-refresh-' . bin2hex(random_bytes(4))],
            ]),
            'POST /v2/sessions/online', 'POST /v2/sessions/batch' => $this->handleSessionOpen($body),
            'POST /v2/invoices/query/metadata' => $this->handleQueryMetadata($body),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function dispatchDynamicSessionRoute(string $verb, string $path, array $body): array
    {
        $m = [];

        return match (true) {
            $verb === 'POST' && preg_match('#^/v2/sessions/online/([^/]+)/invoices$#', $path, $m) === 1
                => $this->handleOnlineInvoiceUpload(rawurldecode($m[1]), $body),
            $verb === 'POST' && preg_match('#^/v2/sessions/(?:online|batch)/([^/]+)/close$#', $path, $m) === 1
                => $this->handleSessionClose(rawurldecode($m[1])),
            $verb === 'GET' && preg_match('#^/v2/sessions/([^/]+)/upo/([^/]+)$#', $path, $m) === 1
                => $this->buildUpoResponse(rawurldecode($m[1]), rawurldecode($m[2])),
            $verb === 'GET' && preg_match('#^/v2/invoices/ksef/([^/]+)$#', $path, $m) === 1
                => $this->handleGetInvoiceByKsefNumber(rawurldecode($m[1])),
            default => $this->respond(404, ['title' => 'Unknown KSeF v2 mock endpoint: ' . $path]),
        };
    }

    /** @return array{status: int, body: array<string, mixed>, duration_ms: int} */
    private function handleGetInvoiceByKsefNumber(string $ksefNumber): array
    {
        $needle = strtoupper(trim($ksefNumber));
        foreach ($this->storedInvoices as $item) {
            $storedNo = strtoupper(trim((string) ($item['ksef_number'] ?? $item['ksefNumber'] ?? '')));
            if ($storedNo !== '' && $storedNo === $needle) {
                return $this->respond(200, [
                    'ksefNumber' => (string) ($item['ksef_number'] ?? $ksefNumber),
                    'fa3_xml' => (string) ($item['fa3_xml'] ?? ''),
                    'invoiceXml' => (string) ($item['fa3_xml'] ?? ''),
                ]);
            }
        }

        return $this->respond(404, ['title' => 'Mock KSeF invoice not found: ' . $ksefNumber]);
    }

    /** @return array{status: int, body: array<string, mixed>, duration_ms: int} */
    private function buildUpoResponse(string $sessionRef, string $upoRef): array
    {
        $sRef = htmlspecialchars($sessionRef, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $uRef = htmlspecialchars($upoRef, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return $this->respond(200, [
            'upoReferenceNumber' => $upoRef,
            'upoXml' => sprintf(
                '<?xml version="1.0" encoding="UTF-8"?><UPO version="v4-3" environment="MOCK" '
                . 'session="%s" reference="%s" timestamp="%s"/>',
                $sRef,
                $uRef,
                gmdate('Y-m-d\TH:i:s\Z')
            ),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function handleTokenAuth(array $body): array
    {
        $encB64 = (string) ($body['encryptedToken'] ?? '');
        $decrypted = $this->crypto->decryptRsaOaepSha256((string) base64_decode($encB64, true), $this->privateKeyPem);
        if (!str_contains($decrypted, '|')) {
            return $this->respond(401, ['title' => 'Invalid RSA-OAEP token|timestampMs envelope.']);
        }

        return $this->respond(202, [
            'referenceNumber' => 'MOCK-AUTH-' . ($this->sequence++),
            'authenticationToken' => ['token' => 'mock-op-token-' . bin2hex(random_bytes(4))],
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function handleSessionOpen(array $body): array
    {
        $encInfo = is_array($body['encryption'] ?? null) ? $body['encryption'] : [];
        $encKey = (string) base64_decode((string) ($encInfo['encryptedSymmetricKey'] ?? ''), true);
        $iv = (string) base64_decode((string) ($encInfo['initializationVector'] ?? ''), true);
        $aesKey = $this->crypto->decryptRsaOaepSha256($encKey, $this->privateKeyPem);

        $sessionRef = gmdate('Ymd') . '-MOCK-SO-' . str_pad((string) ($this->sequence++), 6, '0', STR_PAD_LEFT);
        $this->sessions[$sessionRef] = ['aes_key' => $aesKey, 'iv' => $iv, 'closed' => false, 'invoices' => []];

        return $this->respond(201, ['referenceNumber' => $sessionRef]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function handleOnlineInvoiceUpload(string $sessionRef, array $body): array
    {
        if (!isset($this->sessions[$sessionRef])) {
            return $this->respond(404, ['title' => 'Mock session not found.']);
        }
        $session = $this->sessions[$sessionRef];
        $ciphertext = (string) base64_decode((string) ($body['encryptedInvoiceContent'] ?? ''), true);
        $xml = $this->crypto->decryptAes256Cbc($ciphertext, $session['aes_key'], $session['iv']);

        $xsdErrors = $this->xsdValidator->validateXml($xml);
        if ($xsdErrors !== []) {
            return $this->respond(422, [
                'exception' => [
                    'exceptionDetailList' => [[
                        'exceptionCode' => '21405',
                        'exceptionDescription' => implode('; ', $xsdErrors),
                    ]],
                ],
            ]);
        }

        $parsed = $this->xmlParser->parse($xml);
        $sellerNip = (string) preg_replace('/\D/', '', (string) ($parsed['seller']['nip'] ?? '0000000000'));
        if (strlen($sellerNip) !== 10) {
            $sellerNip = str_pad(substr($sellerNip, 0, 10), 10, '0');
        }
        $seq = $this->sequence++;
        $invRef = gmdate('Ymd') . '-MOCK-EE-' . str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
        $techHex = strtoupper(bin2hex(random_bytes(6)));
        $ksefNo = KsefNumberValidator::generate($sellerNip, gmdate('Ymd'), $techHex);

        $this->sessions[$sessionRef]['invoices'][$invRef] = ['ksefNumber' => $ksefNo];
        $this->registerMockInvoice(
            $ksefNo,
            $sellerNip,
            (string) ($parsed['seller']['name'] ?? 'Mock Seller'),
            $xml,
            'Subject1'
        );

        return $this->respond(202, ['referenceNumber' => $invRef, 'ksefNumber' => $ksefNo]);
    }

    /** @return array{status: int, body: array<string, mixed>, duration_ms: int} */
    private function handleSessionClose(string $sessionRef): array
    {
        if (!isset($this->sessions[$sessionRef])) {
            return $this->respond(404, ['title' => 'Mock session not found.']);
        }
        $this->sessions[$sessionRef]['closed'] = true;

        return $this->respond(200, [
            'sessionReferenceNumber' => $sessionRef,
            'upoReferenceNumber' => 'UPO-' . $sessionRef,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function handleQueryMetadata(array $body): array
    {
        $subjectType = (string) ($body['subjectType'] ?? 'Subject2');
        $filterShaHex = strtolower(trim((string) ($body['sha256Hex'] ?? '')));
        $filterNip = (string) preg_replace('/\D/', '', (string) ($body['sellerNip'] ?? ''));

        $matches = [];
        foreach ($this->storedInvoices as $item) {
            if ($filterShaHex !== '' && strtolower((string) $item['sha256_hex']) !== $filterShaHex) {
                continue;
            }
            if ($filterNip !== '' && (string) $item['seller_nip'] !== $filterNip) {
                continue;
            }
            if ($filterShaHex === '' && (string) ($item['subject_type'] ?? '') !== $subjectType) {
                continue;
            }
            $matches[] = $item;
        }

        if ($matches === [] && $filterShaHex !== '' && $this->pdo !== null) {
            $dbHit = $this->lookupLocalFrozenSalesXmlByHash($filterShaHex);
            if ($dbHit !== null) {
                $matches[] = $dbHit;
            }
        }

        return $this->respond(200, ['invoices' => $matches, 'hasMore' => false]);
    }

    /** @return array<string, mixed>|null */
    private function lookupLocalFrozenSalesXmlByHash(string $shaHex): ?array
    {
        $invTable = $this->crmPrefix . 'mod_invoices_records';
        $docTable = $this->crmPrefix . 'mod_invoice_ksef_documents';
        if (
            $this->pdo === null
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable) === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $docTable) === []
        ) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `i`.`ksef_number`, `i`.`seller_snapshot_json`, `d`.`fa3_xml`, `d`.`xml_sha256_hex` "
            . "FROM `{$docTable}` `d` INNER JOIN `{$invTable}` `i` ON `i`.`id` = `d`.`invoice_id` "
            . 'WHERE LOWER(`d`.`xml_sha256_hex`) = :sha AND `i`.`special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':sha' => $shaHex]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || empty($row['fa3_xml'])) {
            return null;
        }
        $seller = json_decode((string) ($row['seller_snapshot_json'] ?? '{}'), true);

        return [
            'ksef_number' => (string) ($row['ksef_number'] ?? ''),
            'seller_nip' => is_array($seller) ? (string) ($seller['nip'] ?? '') : '',
            'seller_name' => is_array($seller) ? (string) ($seller['name'] ?? '') : '',
            'sha256_hex' => (string) $row['xml_sha256_hex'],
            'fa3_xml' => (string) $row['fa3_xml'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    private function respond(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body, 'duration_ms' => 2];
    }
}
