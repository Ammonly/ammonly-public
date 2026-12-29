<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefLogRedactor;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefEnvironmentSafetyGuard;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service\KsefPurchaseInvoiceImporter;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service\KsefV2SessionClient;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport\KsefTransportInterface;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlAccountingDocumentLookupRepository;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use DateTimeImmutable;
use PDO;

/**
 * Verifies KSeF 2.0 QR codes (`KOD I` verification/offline URL and optional `KOD II` certificate signature URL),
 * matches local CRM `#70`/`#72` documents, imports verified XML from KSeF v2, or registers offline QR stubs.
 */
final readonly class KsefQrInvoiceLookupService
{
    private const string BEARER_PREFIX = 'Bearer ';

    private SqlAccountingDocumentLookupRepository $lookupRepo;
    private KsefPurchaseInvoiceImporter $importer;

    public function __construct(
        PDO|SqlAccountingDocumentLookupRepository $lookupRepoOrPdo,
        private KsefTransportInterface $transport,
        private ?KsefSyncProgressLogger $progressLogger = null,
        private ?PermissionGuard $permissionGuard = null,
        private KsefEnvironmentSafetyGuard $safetyGuard = new KsefEnvironmentSafetyGuard(),
        private KsefCryptographyService $crypto = new KsefCryptographyService(),
        ?KsefPurchaseInvoiceImporter $importer = null,
        ?string $prefix = null,
    ) {
        $this->lookupRepo = $lookupRepoOrPdo instanceof SqlAccountingDocumentLookupRepository
            ? $lookupRepoOrPdo
            : new SqlAccountingDocumentLookupRepository($lookupRepoOrPdo, $prefix);
        $this->importer = $importer
            ?? new KsefPurchaseInvoiceImporter($this->lookupRepo->pdo(), crmPrefix: $this->lookupRepo->prefix());
    }

    /**
     * @param array<string, mixed>|null $integrationRecord
     * @return array<string, mixed>
     */
    public function verifyAndResolve(
        string $qrCodeIUrl,
        PermissionContext $context,
        ?string $qrCodeIIUrl = null,
        ?array $integrationRecord = null,
        bool $registerOfflineStub = true,
        string $buyerNip = '',
    ): array {
        $this->assertQrPermissions($context);
        $parsedQr1 = $this->parseQrCodeI($qrCodeIUrl);
        $parsedQr2 = ($qrCodeIIUrl !== null && trim($qrCodeIIUrl) !== '')
            ? $this->parseAndMatchQrCodeII($qrCodeIIUrl, $parsedQr1)
            : null;
        $baseMeta = [
            'seller_nip' => $parsedQr1['seller_nip'],
            'issue_date' => $parsedQr1['issue_date_iso'],
            'sha256_hex' => $parsedQr1['sha256_hex'],
            'has_certificate_qr2' => $parsedQr2 !== null,
        ];

        $localHit = $this->findLocalInvoiceByDigest($parsedQr1['sha256_hex'], $parsedQr1['sha256_base64url'], $context);
        if ($localHit !== null) {
            return array_merge($localHit, $baseMeta, ['status' => 'matched_local']);
        }

        $remoteHit = $this->queryKsefAndImportIfAvailable($parsedQr1, $integrationRecord, $buyerNip, $context);
        if ($remoteHit !== null) {
            return array_merge($remoteHit, $baseMeta);
        }

        $outcome = ['status' => 'not_found_yet'];
        if ($registerOfflineStub && $this->canCreateCostInvoice($context)) {
            $stubId = $this->createOfflineCostInvoiceStub($parsedQr1, $parsedQr2, $qrCodeIUrl, $context);
            $outcome = [
                'status' => 'offline_stub_registered', 'matched_module' => 'cost_invoices',
                'record_id' => $stubId, 'qr_verification_status' => 'awaiting_seller_offline_upload',
            ];
        }

        return array_merge($baseMeta, $outcome);
    }

    /** @return array{seller_nip: string, issue_date_iso: string, sha256_base64url: string, sha256_hex: string} */
    public function parseQrCodeI(string $rawUrl): array
    {
        $pattern = '~/invoice/(\d{10})/(\d{2}-\d{2}-\d{4})/([A-Za-z0-9_-]{42,45})(?:[/?#]|$)~';
        if (preg_match($pattern, trim($rawUrl), $m) !== 1) {
            throw InvoiceDomainException::validationFailed(['invalid_ksef_qr1: QR Code I URL format is invalid.']);
        }
        if (!TaxIdentifierValidator::isValidPolishNip($m[1])) {
            throw InvoiceDomainException::validationFailed(['invalid_ksef_qr1_nip: Seller NIP checksum failed.']);
        }
        $dt = DateTimeImmutable::createFromFormat('!d-m-Y', $m[2]);
        if ($dt === false || $dt->format('d-m-Y') !== $m[2]) {
            throw InvoiceDomainException::validationFailed(['invalid_ksef_qr1_date: Invalid DD-MM-YYYY date.']);
        }
        $rawHash = $this->crypto->base64UrlDecode($m[3]);
        if (strlen($rawHash) !== 32) {
            throw InvoiceDomainException::validationFailed(['invalid_ksef_qr1_hash: Digest must be 32 bytes.']);
        }

        return [
            'seller_nip' => $m[1], 'issue_date_iso' => $dt->format('Y-m-d'),
            'sha256_base64url' => $m[3], 'sha256_hex' => bin2hex($rawHash),
        ];
    }

    /**
     * @param array<string, string> $qr1
     * @return array{context_type: string, context_value: string, cert_serial: string, signature_b64url: string}
     */
    private function parseAndMatchQrCodeII(string $rawUrl, array $qr1): array
    {
        $pattern = '~/certificate/(Nip|InternalId|NipVatUe)/([A-Za-z0-9-]{2,32})/(\d{10})/'
            . '([A-Fa-f0-9]{2,64})/([A-Za-z0-9_-]{42,45})/([A-Za-z0-9_-]{16,1024})(?:[/?#]|$)~';
        if (preg_match($pattern, trim($rawUrl), $m) !== 1) {
            throw InvoiceDomainException::validationFailed(['invalid_ksef_qr2: QR Code II format is invalid.']);
        }
        if ($m[3] !== $qr1['seller_nip'] || $m[5] !== $qr1['sha256_base64url']) {
            throw InvoiceDomainException::validationFailed(['ksef_qr2_mismatch: QR II does not match QR I.']);
        }

        return [
            'context_type' => $m[1], 'context_value' => $m[2],
            'cert_serial' => strtoupper($m[4]), 'signature_b64url' => $m[6],
        ];
    }

    private function assertQrPermissions(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('cost_invoices');
        }
        $allowed = $this->permissionGuard->canAction($context, 'ksef_qr_scan', 'cost_invoices')
            || $this->permissionGuard->canAction($context, 'ksef_qr_scan', 'invoices')
            || $this->permissionGuard->canAction($context, 'ksef_sync', 'cost_invoices')
            || $this->permissionGuard->canAction($context, 'ksef_sync', 'invoices');
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired('cost_invoices');
        }
    }

    private function canCreateCostInvoice(PermissionContext $context): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canAction($context, 'ksef_qr_scan', 'cost_invoices')
                || $this->permissionGuard->canAction($context, 'create', 'cost_invoices'));
    }

    /** @return array<string, mixed>|null */
    private function findLocalInvoiceByDigest(string $shaHex, string $shaB64Url, PermissionContext $context): ?array
    {
        $salesRow = $this->lookupRepo->findSalesInvoiceBySha256Hex($shaHex);
        if ($salesRow !== null && $this->isReadableRecord($salesRow, 'invoices', $context)) {
            return [
                'matched_module' => 'invoices', 'record_id' => (int) $salesRow['id'],
                'invoice_number' => (string) ($salesRow['invoice_number'] ?? ''),
                'ksef_number' => $salesRow['ksef_number'] ?? null,
                'grand_total' => (string) ($salesRow['grand_total'] ?? '0.00'),
                'currency' => (string) ($salesRow['currency'] ?? ''),
            ];
        }

        $costRow = $this->lookupRepo->findCostInvoiceByDigest($shaHex, $shaB64Url);
        if ($costRow === null || !$this->isReadableRecord($costRow, 'cost_invoices', $context)) {
            return null;
        }

        return [
            'matched_module' => 'cost_invoices', 'record_id' => (int) $costRow['id'],
            'invoice_number' => (string) ($costRow['invoice_number'] ?? ''),
            'ksef_number' => $costRow['ksef_number'] ?? null,
            'grand_total' => (string) ($costRow['grand_total'] ?? '0.00'),
            'currency' => (string) ($costRow['currency'] ?? ''),
            'qr_verification_status' => $costRow['qr_verification_status'] ?? 'verified_matched',
        ];
    }

    /** @param array<string, mixed> $row */
    private function isReadableRecord(array $row, string $module, PermissionContext $context): bool
    {
        try {
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $row, $module, $context, $this->permissionGuard, 'read'
            );

            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * @param array<string, string>     $qr1
     * @param array<string, mixed>|null $integration
     * @return array<string, mixed>|null
     */
    private function queryKsefAndImportIfAvailable(
        array $qr1,
        ?array $integration,
        string $buyerNip,
        PermissionContext $context,
    ): ?array {
        $sessionTarget = $this->resolveQrKsefSessionTarget($integration, $context);
        if ($sessionTarget === null) {
            return null;
        }
        [$env, $baseUrl, $token] = $sessionTarget;
        $resolvedTier = (new \App\Core\Tier\Application\Service\TierPrefixResolver(
            pdo: $this->lookupRepo->pdo()
        ))->resolveTier();
        $logger = $this->progressLogger
            ?? new KsefSyncProgressLogger($this->lookupRepo->pdo(), activeTier: $resolvedTier);
        $logId = $logger->startOperation('ksef-qr-' . bin2hex(random_bytes(4)), 'qr_verification', $env, 1, [
            'invoice_module' => 'cost_invoices', 'seller_nip' => $qr1['seller_nip'],
        ]);
        $importedResult = null;
        try {
            $client = new KsefV2SessionClient($this->transport, $logger, $this->crypto, new KsefLogRedactor());
            [$accessToken] = $client->authenticateKsefToken(
                $baseUrl, $buyerNip !== '' ? $buyerNip : $qr1['seller_nip'], $token, $logId
            );
            $res = $this->transport->sendJson(
                $baseUrl, 'POST', '/v2/invoices/query/metadata',
                ['Authorization' => self::BEARER_PREFIX . $accessToken],
                ['subjectType' => 'Subject2', 'sellerNip' => $qr1['seller_nip'], 'sha256Hex' => $qr1['sha256_hex']]
            );
            $client->assertHttpSuccess($res, '/v2/invoices/query/metadata');
            $importedResult = $this->importMatchingRemoteCandidate(
                is_array($res['body']['invoices'] ?? null) ? $res['body']['invoices'] : [],
                $qr1['sha256_hex'],
                $logger,
                $logId
            );
        } catch (\Exception $e) {
            $logger->markFailed($logId, 'qr_lookup', $e->getMessage());
        }

        return $importedResult;
    }

    /**
     * @param array<string, mixed>|null $integration
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function resolveQrKsefSessionTarget(?array $integration, PermissionContext $context): ?array
    {
        if ($integration === null || !$this->canCreateCostInvoice($context)) {
            return null;
        }
        try {
            $params = $this->safetyGuard->assertIntegrationReadyAndSafe($integration);
        } catch (KsefIntegrationException $e) {
            error_log('[KsefQrInvoiceLookupService] Remote lookup skipped: ' . $e->getMessage());

            return null;
        }
        $env = (string) ($params['environment'] ?? 'mock');
        $token = trim((string) ($integration['api_key'] ?? ''));
        if ($token === '' && $env === 'mock') {
            $token = 'mock-local-simulator-token';
        }

        return $token !== '' ? [$env, (string) $params['api_url'], $token] : null;
    }

    /**
     * @param list<mixed> $candidates
     * @return array<string, mixed>|null
     */
    private function importMatchingRemoteCandidate(
        array $candidates,
        string $expectedShaHex,
        KsefSyncProgressLogger $logger,
        int $logId,
    ): ?array {
        foreach ($candidates as $candidate) {
            if (
                !is_array($candidate)
                || empty($candidate['fa3_xml'])
                || !hash_equals(strtolower($expectedShaHex), hash('sha256', (string) $candidate['fa3_xml']))
            ) {
                continue;
            }
            $imp = $this->importer->importAndResolveId($candidate);
            $logger->markCompleted($logId, 1, 1, 0, ['ksef_number' => $candidate['ksef_number'] ?? null]);

            return [
                'status' => 'imported_from_ksef', 'matched_module' => 'cost_invoices',
                'record_id' => $imp['cost_invoice_id'], 'ksef_number' => $candidate['ksef_number'] ?? null,
                'qr_verification_status' => 'verified_matched',
            ];
        }
        $logger->markCompleted($logId, 1, 0, 0);

        return null;
    }

    /**
     * @param array<string, string>      $qr1
     * @param array<string, string>|null $qr2
     */
    private function createOfflineCostInvoiceStub(
        array $qr1,
        ?array $qr2,
        string $qrCodeIUrl,
        PermissionContext $context,
    ): int {
        $actor = max(1, $context->actorUserId);

        $defaultCurr = \App\Core\Settings\Application\Service\DefaultCurrencyResolver::resolve(
            $this->lookupRepo->pdo()
        );

        return $this->lookupRepo->insertOfflineCostInvoiceStub([
            'internal_number' => 'CINV-QR/' . date('Y') . '/' . strtoupper(bin2hex(random_bytes(3))),
            'invoice_number' => 'OFFLINE-QR-' . substr($qr1['sha256_hex'], 0, 8),
            'invoice_kind' => 'VAT', 'invoice_status' => 'draft',
            'seller_nip' => $qr1['seller_nip'], 'seller_name' => 'NIP ' . $qr1['seller_nip'],
            'issue_date' => $qr1['issue_date_iso'],
            'received_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'currency' => $defaultCurr, 'exchange_rate' => '1.000000', 'grand_total' => '0.00',
            'xml_sha256_hex' => $qr1['sha256_hex'], 'expected_xml_sha256' => $qr1['sha256_base64url'],
            'ksef_qr_url' => mb_substr(trim($qrCodeIUrl), 0, 1024, 'UTF-8'),
            'ksef_offline_cert_serial' => $qr2['cert_serial'] ?? null,
            'qr_verification_status' => 'awaiting_seller_offline_upload',
            'created_by' => $actor, 'owner' => $actor,
        ]);
    }
}
