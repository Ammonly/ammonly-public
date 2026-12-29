<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\AvatarCatalogService;
use App\Core\Engine\Application\Service\AvatarUploadService;
use App\Core\Engine\Application\Service\LiveDuplicateCheckService;
use App\Core\Engine\Application\Service\RecordDuplicateDetectorService;
use App\Core\Engine\Application\Service\SuspectedDuplicatesReportService;
use App\Core\Engine\Application\Service\SharedEmailsAutocompleteService;
use App\Core\Engine\Application\Service\UniversalRecordMergeService;
use App\Core\Engine\Presentation\Api\AvatarApiController;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\EntityRegistryAndDuplicateApiController;
use App\Core\Engine\Presentation\Api\FilterSaveFromColumnsApiController;
use App\Core\Engine\Presentation\Api\ProcessAnalyticsApiController;
use App\Core\Engine\Presentation\Api\RecordActivityApiController;
use App\Core\Engine\Presentation\Api\RecordPasswordApiController;
use App\Core\Engine\Presentation\Api\SharedEmailsAutocompleteApiController;
use App\Core\Engine\Presentation\Api\TagValuesApiController;
use App\Core\Engine\Application\Service\UniversalRecordSecurityPolicy;
use App\Core\Engine\Infrastructure\Repository\SqlUserSavedFilterWriter;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlUiTypeCatalogLoader;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Core\RecordView\Application\Service\RecordViewBlockCustomizationService;
use App\Core\RecordView\Presentation\Api\RecordViewBlockPreferencesApiController;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Modules\Panel\Automation\Integrations\Application\Service\EntityRegistryLookupService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Infrastructure factory constructing PDO-backed Central Engine sub-controllers and UIType catalogs
 * so Presentation route groups remain completely free of raw PDO and SQL repository calls.
 *
 * @package App\Core\Api\Factory
 */
final readonly class EngineSubControllerFactory
{
    public static function createPasswordApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        mixed $session = null,
    ): RecordPasswordApiController {
        $resolvedSession = $session instanceof SessionInterface ? $session : null;

        return new RecordPasswordApiController(
            $factory,
            self::extractPdo($engineApi),
            null,
            null,
            null,
            $guard,
            $resolvedSession
        );
    }

    public static function createAvatarApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): AvatarApiController {
        $publicDir = dirname(__DIR__, 4) . '/public';
        $psrFactory = $factory instanceof Psr17Factory ? $factory : new Psr17Factory();

        $crud = $engineApi?->getCrudService();
        $metadataRepo = null;
        if ($crud !== null) {
            try {
                $metadataRepo = $crud->getMetadataRepository();
            } catch (\UnexpectedValueException) {
                $metadataRepo = null;
            }
        }

        return new AvatarApiController(
            new AvatarCatalogService($publicDir, self::extractPdo($engineApi)),
            new AvatarUploadService($publicDir),
            $psrFactory,
            $guard,
            metadataRepo: $metadataRepo,
            crudService: $crud,
        );
    }

    public static function createTagValuesApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?TagValuesApiController {
        $pdo = self::extractPdo($engineApi);
        if ($pdo === null) {
            return null;
        }
        $psrFactory = $factory instanceof Psr17Factory ? $factory : new Psr17Factory();

        return new TagValuesApiController($pdo, $psrFactory, null, null, $guard);
    }

    public static function createSharedEmailsApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): SharedEmailsAutocompleteApiController {
        return new SharedEmailsAutocompleteApiController(
            SharedEmailsAutocompleteService::fromPdo(self::extractPdo($engineApi)),
            $factory,
            $guard
        );
    }

    public static function createFilterSaveFromColumnsApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?FilterSaveFromColumnsApiController {
        $pdo = self::extractPdo($engineApi);
        if ($pdo === null || $engineApi === null) {
            return null;
        }
        try {
            $metaRepo = $engineApi->getCrudService()->getMetadataRepository();
        } catch (Exception $e) {
            error_log('[EngineSubControllerFactory] MetadataRepository unavailable: ' . $e->getMessage());
            return null;
        }

        return new FilterSaveFromColumnsApiController(
            $metaRepo,
            new SqlUserSavedFilterWriter($pdo),
            $factory,
            $guard,
            $guard !== null ? new UniversalRecordSecurityPolicy($guard) : null
        );
    }

    /**
     * Loads and hydrates active UIType definitions via Infrastructure SQL loader.
     *
     * @return list<array<string, mixed>>
     */
    public static function loadUiTypeCatalog(?CentralEngineApiController $engineApi): array
    {
        return SqlUiTypeCatalogLoader::loadAndHydrate(self::extractPdo($engineApi));
    }

    public static function createProcessAnalyticsApi(
        ?CentralEngineApiController $engineApi,
        string $prefix,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ProcessAnalyticsApiController {
        $service = new ProcessAnalyticsQueryService(self::extractPdo($engineApi), $prefix, null, $guard);

        return new ProcessAnalyticsApiController($service, $factory, $guard);
    }

    public static function createRecordActivityApi(
        ?CentralEngineApiController $engineApi,
        string $prefix,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): RecordActivityApiController {
        $pdo = self::extractPdo($engineApi);
        $noteService = new RecordMentionNoteService($pdo, $prefix, $guard);

        return new RecordActivityApiController(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $noteService,
            new RecordHealthScoreCalculator($pdo, $prefix),
            new GtdFollowupCadenceService($pdo, $prefix, $noteService, $guard),
            $factory,
            $guard
        );
    }

    public static function createRegistryDuplicateApi(
        ?CentralEngineApiController $engineApi,
        string $prefix,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): EntityRegistryAndDuplicateApiController {
        $pdo = self::extractPdo($engineApi);

        $liveDup = new LiveDuplicateCheckService($pdo, $guard, $prefix);

        return new EntityRegistryAndDuplicateApiController(
            new EntityRegistryLookupService($pdo, null, null, null, $prefix),
            new RecordDuplicateDetectorService($pdo, $guard, $prefix),
            $pdo !== null ? new UniversalRecordMergeService($pdo, $guard) : null,
            $factory,
            $guard,
            null,
            $liveDup,
            60,
            new SuspectedDuplicatesReportService($pdo, $guard, $prefix, $liveDup),
        );
    }

    public static function createRecordViewBlockPreferencesApi(
        ?CentralEngineApiController $engineApi,
        string $prefix,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): RecordViewBlockPreferencesApiController {
        $service = new RecordViewBlockCustomizationService(self::extractPdo($engineApi), $guard, $prefix);

        return new RecordViewBlockPreferencesApiController($service, $factory);
    }

    public static function extractPdo(?CentralEngineApiController $engineApi): ?PDO
    {
        $pdo = null;
        if ($engineApi !== null) {
            $ref = new \ReflectionObject($engineApi);
            $ready = $ref->hasProperty('crudService') && $ref->getProperty('crudService')->isInitialized($engineApi);
            if ($ready) {
                try {
                    $pdo = $engineApi->getPdo();
                } catch (Exception $e) {
                    error_log('[EngineSubControllerFactory] PDO extraction error: ' . $e->getMessage());
                }
            }
        }

        return $pdo;
    }
}
