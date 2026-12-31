<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Service\AiQuotaAndCircuitBreakerService;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Infrastructure\Llm\PinnedCurlJsonTransport;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\AiCostInvoiceDocumentExtractor;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceIntakeOrchestrator;
use App\Modules\Workspace\Accounting\CostInvoices\Presentation\Api\CostInvoiceImportApiController;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\InvoicePaymentSettlementService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\AccountingDocumentVisualizationService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\DocumentCounterpartySnapshotService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\FiscalExchangeRateResolver;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceApprovalAndIssuanceService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceCorrectionCreatorService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoicePartySnapshotResolver;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceVisualizationService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefModuleReadinessInspector;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefQrInvoiceLookupService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\OrderToInvoiceConversionService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service\KsefV2SynchronizationOrchestrator;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport\RoutingKsefTransport;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Api\AccountingKsefApiController;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Api\InvoicesApiController;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Htmx\KsefModalsHtmxController;
use App\Modules\Workspace\Accounting\ProformaInvoices\Application\Service\ProformaToInvoiceConversionService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Assembles Workspace Accounting Suite (`#70`, `#72`, `#73`, `#74`, `#110`) REST API and HTMX controllers.
 */
final readonly class AccountingServicesBootstrapFactory
{
    public static function createInvoicesApiController(
        PDO $pdo,
        string $workspacePrefix,
        ?PermissionContextFactory $contextFactory,
        PermissionGuard $permissionGuard,
        MetadataRepositoryInterface $metadataRepo,
        ?Psr17Factory $psr17Factory = null,
        ?UniversalCrudServiceInterface $crudService = null,
    ): InvoicesApiController {
        $psr17 = $psr17Factory ?? new Psr17Factory();
        $validation = new RequestValidationService();
        $eventDispatcher = $crudService instanceof UniversalCrudService
            ? $crudService->getEventDispatcher()
            : null;
        $invRepo = new SqlInvoicePersistenceRepository($pdo, $workspacePrefix);
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? DistributedLockService::createMysql($pdo)
            : null;
        $prefixGen = new PrefixGeneratorService(new SqlPrefixRepository($pdo, $workspacePrefix), $lockService);
        $calc = new InvoiceTaxSummaryCalculator();
        $transport = new RoutingKsefTransport($pdo);
        $logger = new KsefSyncProgressLogger($pdo, activeTier: AppTier::workspace());
        $ksef = new KsefV2SynchronizationOrchestrator($invRepo, $transport, $logger, pdo: $pdo);
        $paymentSettlement = new InvoicePaymentSettlementService($pdo, $permissionGuard, $workspacePrefix);
        $visSvc = new InvoiceVisualizationService(repository: $invRepo, permissionGuard: $permissionGuard);
        $cfgReader = new SqlKsefIntegrationConfigReader($pdo, AppTier::workspace(), $workspacePrefix);
        $fxProvider = new TierExchangeRatesProviderResolver($pdo, $workspacePrefix);
        $partyResolver = new InvoicePartySnapshotResolver(
            $invRepo,
            new FiscalExchangeRateResolver($pdo, $workspacePrefix)
        );
        $partyRolesSvc = new DocumentCounterpartySnapshotService($invRepo, $partyResolver, $permissionGuard);

        $accountingApi = new AccountingKsefApiController(
            proformaConversionService: new ProformaToInvoiceConversionService(
                $pdo,
                $invRepo,
                $calc,
                $permissionGuard,
                $partyResolver,
                prefix: $workspacePrefix,
                exchangeRatesProvider: $fxProvider
            ),
            paymentSettlementService: $paymentSettlement,
            docVisualizationService: new AccountingDocumentVisualizationService(
                $pdo, $invRepo, $visSvc, $cfgReader, $permissionGuard,
                partyResolver: $partyResolver, prefix: $workspacePrefix
            ),
            readinessInspector: new KsefModuleReadinessInspector($cfgReader),
            qrLookupService: new KsefQrInvoiceLookupService(
                $pdo, $transport, $logger, $permissionGuard, prefix: $workspacePrefix
            ),
            ksefConfigReader: $cfgReader,
            ksefOrchestrator: $ksef,
            contextFactory: $contextFactory,
            permissionGuard: $permissionGuard,
            validationService: $validation,
            responseFactory: $psr17,
            counterpartySnapshotService: $partyRolesSvc,
        );
        $aiLimits = new AiRuntimeLimitsConfig($pdo);
        $aiExtractor = new AiCostInvoiceDocumentExtractor(
            new AiChatAvailabilityGate($pdo, new SqlAiIntegrationRepository($pdo), $permissionGuard, $aiLimits),
            new AiQuotaAndCircuitBreakerService($aiLimits, $pdo),
            $aiLimits,
            new PinnedCurlJsonTransport(),
            auditLogger: new SqlAiChatAuditLogger($pdo, new AiOutputAndPromptSanitizer($aiLimits)),
        );
        $costImportApi = new CostInvoiceImportApiController(
            new CostInvoiceIntakeOrchestrator(
                $pdo, $permissionGuard, $aiExtractor, metadataRepository: $metadataRepo,
                workspacePrefix: $workspacePrefix, prefixGenerator: $prefixGen
            ),
            $contextFactory,
            $permissionGuard,
            $validation,
            $psr17,
            new \App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceOrderAllocationService(
                $pdo,
                $permissionGuard,
                $workspacePrefix
            ),
        );

        return new InvoicesApiController(
            conversionService: new OrderToInvoiceConversionService(
                repository: $invRepo,
                calculator: $calc,
                permissionGuard: $permissionGuard,
                partyResolver: $partyResolver,
                exchangeRatesProvider: $fxProvider,
            ),
            approvalService: new InvoiceApprovalAndIssuanceService(
                repository: $invRepo,
                prefixGenerator: $prefixGen,
                calculator: $calc,
                permissionGuard: $permissionGuard,
                metadataRepository: $metadataRepo,
                eventDispatcher: $eventDispatcher,
                paymentSettlementService: $paymentSettlement,
                stateLockGuard: new BusinessRecordStateLockGuard($pdo, $workspacePrefix),
            ),
            correctionService: new InvoiceCorrectionCreatorService($invRepo, $calc, $permissionGuard),
            visualizationService: $visSvc,
            ksefOrchestrator: $ksef,
            contextFactory: $contextFactory,
            permissionGuard: $permissionGuard,
            validationService: $validation,
            responseFactory: $psr17,
            accountingApi: $accountingApi,
            costImportApi: $costImportApi,
        );
    }

    public static function createKsefModalsHtmxController(
        PDO $pdo,
        string $workspacePrefix,
        TwigEnvironment $twig,
        Psr17Factory $psr17Factory,
        PermissionContextFactory $contextFactory,
        PermissionGuard $permissionGuard,
    ): KsefModalsHtmxController {
        $cfgReader = new SqlKsefIntegrationConfigReader($pdo, AppTier::workspace(), $workspacePrefix);

        return new KsefModalsHtmxController(
            new KsefModuleReadinessInspector($cfgReader),
            $twig,
            $psr17Factory,
            $contextFactory,
            $permissionGuard,
        );
    }
}
