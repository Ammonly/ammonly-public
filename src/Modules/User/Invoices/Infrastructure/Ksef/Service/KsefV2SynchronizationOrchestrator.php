<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Ksef\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\User\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\User\Invoices\Application\Service\Fa3XsdValidatorService;
use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\User\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\User\Invoices\Infrastructure\Ksef\Logging\KsefLogRedactor;
use App\Modules\User\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\User\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use App\Modules\User\Invoices\Infrastructure\Ksef\Security\KsefEnvironmentSafetyGuard;
use App\Modules\User\Invoices\Infrastructure\Ksef\Transport\KsefTransportInterface;
use DateTimeImmutable;
use PDO;

/**
 * Orchestrates KSeF API v2.0 Outbound Sales (`Subject1`) and Inbound Purchases (`Subject2`)
 * with full 0..100% synchronization progress logs.
 */
final readonly class KsefV2SynchronizationOrchestrator
{
    private const string BEARER_PREFIX = 'Bearer ';

    private KsefPurchaseInvoiceImporter $purchaseImporter;
    private KsefV2SessionClient $sessionClient;

    public function __construct(
        private InvoicePersistenceRepositoryInterface $invoiceRepository,
        private KsefTransportInterface $transport,
        private KsefSyncProgressLogger $progressLogger,
        private KsefEnvironmentSafetyGuard $safetyGuard = new KsefEnvironmentSafetyGuard(),
        private KsefCryptographyService $crypto = new KsefCryptographyService(),
        private Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
        private Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        private KsefLogRedactor $redactor = new KsefLogRedactor(),
        private ?PDO $pdo = null,
    ) {
        $this->purchaseImporter = new KsefPurchaseInvoiceImporter($this->pdo, $this->xmlParser, $this->xsdValidator);
        $this->sessionClient = new KsefV2SessionClient(
            $this->transport,
            $this->progressLogger,
            $this->crypto,
            $this->redactor
        );
    }

    /**
     * Submits an accepted CRM invoice to KSeF 2.0 Online Session, retrieves UPO, and logs 0..100% progress.
     *
     * @param array<string, mixed> $integrationRecord Row from p_mod_integrations_records (driver = ksef_v2)
     * @return array<string, mixed>
     */
    public function submitAcceptedInvoice(
        int $invoiceId,
        array $integrationRecord,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null,
    ): array {
        $traceId = 'ksef-out-' . $invoiceId . '-' . bin2hex(random_bytes(4));
        $invoice = $this->lockAndClaimForSubmission($invoiceId, $context, $permissionGuard);

        $envMode = $this->resolveEnvironmentMode($integrationRecord);
        $logId = $this->progressLogger->startOperation($traceId, 'outbound_sales', $envMode, 1, [
            'invoice_id' => $invoiceId,
            'invoice_number' => $invoice['invoice_number'] ?? null,
        ]);

        $params = $this->assertSafetyForOutbound($invoiceId, $invoice, $integrationRecord, $envMode, $logId);
        $apiToken = $this->requireApiToken($integrationRecord, $logId, $invoiceId);

        $doc = $this->invoiceRepository->findKsefDocument($invoiceId);
        $xml = (string) ($doc['fa3_xml'] ?? '');
        $this->xsdValidator->assertValidXml($xml);
        $this->progressLogger->updateProgress($logId, 'pre_flight_xsd', 15);

        $baseUrl = (string) $params['api_url'];
        $seller = json_decode((string) ($invoice['seller_snapshot_json'] ?? '{}'), true);
        $sellerNip = is_array($seller) ? (string) ($seller['nip'] ?? '') : '';

        try {
            [$accessToken, $publicKeyPem] = $this->sessionClient->authenticateKsefToken(
                $baseUrl,
                $sellerNip,
                $apiToken,
                $logId
            );
            $sessionMaterial = $this->crypto->generateSymmetricSessionMaterial();
            $sessionRef = $this->sessionClient->openOnlineSession(
                $baseUrl,
                $accessToken,
                $publicKeyPem,
                $sessionMaterial,
                $logId
            );
            [$invRef, $ksefNo] = $this->sessionClient->uploadEncryptedInvoice(
                $baseUrl,
                $accessToken,
                $sessionRef,
                $xml,
                $sessionMaterial,
                $logId
            );
            [$upoRef, $upoXml] = $this->sessionClient->closeSessionAndFetchUpo(
                $baseUrl,
                $accessToken,
                $sessionRef,
                $logId
            );
        } catch (KsefIntegrationException $e) {
            $this->invoiceRepository->updateInvoiceFields($invoiceId, ['ksef_sync_status' => 'rejected']);
            $this->progressLogger->markFailed($logId, 'ksef_session', $e->getMessage(), $e->ksefExceptionCode);
            throw $e;
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $this->invoiceRepository->updateInvoiceFields($invoiceId, [
            'ksef_sync_status' => 'accepted',
            'ksef_number' => $ksefNo,
            'ksef_session_ref' => $sessionRef,
            'ksef_invoice_ref' => $invRef,
            'ksef_upo_ref' => $upoRef,
            'ksef_accepted_at' => $now,
        ]);
        if ($upoXml !== '') {
            $this->invoiceRepository->saveUpoDocument($invoiceId, $upoXml, hash('sha256', $upoXml));
        }

        $this->progressLogger->markCompleted($logId, 1, 1, 0, [
            'ksef_session_ref' => $sessionRef,
            'ksef_invoice_ref' => $invRef,
            'ksef_number' => $ksefNo,
            'upo_reference_number' => $upoRef,
        ]);

        return [
            'trace_id' => $traceId,
            'log_id' => $logId,
            'ksef_number' => $ksefNo,
            'ksef_session_ref' => $sessionRef,
            'upo_reference_number' => $upoRef,
            'progress_percent' => 100,
        ];
    }

    /**
     * Synchronizes Subject2 inbound purchase invoices from KSeF 2.0 into `c_mod_cost_invoices_records`.
     *
     * @param array<string, mixed> $integrationRecord
     * @return array{trace_id: string, log_id: int, imported_count: int, skipped_count: int}
     */
    public function syncInboundPurchaseInvoices(
        string $buyerNip,
        array $integrationRecord,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null,
    ): array {
        if (
            $context === null
            || !$context->isAuthenticated()
            || $permissionGuard === null
            || (!$permissionGuard->canAction($context, 'sync_ksef_purchases', 'cost_invoices')
                && !$permissionGuard->canAction($context, 'create', 'cost_invoices'))
        ) {
            throw PermissionDeniedException::superuserRequired('cost_invoices');
        }

        $traceId = 'ksef-in-' . bin2hex(random_bytes(4));
        $envMode = $this->resolveEnvironmentMode($integrationRecord);
        $logId = $this->progressLogger->startOperation($traceId, 'inbound_purchases', $envMode, 1, [
            'invoice_module' => 'cost_invoices',
            'seller_nip' => $buyerNip,
        ]);

        try {
            $params = $this->safetyGuard->assertIntegrationReadyAndSafe($integrationRecord);
            $resolvedEnv = (string) ($params['environment'] ?? $envMode);
            if ($resolvedEnv !== $envMode) {
                $this->progressLogger->updateProgress($logId, 'safety_guard', 5, ['environment_mode' => $resolvedEnv]);
            }
        } catch (KsefIntegrationException $e) {
            $isSafety = $e->ksefExceptionCode === 'KSEF_PRODUCTION_FORBIDDEN';
            $this->progressLogger->markFailed(
                $logId,
                'safety_guard',
                $e->getMessage(),
                $e->ksefExceptionCode,
                $isSafety
            );
            throw $e;
        }

        $baseUrl = (string) $params['api_url'];
        $apiToken = $this->requireApiToken($integrationRecord, $logId);
        [$accessToken] = $this->sessionClient->authenticateKsefToken($baseUrl, $buyerNip, $apiToken, $logId);

        $queryRes = $this->transport->sendJson(
            $baseUrl,
            'POST',
            '/v2/invoices/query/metadata',
            ['Authorization' => self::BEARER_PREFIX . $accessToken],
            ['subjectType' => 'Subject2']
        );
        $this->sessionClient->assertHttpSuccess($queryRes, '/v2/invoices/query/metadata');

        $items = is_array($queryRes['body']['invoices'] ?? null) ? $queryRes['body']['invoices'] : [];
        $total = max(1, count($items));
        $imported = 0;
        $skipped = 0;

        foreach ($items as $index => $entry) {
            if (!is_array($entry) || empty($entry['fa3_xml'])) {
                $skipped++;
                continue;
            }
            if ($this->purchaseImporter->importIfNew($entry)) {
                $imported++;
            } else {
                $skipped++;
            }
            $pct = (int) round((($index + 1) / $total) * 95);
            $this->progressLogger->updateProgress($logId, 'export_package_download', $pct, [
                'processed_items' => $index + 1,
                'accepted_items' => $imported,
            ]);
        }

        $this->progressLogger->markCompleted($logId, count($items), $imported, 0);

        return [
            'trace_id' => $traceId,
            'log_id' => $logId,
            'imported_count' => $imported,
            'skipped_count' => $skipped,
        ];
    }

    /** @return array<string, mixed> */
    private function lockAndClaimForSubmission(
        int $invoiceId,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard,
    ): array {
        return $this->invoiceRepository->runInTransaction(function () use (
            $invoiceId,
            $context,
            $permissionGuard
        ): array {
            $row = $this->invoiceRepository->findInvoiceById($invoiceId, true);
            if ($row === null) {
                throw RecordNotFoundException::forId('invoices', $invoiceId);
            }
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $row,
                'invoices',
                $context,
                $permissionGuard,
                'write'
            );
            if (($row['invoice_status'] ?? '') !== InvoiceStatus::Accepted->value) {
                throw InvoiceDomainException::validationFailed(['only_accepted_invoices_can_be_submitted_to_ksef']);
            }
            $syncStatus = strtolower(trim((string) ($row['ksef_sync_status'] ?? '')));
            if (in_array($syncStatus, ['accepted', 'processing'], true)) {
                throw InvoiceDomainException::validationFailed(['invoice_already_submitted_or_processing_in_ksef']);
            }
            $this->invoiceRepository->updateInvoiceFields($invoiceId, ['ksef_sync_status' => 'processing']);

            return $row;
        });
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $integrationRecord
     * @return array<string, mixed>
     */
    private function assertSafetyForOutbound(
        int $invoiceId,
        array $invoice,
        array $integrationRecord,
        string $envMode,
        int $logId,
    ): array {
        try {
            $params = $this->safetyGuard->assertIntegrationReadyAndSafe($integrationRecord);
            $this->safetyGuard->assertInvoiceEligibleForKsef($invoice, $params);
            $resolvedEnv = (string) ($params['environment'] ?? $envMode);
            if ($resolvedEnv !== $envMode) {
                $this->progressLogger->updateProgress($logId, 'safety_guard', 5, ['environment_mode' => $resolvedEnv]);
            }

            return $params;
        } catch (KsefIntegrationException $e) {
            $this->invoiceRepository->updateInvoiceFields($invoiceId, ['ksef_sync_status' => 'pending']);
            $isSafety = $e->ksefExceptionCode === 'KSEF_PRODUCTION_FORBIDDEN';
            $this->progressLogger->markFailed(
                $logId,
                'safety_guard',
                $e->getMessage(),
                $e->ksefExceptionCode,
                $isSafety
            );
            throw $e;
        }
    }

    /** @param array<string, mixed> $integrationRecord */
    private function requireApiToken(array $integrationRecord, int $logId, ?int $invoiceId = null): string
    {
        $apiToken = trim((string) ($integrationRecord['api_key'] ?? ''));
        if ($apiToken === '') {
            if ($invoiceId !== null) {
                $this->invoiceRepository->updateInvoiceFields($invoiceId, ['ksef_sync_status' => 'pending']);
            }
            $err = KsefIntegrationException::apiProblem(
                401,
                'KSeF integration API token is missing.',
                'KSEF_MISSING_TOKEN'
            );
            $this->progressLogger->markFailed($logId, 'auth', $err->getMessage(), $err->ksefExceptionCode);
            throw $err;
        }

        return $apiToken;
    }

    /** @param array<string, mixed> $integrationRecord */
    private function resolveEnvironmentMode(array $integrationRecord): string
    {
        $raw = $integrationRecord['config_parameters'] ?? '';
        $cfg = [];
        if (is_array($raw)) {
            $cfg = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $cfg = is_array($decoded) ? $decoded : [];
        }
        $env = strtolower(trim((string) ($cfg['environment'] ?? 'disabled')));

        return in_array($env, ['test', 'demo', 'mock', 'disabled'], true) ? $env : 'disabled';
    }
}
