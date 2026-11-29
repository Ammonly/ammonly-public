<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Di;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\InventorySchemaEngine;
use App\Core\Engine\Application\Service\RecordDuplicateDetectorService;
use App\Core\Engine\Application\Service\SharedEmailsAutocompleteService;
use App\Core\Engine\Application\Service\UniversalRecordMergeService;
use App\Core\Engine\Domain\Repository\InventoryFieldRepositoryInterface;
use App\Core\Engine\Domain\Repository\InventoryRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordSharedEmailRepositoryInterface;
use App\Core\Engine\Domain\Repository\SharedEmailsAutocompleteRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryFieldRepository;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryRecordRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordSharedEmailRepository;
use App\Core\Engine\Infrastructure\Repository\SqlSharedEmailsAutocompleteRepository;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sharing\Domain\Repository\SharingFieldPolicyRepositoryInterface;
use App\Core\Sharing\Infrastructure\Repository\SqlSharingFieldPolicyRepository;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Modules\Integrations\Application\Service\EntityRegistryLookupService;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Provides DI container definitions for Engine extended activity, process analytics,
 * entity registry lookup, duplicate detection, and inventory application services.
 *
 * @package App\Core\Engine\Infrastructure\Di
 */
final class ExtendedEngineServiceDefinitions
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            RecordTimelineAggregatorService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): RecordTimelineAggregatorService => new RecordTimelineAggregatorService($pdo, null, $guard),
            RecordMentionNoteService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): RecordMentionNoteService => new RecordMentionNoteService($pdo, null, $guard),
            RecordHealthScoreCalculator::class => static fn(PDO $pdo): RecordHealthScoreCalculator =>
                new RecordHealthScoreCalculator($pdo),
            GtdFollowupCadenceService::class => static fn(
                PDO $pdo,
                RecordMentionNoteService $noteService,
                PermissionGuard $guard,
            ): GtdFollowupCadenceService => new GtdFollowupCadenceService($pdo, null, $noteService, $guard),
            ProcessAnalyticsQueryService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): ProcessAnalyticsQueryService => new ProcessAnalyticsQueryService($pdo, null, null, $guard),
            EntityRegistryLookupService::class => static fn(PDO $pdo): EntityRegistryLookupService =>
                new EntityRegistryLookupService($pdo),
            RecordDuplicateDetectorService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): RecordDuplicateDetectorService => new RecordDuplicateDetectorService($pdo, $guard),
            UniversalRecordMergeService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): UniversalRecordMergeService => new UniversalRecordMergeService($pdo, $guard),
            SqlInventoryFieldRepository::class => static fn(PDO $pdo): SqlInventoryFieldRepository =>
                new SqlInventoryFieldRepository($pdo),
            InventoryFieldRepositoryInterface::class =>
                static fn(SqlInventoryFieldRepository $r): InventoryFieldRepositoryInterface => $r,
            SqlInventoryRecordRepository::class => static fn(PDO $pdo): SqlInventoryRecordRepository =>
                new SqlInventoryRecordRepository($pdo),
            InventoryRecordRepositoryInterface::class =>
                static fn(SqlInventoryRecordRepository $r): InventoryRecordRepositoryInterface => $r,
            InventorySchemaEngine::class => static fn(ContainerInterface $c): InventorySchemaEngine =>
                new InventorySchemaEngine(
                    $c->get(PDO::class),
                    $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class) : null
                ),
            InventoryApplicationService::class => static fn(
                InventoryFieldRepositoryInterface $repo,
                MetadataRepositoryInterface $meta,
                InventorySchemaEngine $schemaEngine,
                InventoryRecordRepositoryInterface $recRepo,
                PermissionGuard $guard,
                PDO $pdo,
            ): InventoryApplicationService => new InventoryApplicationService(
                $repo,
                $meta,
                $schemaEngine,
                $recRepo,
                $guard,
                $pdo
            ),
            SqlRecordSharedEmailRepository::class => static fn(PDO $pdo): SqlRecordSharedEmailRepository =>
                new SqlRecordSharedEmailRepository($pdo),
            RecordSharedEmailRepositoryInterface::class =>
                static fn(SqlRecordSharedEmailRepository $r): RecordSharedEmailRepositoryInterface => $r,
            SqlSharedEmailsAutocompleteRepository::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): SqlSharedEmailsAutocompleteRepository =>
                new SqlSharedEmailsAutocompleteRepository($pdo, null, $guard),
            SharedEmailsAutocompleteRepositoryInterface::class =>
                static fn(SqlSharedEmailsAutocompleteRepository $r): SharedEmailsAutocompleteRepositoryInterface => $r,
            SharedEmailsAutocompleteService::class =>
                static fn(SharedEmailsAutocompleteRepositoryInterface $r): SharedEmailsAutocompleteService =>
                    new SharedEmailsAutocompleteService($r),
            SqlSharingFieldPolicyRepository::class => static fn(PDO $pdo): SqlSharingFieldPolicyRepository =>
                new SqlSharingFieldPolicyRepository($pdo),
            SharingFieldPolicyRepositoryInterface::class =>
                static fn(SqlSharingFieldPolicyRepository $r): SharingFieldPolicyRepositoryInterface => $r,
            SharingFieldPolicyService::class => static fn(
                SharingFieldPolicyRepositoryInterface $r,
                ContainerInterface $c,
            ): SharingFieldPolicyService => new SharingFieldPolicyService(
                $r,
                $c->has(MetadataCacheInvalidatorInterface::class)
                    ? $c->get(MetadataCacheInvalidatorInterface::class) : null
            ),
        ];
    }
}
