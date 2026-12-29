<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\UiTypeTransformerPipeline;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\LineItemRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapGeocodingService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Universal CRUD Subcomponents Container.
 *
 * Encapsulates all helper services and collaborators required by UniversalCrudService.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalCrudSubcomponents
{
    public UniversalCalendarService $calendarService;
    public UniversalPolymorphicRelationService $polymorphicService;
    public UniversalFieldCleanupService $fieldCleanupService;
    public UniversalUserStructureService $structureService;
    public SystemLevelResolverInterface $systemLevelResolver;
    public UniversalInputTransformer $inputTransformer;
    public UniversalDynamicListFetcher $dynamicListFetcher;
    public CrudPostPersistHookDispatcher $postPersistDispatcher;
    public ?LineItemRecordRepositoryInterface $lineItemRecordRepository;

    /**
     * @param array<string, mixed> $services
     */
    public function __construct(
        public UniversalRecordEnricher $enricher,
        public UniversalRecordReader $recordReader,
        public UniversalRecordLifecycleEnricher $lifecycleEnricher,
        public UniversalRecordSecurityPolicy $securityPolicy,
        public UniversalRecordSchemaBuilder $schemaBuilder,
        public UniversalRecordStatusManager $statusManager,
        array $services = []
    ) {
        $this->calendarService = $services['calendarService'];
        $this->polymorphicService = $services['polymorphicService'];
        $this->fieldCleanupService = $services['fieldCleanupService'];
        $this->structureService = $services['structureService'];
        $this->systemLevelResolver = $services['systemLevelResolver'];
        $this->inputTransformer = $services['inputTransformer'];
        $this->dynamicListFetcher = $services['dynamicListFetcher'];
        $this->postPersistDispatcher = $services['postPersistDispatcher']
            ?? new CrudPostPersistHookDispatcher();
        $this->lineItemRecordRepository = $services['lineItemRecordRepository']
            ?? ($services['inventoryRecordRepository'] ?? null);
    }

    /**
     * Factory method creating default subcomponents.
     *
     * @param array<string, mixed> $overrides
     */
    public static function createDefault(
        MetadataRepositoryInterface $metadata,
        PermissionGuard $guard,
        UniversalPersistenceManager $persistence,
        UiTypeTransformerPipeline $transformers,
        EventDispatcherInterface $eventDispatcher,
        ?UniversalCrudCollaborators $collaborators = null,
        array $overrides = []
    ): self {
        $dataProviderRegistry = $collaborators?->dataProviderRegistry;
        $prefixGenerator = $collaborators?->prefixGenerator;
        $workflowEngine = $collaborators?->workflowEngine;
        $geocodingService = $collaborators?->geocodingService;
        $profileRepo = $collaborators?->profileRepo;
        $collabLineItems = $collaborators?->lineItemRecordRepository;
        $collabLevelResolver = $collaborators?->systemLevelResolver;
        $lineItemRepo = $collabLineItems
            ?? ($overrides['lineItemRecordRepository'] ?? ($overrides['inventoryRecordRepository'] ?? null));
        $levelResolver = $collabLevelResolver
            ?? ($overrides['systemLevelResolver'] ?? new SystemLevelResolver($persistence->getPdo()));

        $enricher = $overrides['enricher'] ?? new UniversalRecordEnricher($metadata, $transformers, null, $guard);
        $calSvc = $overrides['calendarService'] ?? new UniversalCalendarService($metadata, $guard, $persistence);
        $polySvc = $overrides['polymorphicService'] ?? new UniversalPolymorphicRelationService();
        $cleanupSvc = $overrides['fieldCleanupService'] ?? new UniversalFieldCleanupService($persistence);
        $structSvc = $overrides['structureService'] ?? new UniversalUserStructureService($persistence);
        $secPolicy = $overrides['securityPolicy'] ?? new UniversalRecordSecurityPolicy($guard);

        $lifecycle = $overrides['lifecycleEnricher'] ?? new UniversalRecordLifecycleEnricher(
            $enricher,
            $calSvc,
            $structSvc,
            $persistence,
            $workflowEngine,
            $prefixGenerator,
            $geocodingService,
            $profileRepo,
            $lineItemRepo,
            permissionGuard: $guard
        );

        $schema = $overrides['schemaBuilder'] ?? new UniversalRecordSchemaBuilder($metadata, $guard);
        $reader = $overrides['recordReader'] ?? new UniversalRecordReader(
            $metadata,
            $guard,
            $persistence,
            $enricher,
            $secPolicy,
            $structSvc,
            $levelResolver,
            $eventDispatcher
        );
        $statusMgr = $overrides['statusManager'] ?? new UniversalRecordStatusManager(
            $metadata,
            $guard,
            $persistence,
            $eventDispatcher,
            $collaborators?->lifecycleHookRegistry
        );
        $inputTx = $overrides['inputTransformer'] ?? new UniversalInputTransformer($transformers);
        $dynFetcher = $overrides['dynamicListFetcher'] ?? new UniversalDynamicListFetcher(
            $dataProviderRegistry,
            $metadata,
            $enricher,
            $secPolicy
        );
        $postPersist = $overrides['postPersistDispatcher'] ?? new CrudPostPersistHookDispatcher(
            $persistence->getPdo(),
            $eventDispatcher,
            null,
            $collaborators?->lifecycleHookRegistry
        );

        return new self(
            $enricher,
            $reader,
            $lifecycle,
            $secPolicy,
            $schema,
            $statusMgr,
            [
                'calendarService'           => $calSvc,
                'polymorphicService'        => $polySvc,
                'fieldCleanupService'       => $cleanupSvc,
                'structureService'          => $structSvc,
                'systemLevelResolver'       => $levelResolver,
                'inputTransformer'          => $inputTx,
                'dynamicListFetcher'        => $dynFetcher,
                'postPersistDispatcher'    => $postPersist,
                'lineItemRecordRepository' => $lineItemRepo,
            ]
        );
    }
}
