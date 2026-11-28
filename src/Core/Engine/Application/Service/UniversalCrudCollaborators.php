<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Navigation\RecordNavigationServiceInterface;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\InventoryRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Modules\Map\Application\Service\MapGeocodingService;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Collaborating dependencies and optional services for UniversalCrudService.
 *
 * Encapsulates secondary collaborators to maintain a clean constructor signature adhering to SRP.
 *
 * @package App\Core\Engine\Application\Service
 */
final class UniversalCrudCollaborators
{
    public ?MapGeocodingService $geocodingService = null;
    public ?ProfilePermissionRepositoryInterface $profileRepo = null;
    public ?UniversalCrudSubcomponents $components = null;
    public ?InventoryRecordRepositoryInterface $inventoryRecordRepository = null;
    public ?SystemLevelResolverInterface $systemLevelResolver = null;
    public ?RecordLifecycleHookRegistry $lifecycleHookRegistry = null;

    public function __construct(
        public readonly EventDispatcherInterface $eventDispatcher,
        public readonly ?RecordNavigationServiceInterface $navigationService = null,
        public readonly ?AuditRepositoryInterface $auditRepository = null,
        public readonly ?DynamicDataProviderRegistry $dataProviderRegistry = null,
        public readonly ?PrefixGeneratorService $prefixGenerator = null,
        public readonly ?WorkflowEngineInterface $workflowEngine = null
    ) {
    }

    public function withGeocodingService(?MapGeocodingService $geocodingService): self
    {
        $clone = clone $this;
        $clone->geocodingService = $geocodingService;
        return $clone;
    }

    public function withProfileRepo(?ProfilePermissionRepositoryInterface $profileRepo): self
    {
        $clone = clone $this;
        $clone->profileRepo = $profileRepo;
        return $clone;
    }

    public function withComponents(?UniversalCrudSubcomponents $components): self
    {
        $clone = clone $this;
        $clone->components = $components;
        return $clone;
    }

    public function withInventoryRecordRepository(?InventoryRecordRepositoryInterface $repo): self
    {
        $clone = clone $this;
        $clone->inventoryRecordRepository = $repo;
        return $clone;
    }

    public function withSystemLevelResolver(?SystemLevelResolverInterface $resolver): self
    {
        $clone = clone $this;
        $clone->systemLevelResolver = $resolver;
        return $clone;
    }

    public function withLifecycleHookRegistry(?RecordLifecycleHookRegistry $registry): self
    {
        $clone = clone $this;
        $clone->lifecycleHookRegistry = $registry;
        return $clone;
    }
}
