<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Engine\Application\Navigation\RecordNavigationService;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\UniversalCrudCollaborators;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Event\SystemEventDispatcher;

use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Yiisoft\Cache\Cache;
use Yiisoft\Cache\NullCache;

/**
 * REST API Baseline Data Seeder Service for System Installation.
 *
 * Seeds required business CRUD records through Central Engine REST API controller,
 * validating field metadata constraints and confirming automatic audit log creation.
 *
 * @package App\Core\Installer
 */
final readonly class ApiSeederService
{
    /** @var string JSON Content-Type header. */
    private const string HEADER_JSON = 'application/json';

    private string $prefix;
    public string $profile;

    /**
     * ApiSeederService constructor.
     *
     * @param CentralEngineApiController                          $engineApi    Central CRUD API Controller.
     * @param ServerRequestFactoryInterface&StreamFactoryInterface $psr17Factory PSR-17 Request & Stream factory.
     * @param PDO                                                 $pdo          Database connection instance.
     * @param string|null                                         $prefix          Database table prefix.
     * @param string|null                                         $profile         Application profile.
     * @param array<string, list<array<string, mixed>>>           $seedDefinitions Custom seed definitions.
     */
    public function __construct(
        private CentralEngineApiController $engineApi,
        private ServerRequestFactoryInterface&StreamFactoryInterface $psr17Factory,
        private PDO $pdo,
        ?string $prefix = null,
        ?string $profile = null,
        private array $seedDefinitions = []
    ) {
        $rawPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix, 'table_prefix');
        $this->profile = $profile ?? (new TierPrefixResolver())->resolveTier()->profileName();
    }

    /**
     * Returns wired CentralEngineApiController instance.
     */
    public function getEngineApi(): CentralEngineApiController
    {
        return $this->engineApi;
    }

    /**
     * Factory method creating a fully wired ApiSeederService instance.
     *
     * @param PDO                                       $pdo             Database PDO connection.
     * @param string|null                               $prefix          Database table prefix.
     * @param string|null                               $profile         Installation profile ('admin' or 'user').
     * @param array<string, list<array<string, mixed>>> $seedDefinitions Custom seed definitions.
     * @return self Configured ApiSeederService.
     */
    public static function create(
        PDO $pdo,
        ?string $prefix = null,
        ?string $profile = null,
        array $seedDefinitions = []
    ): self {
        $resolvedPrefix = SqlIdentifierValidator::assertIdentifier(
            $prefix ?? (new TierPrefixResolver())->resolvePrefix(),
            'table_prefix'
        );
        $psr17 = new Psr17Factory();
        $metaRepo = new SqlMetadataRepository($pdo, null, null, null, $resolvedPrefix);
        $accessRepo = new SqlAccessRepository($pdo, null, null, $resolvedPrefix);
        $profileRepo = new SqlProfilePermissionRepository($pdo, null, null, $resolvedPrefix);
        $guard = new PermissionGuard($accessRepo, $profileRepo);
        $queryBuilder = new UniversalQueryBuilder($pdo, new RelationResolver($pdo));
        $persistence = new UniversalPersistenceManager($pdo, null, $resolvedPrefix);
        $transformers = DefaultTransformersFactory::createPipeline();
        $validator = new UniversalValidationEngine($pdo);
        $auditRepo = new SqlAuditRepository($pdo, $resolvedPrefix);
        $engineSettings = new EngineSettings($pdo, $resolvedPrefix);
        $eventDispatcher = new SystemEventDispatcher($auditRepo, $engineSettings);
        $navService = new RecordNavigationService($metaRepo, $guard, $queryBuilder, new Cache(new NullCache()));

        $prefixRepo = new SqlPrefixRepository($pdo, $resolvedPrefix);
        $prefixGenerator = new PrefixGeneratorService($prefixRepo);
        $hookDeps = [
            PDO::class => $pdo,
            \App\Core\Engine\Domain\Repository\MetadataRepositoryInterface::class => $metaRepo,
            PermissionGuard::class => $guard,
            \Psr\EventDispatcher\EventDispatcherInterface::class => $eventDispatcher,
        ];
        $lifecycleHooks = new \App\Core\Engine\Application\Service\RecordLifecycleHookRegistry(
            stateLockGuard: new \App\Core\Api\Application\Security\BusinessRecordStateLockGuard($pdo, $resolvedPrefix),
            metadata: $metaRepo,
            permissionGuard: $guard,
            initialHooks: \App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator::resolveListFromBasePath(
                dirname(__DIR__, 3),
                $profile,
                \App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY,
                $hookDeps
            )
        );

        $collaborators = (new UniversalCrudCollaborators(
            $eventDispatcher,
            $navService,
            $auditRepo,
            null,
            $prefixGenerator,
            $lifecycleHooks
        ))->withSystemLevelResolver(
            new \App\Core\Engine\Application\Service\SystemLevelResolver($pdo, $resolvedPrefix)
        )->withLifecycleHookRegistry($lifecycleHooks);

        $crudService = new UniversalCrudService(
            $metaRepo,
            $guard,
            $queryBuilder,
            $persistence,
            $transformers,
            $validator,
            $collaborators
        );
        $relationMm = new \App\Core\Engine\Application\Service\RelationMmManager($metaRepo, $pdo, null, null, $guard);
        $engineApi = new CentralEngineApiController($crudService, $psr17, relationMmManager: $relationMm);

        return new self($engineApi, $psr17, $pdo, $resolvedPrefix, $profile, $seedDefinitions);
    }

    /**
     * Executes seeding of all baseline modules via Central Engine REST API.
     *
     * @param PermissionContext $context Superuser execution security context.
     * @return array<string, array{module: string, count: int, ids: list<int>, audit_verified: int}>
     *
     * @throws RuntimeException If API creation or audit verification fails.
     */
    public function seedAll(PermissionContext $context): array
    {
        $definitions = $this->getSeedDefinitions();
        $summary = [];

        foreach ($definitions as $moduleName => $records) {
            $table = SqlIdentifierValidator::quote($this->prefix . 'core_module_records');
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE `name` = :mod AND `is_active` = 1"
            );
            $stmt->execute([':mod' => $moduleName]);
            $activeCount = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($activeCount === 0) {
                continue;
            }
            $summary[$moduleName] = $this->seedModule($moduleName, $records, $context);
        }

        return $summary;
    }

    /**
     * Seeds records for a specific CRUD module through Central Engine API.
     *
     * @param string                     $moduleName Module machine name.
     * @param list<array<string, mixed>> $records    List of record data payloads.
     * @param PermissionContext          $context    Superuser security context.
     * @return array{module: string, count: int, ids: list<int>, audit_verified: int}
     *
     * @throws RuntimeException If record creation or audit verification fails.
     */
    public function seedModule(string $moduleName, array $records, PermissionContext $context): array
    {
        $createdIds = [];
        $auditCount = 0;

        foreach ($records as $recordData) {
            $recordId = $this->dispatchCreateRequest($moduleName, $recordData, $context);
            $createdIds[] = $recordId;

            if ($this->hasAuditLog($moduleName, $recordId)) {
                $auditCount++;
            }
        }

        return [
            'module'         => $moduleName,
            'count'          => count($createdIds),
            'ids'            => $createdIds,
            'audit_verified' => $auditCount,
        ];
    }

    /**
     * Returns the catalog of default baseline records to seed via REST API.
     *
     * @return array<string, list<array<string, mixed>>> Module record definitions.
     */
    public function getSeedDefinitions(): array
    {
        return $this->seedDefinitions;
    }


    /**
     * Checks if a creation audit entry exists in database for specified record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Entity primary key ID.
     * @return bool True if audit record is confirmed.
     */
    public function hasAuditLog(string $moduleName, int $recordId): bool
    {
        $table = SqlIdentifierValidator::quote($this->prefix . 'logs_audit_create_records');
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE `module_name` = :mod AND `record_id` = :id"
        );
        $stmt->execute([':mod' => $moduleName, ':id' => $recordId]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $count > 0;
    }

    /**
     * Builds PSR-7 POST request, dispatches it to API controller and extracts new ID.
     *
     * @param string               $moduleName Module machine name.
     * @param array<string, mixed> $payload    Record data payload.
     * @param PermissionContext    $context    Security context.
     * @return int Created record ID.
     *
     * @throws InstallerException On non-201 response or invalid JSON.
     */
    private function dispatchCreateRequest(
        string $moduleName,
        array $payload,
        PermissionContext $context
    ): int {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $body = $this->psr17Factory->createStream($json);
        $request = $this->psr17Factory->createServerRequest('POST', '/api/v1/engine/' . $moduleName)
            ->withHeader('Content-Type', self::HEADER_JSON)
            ->withBody($body);

        $response = $this->engineApi->actionCreate($request, $moduleName, $context);
        $body->close();
        unset($json, $body, $request);

        return $this->parseResponseRecordId($response, $moduleName);
    }

    /**
     * Parses HTTP response and validates 201 status with record ID.
     *
     * @param ResponseInterface $response   HTTP response.
     * @param string            $moduleName Module name for error messages.
     * @return int Extracted record ID.
     *
     * @throws InstallerException If status code is not 201 or data ID is missing.
     */
    private function parseResponseRecordId(ResponseInterface $response, string $moduleName): int
    {
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if ($status !== 201) {
            throw new InstallerException(
                "API Seeder failed for module '{$moduleName}' with HTTP {$status}: {$raw}"
            );
        }

        $decoded = json_decode($raw, true);
        $recordId = (int) ($decoded['data']['id'] ?? 0);

        if ($recordId <= 0) {
            throw new InstallerException(
                "API Seeder received invalid record ID for module '{$moduleName}': {$raw}"
            );
        }

        return $recordId;
    }
}
