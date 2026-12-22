<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Modules\User\InvoicePayments\Application\Service\InvoicePaymentSettlementService;
use App\Modules\User\Invoices\Application\Service\AccountingDocumentVisualizationService;
use App\Modules\User\Invoices\Application\Service\DocumentCounterpartySnapshotService;
use App\Modules\User\Invoices\Application\Service\FiscalExchangeRateResolver;
use App\Modules\User\Invoices\Application\Service\InvoiceApprovalAndIssuanceService;
use App\Modules\User\Invoices\Application\Service\InvoiceCorrectionCreatorService;
use App\Modules\User\Invoices\Application\Service\InvoicePartySnapshotResolver;
use App\Modules\User\Invoices\Application\Service\InvoiceVisualizationService;
use App\Modules\User\Invoices\Application\Service\KsefModuleReadinessInspector;
use App\Modules\User\Invoices\Application\Service\KsefQrInvoiceLookupService;
use App\Modules\User\Invoices\Application\Service\OrderToInvoiceConversionService;
use App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\User\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use App\Modules\User\Invoices\Infrastructure\Ksef\Service\KsefV2SynchronizationOrchestrator;
use App\Modules\User\Invoices\Infrastructure\Ksef\Transport\RoutingKsefTransport;
use App\Modules\User\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use App\Modules\User\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use App\Modules\User\Invoices\Presentation\Api\AccountingKsefApiController;
use App\Modules\User\Invoices\Presentation\Api\InvoicesApiController;
use App\Modules\User\Invoices\Presentation\Htmx\KsefModalsHtmxController;
use App\Modules\User\ProformaInvoices\Application\Service\ProformaToInvoiceConversionService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Assembles CRM Accounting Suite (`#70`, `#72`, `#73`, `#74`, `#110`) REST API and HTMX controllers.
 */
final readonly class AccountingServicesBootstrapFactory
{
    public static function createInvoicesApiController(
        PDO $pdo,
        string $crmPrefix,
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
        $invRepo = new SqlInvoicePersistenceRepository($pdo, $crmPrefix);
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? DistributedLockService::createMysql($pdo)
            : null;
        $prefixGen = new PrefixGeneratorService(new SqlPrefixRepository($pdo, $crmPrefix), $lockService);
        $calc = new InvoiceTaxSummaryCalculator();
        $transport = new RoutingKsefTransport($pdo);
        $logger = new KsefSyncProgressLogger($pdo, activeTier: AppTier::crm());
        $ksef = new KsefV2SynchronizationOrchestrator($invRepo, $transport, $logger, pdo: $pdo);
        $paymentSettlement = new InvoicePaymentSettlementService($pdo, $permissionGuard, $crmPrefix);
        $visSvc = new InvoiceVisualizationService(repository: $invRepo, permissionGuard: $permissionGuard);
        $cfgReader = new SqlKsefIntegrationConfigReader($pdo, AppTier::crm(), $crmPrefix);
        $fxProvider = new TierExchangeRatesProviderResolver($pdo, $crmPrefix);
        $partyResolver = new InvoicePartySnapshotResolver(
            $invRepo,
            new FiscalExchangeRateResolver($pdo, $crmPrefix)
        );
        $partyRolesSvc = new DocumentCounterpartySnapshotService($invRepo, $partyResolver, $permissionGuard);

        $accountingApi = new AccountingKsefApiController(
            proformaConversionService: new ProformaToInvoiceConversionService(
                $pdo,
                $invRepo,
                $calc,
                $permissionGuard,
                $partyResolver,
                prefix: $crmPrefix,
                exchangeRatesProvider: $fxProvider
            ),
            paymentSettlementService: $paymentSettlement,
            docVisualizationService: new AccountingDocumentVisualizationService(
                $pdo, $invRepo, $visSvc, $cfgReader, $permissionGuard, partyResolver: $partyResolver, prefix: $crmPrefix
            ),
            readinessInspector: new KsefModuleReadinessInspector($cfgReader),
            qrLookupService: new KsefQrInvoiceLookupService(
                $pdo, $transport, $logger, $permissionGuard, prefix: $crmPrefix
            ),
            ksefConfigReader: $cfgReader,
            ksefOrchestrator: $ksef,
            contextFactory: $contextFactory,
            permissionGuard: $permissionGuard,
            validationService: $validation,
            responseFactory: $psr17,
            counterpartySnapshotService: $partyRolesSvc,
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
                stateLockGuard: new BusinessRecordStateLockGuard($pdo, $crmPrefix),
            ),
            correctionService: new InvoiceCorrectionCreatorService($invRepo, $calc, $permissionGuard),
            visualizationService: $visSvc,
            ksefOrchestrator: $ksef,
            contextFactory: $contextFactory,
            permissionGuard: $permissionGuard,
            validationService: $validation,
            responseFactory: $psr17,
            accountingApi: $accountingApi,
        );
    }

    public static function createKsefModalsHtmxController(
        PDO $pdo,
        string $crmPrefix,
        TwigEnvironment $twig,
        Psr17Factory $psr17Factory,
        PermissionContextFactory $contextFactory,
        PermissionGuard $permissionGuard,
    ): KsefModalsHtmxController {
        $cfgReader = new SqlKsefIntegrationConfigReader($pdo, AppTier::crm(), $crmPrefix);

        return new KsefModalsHtmxController(
            new KsefModuleReadinessInspector($cfgReader),
            $twig,
            $psr17Factory,
            $contextFactory,
            $permissionGuard,
        );
    }
}
