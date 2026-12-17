<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Dispatcher\SalesWorkflowRouteDispatcher;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\CartConversionCatalogPricer;
use App\Core\Engine\Application\Service\CartConversionNotifierInterface;
use App\Core\Sync\Application\Service\ShopCartCrmSyncService;
use App\Core\Sync\Application\Service\ShopInquiryCrmSyncService;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\OpportunityRelationLinker;
use App\Core\Engine\Application\Service\RecordConversionPipelineService;
use App\Core\Engine\Application\Service\SoldItemsProvisioner;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\SalesConversionApiController;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Carts\Presentation\Web\CartsConversionWebController;
use App\Modules\User\Inquiries\Application\Service\InquiriesConversationService;
use App\Modules\User\Inquiries\Application\Service\InquirySyncNotifierInterface;
use App\Modules\User\Inquiries\Infrastructure\Repository\SqlInquiriesConversationRepository;
use App\Modules\User\Inquiries\Presentation\Htmx\InquiriesHtmxController;
use App\Modules\User\Inquiries\Presentation\Web\InquiriesConversionWebController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Assembles Inquiries conversation services, unified conversion pipeline, and Web/API controllers.
 */
final readonly class SalesWorkflowBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array{
     *     apis: array<string, object>,
     *     conversion_pipeline: RecordConversionPipelineService,
     *     inquiries_conversation_service: InquiriesConversationService,
     *     inquiries_htmx: InquiriesHtmxController,
     *     inquiries_conversion_web: InquiriesConversionWebController,
     *     carts_conversion_web: CartsConversionWebController
     * }
     */
    public function initialize(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo,
        \App\Core\Engine\Application\Service\UniversalCrudServiceInterface $crudService,
        InventoryApplicationService $inventoryService,
        PermissionContextFactory $contextFactory,
        array $options = []
    ): array {
        /** @var array<string, mixed>|null $core */
        $core = null;
        $self = $this;
        $psr17 = $this->psr17Factory;
        $resolveCore = static function () use (
            &$core, $self, $psr17, $pdo, $sec, $metadataRepo, $crudService, $inventoryService, $contextFactory, $options
        ): array {
            if ($core !== null) {
                return $core;
            }
            $panelPrefix = AppTier::panel()->prefix();
            $activePrefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
            $crmPrefix = $activePrefix !== $panelPrefix
                ? $activePrefix
                : (new TierPrefixResolver())->resolvePrefix('crm');
            $mappingService = ($options['mapping_service'] ?? null) instanceof DataMappingApplicationService
                ? $options['mapping_service']
                : null;
            $permissionGuard = $self->resolvePermissionGuard($options, $sec, $pdo);
            $cartNotifier = $self->resolveOptionalService(
                $options,
                'cart_conversion_notifier',
                CartConversionNotifierInterface::class,
                static fn(): ?object => $pdo !== null ? ShopCartCrmSyncService::createFromPdo($pdo) : null
            );
            $inquiryNotifier = $self->resolveOptionalService(
                $options,
                'inquiry_sync_notifier',
                InquirySyncNotifierInterface::class,
                static fn(): ?object => $pdo !== null ? ShopInquiryCrmSyncService::createFromPdo($pdo) : null
            );
            $pipeline = new RecordConversionPipelineService(
                crudService: $crudService,
                inventoryService: $inventoryService,
                metadataRepo: $metadataRepo,
                dataMappingService: $mappingService,
                catalogPricer: new CartConversionCatalogPricer(tablePrefix: $crmPrefix),
                soldItemsProvisioner: new SoldItemsProvisioner($crmPrefix),
                cartConversionNotifier: $cartNotifier,
                permissionGuard: $permissionGuard,
                pdo: $pdo,
                tablePrefix: $crmPrefix,
                opportunityLinker: new OpportunityRelationLinker($crmPrefix),
            );
            $conversationService = new InquiriesConversationService(
                conversationRepo: new SqlInquiriesConversationRepository($pdo, $crmPrefix),
                crudService: $crudService,
                permissionGuard: $permissionGuard,
                syncNotifier: $inquiryNotifier,
            );
            $validation = new RequestValidationService();

            return $core = [
                'crm_prefix' => $crmPrefix,
                'guard' => $permissionGuard,
                'validation' => $validation,
                'pipeline' => $pipeline,
                'conversation' => $conversationService,
                'inquiries_htmx' => new InquiriesHtmxController(
                    $conversationService, $sec->twig, $psr17, $contextFactory, $validation
                ),
                'inquiries_web' => new InquiriesConversionWebController(
                    $pipeline, $contextFactory, $psr17, $validation
                ),
                'carts_web' => new CartsConversionWebController(
                    $pipeline, $contextFactory, $psr17, $validation
                ),
                'sales_api' => new SalesConversionApiController(
                    $pipeline, $contextFactory, $psr17, $validation
                ),
            ];
        };

        $apis = [
            'sales_conversion' => LazyServiceProxyFactory::proxy(
                SalesConversionApiController::class,
                static fn(): SalesConversionApiController => $resolveCore()['sales_api']
            ),
        ];
        if ($pdo instanceof PDO) {
            $apis['invoices'] = LazyServiceProxyFactory::proxy(
                \App\Modules\User\Invoices\Presentation\Api\InvoicesApiController::class,
                function () use ($pdo, $contextFactory, $metadataRepo, $crudService, $resolveCore): object {
                    $c = $resolveCore();
                    return $this->createInvoicesApiController(
                        $pdo,
                        $c['crm_prefix'],
                        $contextFactory,
                        $c['guard'],
                        $c['validation'],
                        $metadataRepo,
                        $crudService
                    );
                }
            );
        }

        return [
            'apis' => $apis,
            'conversion_pipeline' => LazyServiceProxyFactory::proxy(
                RecordConversionPipelineService::class,
                static fn(): RecordConversionPipelineService => $resolveCore()['pipeline']
            ),
            'inquiries_conversation_service' => LazyServiceProxyFactory::proxy(
                InquiriesConversationService::class,
                static fn(): InquiriesConversationService => $resolveCore()['conversation']
            ),
            'inquiries_htmx' => LazyServiceProxyFactory::proxy(
                InquiriesHtmxController::class,
                static fn(): InquiriesHtmxController => $resolveCore()['inquiries_htmx']
            ),
            'inquiries_conversion_web' => LazyServiceProxyFactory::proxy(
                InquiriesConversionWebController::class,
                static fn(): InquiriesConversionWebController => $resolveCore()['inquiries_web']
            ),
            'carts_conversion_web' => LazyServiceProxyFactory::proxy(
                CartsConversionWebController::class,
                static fn(): CartsConversionWebController => $resolveCore()['carts_web']
            ),
        ];
    }

    /** @param array<string, mixed> $salesSetup */
    public function createRouteDispatcher(
        array $salesSetup,
        AuthenticatedOnlyMiddleware $authMiddleware,
        ?CsrfMiddleware $csrfMiddleware = null
    ): SalesWorkflowRouteDispatcher {
        $inquiriesHtmx = ($salesSetup['inquiries_htmx'] ?? null) instanceof InquiriesHtmxController
            ? $salesSetup['inquiries_htmx']
            : null;
        $inquiriesWeb = ($salesSetup['inquiries_conversion_web'] ?? null) instanceof InquiriesConversionWebController
            ? $salesSetup['inquiries_conversion_web']
            : null;
        $cartsWeb = ($salesSetup['carts_conversion_web'] ?? null) instanceof CartsConversionWebController
            ? $salesSetup['carts_conversion_web']
            : null;

        return new SalesWorkflowRouteDispatcher(
            $inquiriesHtmx,
            $inquiriesWeb,
            $cartsWeb,
            $authMiddleware,
            $this->psr17Factory,
            $csrfMiddleware
        );
    }

    /** Resolves SalesWorkflowRouteDispatcher using PSR-11 container services attached to BootstrapRouteDispatcher. */
    public static function createFromRouteDispatcher(BootstrapRouteDispatcher $d): SalesWorkflowRouteDispatcher
    {
        $c = $d->container;
        $htmx = $c?->has(InquiriesHtmxController::class) ? $c->get(InquiriesHtmxController::class) : null;
        $inqWeb = $c?->has(InquiriesConversionWebController::class)
            ? $c->get(InquiriesConversionWebController::class)
            : null;
        $cartWeb = $c?->has(CartsConversionWebController::class)
            ? $c->get(CartsConversionWebController::class)
            : null;

        return new SalesWorkflowRouteDispatcher(
            $htmx instanceof InquiriesHtmxController ? $htmx : null,
            $inqWeb instanceof InquiriesConversionWebController ? $inqWeb : null,
            $cartWeb instanceof CartsConversionWebController ? $cartWeb : null,
            $d->authMiddleware,
            $d->psr17Factory,
            $d->csrfMiddleware,
        );
    }

    /**
     * @template T of object
     * @param array<string, mixed> $options
     * @param class-string<T>      $expectedClass
     * @param callable(): ?object  $defaultFactory
     */
    private function resolveOptionalService(
        array $options,
        string $key,
        string $expectedClass,
        callable $defaultFactory
    ): ?object {
        $candidate = $options[$key] ?? null;
        if ($candidate instanceof $expectedClass) {
            return $candidate;
        }

        return array_key_exists($key, $options) ? null : $defaultFactory();
    }

    private function createInvoicesApiController(
        PDO $pdo,
        string $crmPrefix,
        PermissionContextFactory $contextFactory,
        PermissionGuard $permissionGuard,
        RequestValidationService $validation,
        MetadataRepositoryInterface $metadataRepo,
        ?\App\Core\Engine\Application\Service\UniversalCrudServiceInterface $crudService = null,
    ): \App\Modules\User\Invoices\Presentation\Api\InvoicesApiController {
        $eventDispatcher = $crudService instanceof \App\Core\Engine\Application\Service\UniversalCrudService
            ? $crudService->getEventDispatcher()
            : null;
        $invRepo = new \App\Modules\User\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository(
            $pdo,
            $crmPrefix
        );
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? \App\Core\Concurrency\Application\Service\DistributedLockService::createMysql($pdo)
            : null;
        $prefixGen = new \App\Core\Engine\Application\Service\PrefixGeneratorService(
            new \App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository($pdo, $crmPrefix),
            $lockService
        );
        $calc = new \App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator();
        $ksef = new \App\Modules\User\Invoices\Infrastructure\Ksef\Service\KsefV2SynchronizationOrchestrator(
            $invRepo,
            new \App\Modules\User\Invoices\Infrastructure\Ksef\Transport\HttpKsefTransport(),
            new \App\Modules\User\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger($pdo),
            pdo: $pdo,
        );

        return new \App\Modules\User\Invoices\Presentation\Api\InvoicesApiController(
            conversionService: new \App\Modules\User\Invoices\Application\Service\OrderToInvoiceConversionService(
                $invRepo, $calc, $permissionGuard
            ),
            approvalService: new \App\Modules\User\Invoices\Application\Service\InvoiceApprovalAndIssuanceService(
                repository: $invRepo,
                prefixGenerator: $prefixGen,
                calculator: $calc,
                permissionGuard: $permissionGuard,
                metadataRepository: $metadataRepo,
                eventDispatcher: $eventDispatcher,
            ),
            correctionService: new \App\Modules\User\Invoices\Application\Service\InvoiceCorrectionCreatorService(
                $invRepo, $calc, $permissionGuard
            ),
            visualizationService: new \App\Modules\User\Invoices\Application\Service\InvoiceVisualizationService(
                $invRepo
            ),
            ksefOrchestrator: $ksef,
            contextFactory: $contextFactory,
            permissionGuard: $permissionGuard,
            validationService: $validation,
            responseFactory: $this->psr17Factory,
        );
    }

    /** @param array<string, mixed> $options */
    private function resolvePermissionGuard(
        array $options,
        SecurityAndTemplateConfigurator $sec,
        ?PDO $pdo
    ): PermissionGuard {
        $explicit = $options['permission_guard'] ?? null;
        if ($explicit instanceof PermissionGuard) {
            return $explicit;
        }
        if (isset($sec->permissionGuard)) {
            return $sec->permissionGuard;
        }

        $accessRepo = $pdo !== null
            ? new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($pdo)
            : null;
        $profileRepo = $pdo !== null
            ? new \App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository($pdo)
            : null;
        $sharingPolicy = $pdo !== null
            ? \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($pdo)
            : null;

        return new PermissionGuard(
            accessRepo: $accessRepo,
            profileRepo: $profileRepo,
            sharingPolicyService: $sharingPolicy,
        );
    }
}
