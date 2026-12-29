<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XsdValidatorService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefLogRedactor;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefEnvironmentSafetyGuard;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport\KsefTransportInterface;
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
     * @param array<string, mixed>|null $integrationRecord
     * @return array<string, mixed>
     */
    public function submitAcceptedInvoice(
        int $invoiceId, ?array $integrationRecord = null,
        ?PermissionContext $context = null, ?PermissionGuard $permissionGuard = null,
    ): array {
        $traceId = 'ksef-out-' . $invoiceId . '-' . bin2hex(random_bytes(4));
        $invoice = $this->lockAndClaimForSubmission($invoiceId, $context, $permissionGuard);
        if ($integrationRecord === null) {
            $sid = isset($invoice['structure_id']) ? (int) $invoice['structure_id'] : null;
            $integrationRecord = $this->invoiceRepository->findActiveKsefIntegration($sid)
                ?? ['status' => 'inactive', 'config_parameters' => '{"environment":"mock"}'];
        }
        $envMode = $this->resolveEnvironmentMode($integrationRecord);
        $logId = $this->progressLogger->startOperation($traceId, 'outbound_sales', $envMode, 1, [
            'invoice_id' => $invoiceId, 'invoice_number' => $invoice['invoice_number'] ?? null,
        ]);
        $params = $this->assertSafetyForOutbound($invoiceId, $invoice, $integrationRecord, $envMode, $logId);
        $resolvedEnv = (string) ($params['environment'] ?? $envMode);
        $apiToken = $this->requireApiToken($integrationRecord, $logId, $invoiceId, $resolvedEnv);
        $doc = $this->invoiceRepository->findKsefDocument($invoiceId);
        $xml = (string) ($doc['fa3_xml'] ?? '');
        try {
            $this->xsdValidator->assertValidXml($xml);
        } catch (\Exception $e) {
            $this->invoiceRepository->updateInvoiceFields($invoiceId, ['ksef_sync_status' => 'pending']);
            $this->progressLogger->markFailed($logId, 'pre_flight_xsd', $e->getMessage(), 'KSEF_XSD_INVALID');
            throw $e;
        }
        $this->progressLogger->updateProgress($logId, 'pre_flight_xsd', 15);
        $baseUrl = (string) $params['api_url'];
        $seller = json_decode((string) ($invoice['seller_snapshot_json'] ?? '{}'), true);
        $sellerNip = is_array($seller) ? (string) ($seller['nip'] ?? '') : '';
        [$sessionRef, $invRef, $ksefNo, $upoRef, $upoXml] = ['', '', '', '', ''];

        try {
            [$accessToken, $publicKeyPem] = $this->sessionClient->authenticateKsefToken(
                $baseUrl, $sellerNip, $apiToken, $logId
            );
            $sessionMaterial = $this->crypto->generateSymmetricSessionMaterial();
            $sessionRef = $this->sessionClient->openOnlineSession(
                $baseUrl, $accessToken, $publicKeyPem, $sessionMaterial, $logId
            );
            [$invRef, $ksefNo] = $this->sessionClient->uploadEncryptedInvoice(
                $baseUrl, $accessToken, $sessionRef, $xml, $sessionMaterial, $logId
            );
            [$upoRef, $upoXml] = $this->sessionClient->closeSessionAndFetchUpo(
                $baseUrl, $accessToken, $sessionRef, $logId
            );
        } catch (\Exception $e) {
            if ($ksefNo !== '') {
                $this->invoiceRepository->updateInvoiceFields($invoiceId, [
                    'ksef_sync_status' => 'accepted', 'ksef_number' => $ksefNo,
                    'ksef_session_ref' => $sessionRef, 'ksef_invoice_ref' => $invRef,
                    'ksef_accepted_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                ]);
                $this->progressLogger->markCompleted($logId, 1, 1, 0, [
                    'ksef_session_ref' => $sessionRef, 'ksef_invoice_ref' => $invRef,
                    'ksef_number' => $ksefNo, 'upo_pending_warning' => $e->getMessage(),
                ]);

                return [
                    'trace_id' => $traceId, 'log_id' => $logId, 'ksef_number' => $ksefNo,
                    'ksef_session_ref' => $sessionRef, 'upo_reference_number' => '', 'progress_percent' => 100,
                ];
            }
            $isKsefErr = $e instanceof KsefIntegrationException;
            $this->invoiceRepository->updateInvoiceFields(
                $invoiceId, ['ksef_sync_status' => $isKsefErr ? 'rejected' : 'pending']
            );
            $errCode = $isKsefErr ? $e->ksefExceptionCode : 'KSEF_RUNTIME_FAILURE';
            $this->progressLogger->markFailed($logId, 'ksef_session', $e->getMessage(), $errCode);
            throw $e;
        }

        $this->invoiceRepository->updateInvoiceFields($invoiceId, [
            'ksef_sync_status' => 'accepted', 'ksef_number' => $ksefNo,
            'ksef_session_ref' => $sessionRef, 'ksef_invoice_ref' => $invRef, 'ksef_upo_ref' => $upoRef,
            'ksef_accepted_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
        ]);
        if ($upoXml !== '') {
            $this->invoiceRepository->saveUpoDocument($invoiceId, $upoXml, hash('sha256', $upoXml));
        }

        $this->progressLogger->markCompleted($logId, 1, 1, 0, [
            'ksef_session_ref' => $sessionRef, 'ksef_invoice_ref' => $invRef,
            'ksef_number' => $ksefNo, 'upo_reference_number' => $upoRef,
        ]);

        return [
            'trace_id' => $traceId, 'log_id' => $logId, 'ksef_number' => $ksefNo,
            'ksef_session_ref' => $sessionRef, 'upo_reference_number' => $upoRef, 'progress_percent' => 100,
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
        array $subjectTypes = ['Subject2'],
    ): array {
        $this->assertInboundSyncPermissions($context, $permissionGuard);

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
                $logId, 'safety_guard', $e->getMessage(), $e->ksefExceptionCode, $isSafety
            );
            throw $e;
        }

        $baseUrl = (string) $params['api_url'];
        $apiToken = $this->requireApiToken($integrationRecord, $logId, null, $resolvedEnv);
        [$accessToken] = $this->sessionClient->authenticateKsefToken($baseUrl, $buyerNip, $apiToken, $logId);
        $items = $this->fetchInboundInvoicesForRoles($baseUrl, $accessToken, $subjectTypes);
        [$imported, $skipped] = $this->persistInboundInvoices($items, $logId);
        $this->progressLogger->markCompleted($logId, count($items), $imported, 0);

        return ['trace_id' => $traceId, 'log_id' => $logId, 'imported_count' => $imported, 'skipped_count' => $skipped];
    }

    private function assertInboundSyncPermissions(
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard,
    ): void {
        $allowed = $context !== null
            && $context->isAuthenticated()
            && $permissionGuard !== null
            && ($permissionGuard->canAction($context, 'ksef_sync', 'cost_invoices')
                || $permissionGuard->canAction($context, 'sync_ksef_purchases', 'cost_invoices')
                || $permissionGuard->canAction($context, 'create', 'cost_invoices'));
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired('cost_invoices');
        }
    }

    /**
     * @param list<string> $subjectTypes
     * @return list<array<string, mixed>>
     */
    private function fetchInboundInvoicesForRoles(string $baseUrl, string $accessToken, array $subjectTypes): array
    {
        $roles = array_values(array_intersect($subjectTypes, ['Subject2', 'Subject3', 'SubjectAuthorized']));
        if ($roles === []) {
            $roles = ['Subject2'];
        }
        $items = [];
        foreach ($roles as $role) {
            $queryRes = $this->transport->sendJson(
                $baseUrl, 'POST', '/v2/invoices/query/metadata',
                ['Authorization' => self::BEARER_PREFIX . $accessToken], ['subjectType' => $role]
            );
            $this->sessionClient->assertHttpSuccess($queryRes, '/v2/invoices/query/metadata');
            foreach (is_array($queryRes['body']['invoices'] ?? null) ? $queryRes['body']['invoices'] : [] as $row) {
                if (is_array($row)) {
                    $row['subject_type'] = $row['subject_type'] ?? $role;
                    $items[] = $row;
                }
            }
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{0: int, 1: int}
     */
    private function persistInboundInvoices(array $items, int $logId): array
    {
        $total = max(1, count($items));
        $imported = 0;
        $skipped = 0;

        foreach ($items as $index => $entry) {
            if (empty($entry['fa3_xml'])) {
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

        return [$imported, $skipped];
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
                $row, 'invoices', $context, $permissionGuard, 'write'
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
                $logId, 'safety_guard', $e->getMessage(), $e->ksefExceptionCode, $isSafety
            );
            throw $e;
        }
    }

    /** @param array<string, mixed> $integrationRecord */
    private function requireApiToken(
        array $integrationRecord,
        int $logId,
        ?int $invoiceId = null,
        string $envMode = 'disabled',
    ): string {
        $apiToken = trim((string) ($integrationRecord['api_key'] ?? ''));
        if ($apiToken === '' && $envMode === 'mock') {
            return 'mock-local-simulator-token';
        }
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
        if (!empty($integrationRecord['ksef_environment'])) {
            $colEnv = strtolower(trim((string) $integrationRecord['ksef_environment']));
            if (in_array($colEnv, ['production', 'prod', 'live'], true)) {
                return 'prod';
            }
            if (in_array($colEnv, ['test', 'demo', 'mock', 'disabled'], true)) {
                return $colEnv;
            }
        }
        $raw = $integrationRecord['config_parameters'] ?? '';
        $cfg = [];
        if (is_array($raw)) {
            $cfg = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $cfg = is_array($decoded) ? $decoded : [];
        }
        $env = strtolower(trim((string) ($cfg['environment'] ?? 'disabled')));

        return in_array($env, ['test', 'demo', 'mock', 'prod', 'disabled'], true) ? $env : 'disabled';
    }
}
