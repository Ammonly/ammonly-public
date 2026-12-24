<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Audit\Application\Service\AuditIntegrityService;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Sync\Vault\Application\Policy\OnDemandAuditRedactionPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Concrete PDO implementation of AuditRepositoryInterface with NIST SP 800-53 AU-3/AU-9
 * atomic hash chaining, strict tier prefix validation, and OWASP ASVS V7.1 data masking.
 */
final class SqlAuditRepository implements AuditRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_PREFIX_CACHE = 256;

    private readonly AuditDataSanitizer $sanitizer;
    private readonly AuditIntegrityService $integrityService;
    private readonly SqlAuditTimelineReader $timelineReader;
    private readonly SqlAuditChainHelper $chainHelper;
    private readonly string $prefix;

    /** @var array<string, string> Bounded cache of resolved module table prefixes. */
    private static array $modulePrefixCache = [];
    /** @var array<string, string> Sequential hash cache active only within explicit batch scopes. */
    private static array $batchLatestHashes = [];
    private static int $batchChainDepth = 0;

    public function getPdo(): PDO { return $this->pdo; }

    public function __construct(
        private readonly PDO $pdo,
        ?string $prefix = null,
        ?AuditDataSanitizer $sanitizer = null,
        ?AuditIntegrityService $integrityService = null,
        private readonly ?EngineSettings $settings = null,
        ?SqlAuditTimelineReader $timelineReader = null,
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $this->prefix = SqlAuditChainHelper::assertValidTierPrefix($resolvedPrefix);
        $this->sanitizer = $sanitizer ?? new AuditDataSanitizer();
        $this->integrityService = $integrityService ?? new AuditIntegrityService($pdo, prefix: $this->prefix);
        $this->timelineReader = $timelineReader ?? new SqlAuditTimelineReader($this->pdo, $this->sanitizer);
        $this->chainHelper = new SqlAuditChainHelper($this->pdo, $this->sanitizer, $this->integrityService);
    }

    public static function beginBatchHashChain(): void
    {
        self::$batchChainDepth++;
        RuntimeMemoryRegistry::register(self::class);
    }

    public static function endBatchHashChain(): void
    {
        if (self::$batchChainDepth > 0) {
            self::$batchChainDepth--;
        }
        if (self::$batchChainDepth === 0) {
            self::$batchLatestHashes = [];
        }
    }

    public static function resetMemoryState(): void
    {
        self::$modulePrefixCache = [];
        self::$batchLatestHashes = [];
        self::$batchChainDepth = 0;
    }

    public static function resetPrefixCache(): void
    {
        self::$modulePrefixCache = [];
    }

    /** Resolves the database table prefix for the target module with bounded PDO-scoped caching. */
    public function resolveTablePrefix(string $moduleName): string
    {
        $cleanName = strtolower(trim($moduleName));
        $explicit = $this->resolveExplicitDotPrefix($cleanName);
        if ($explicit !== null) {
            return $explicit;
        }
        if (
            $this->prefix !== AppTier::PREFIX_PANEL
            && \App\Core\Tier\Domain\Service\TierRegistry::isValidPrefix($this->prefix)
        ) {
            return $this->prefix;
        }

        $cacheKey = spl_object_id($this->pdo) . ':' . $this->prefix . ':' . $cleanName;
        if (!isset(self::$modulePrefixCache[$cacheKey])) {
            $resolved = $this->fallbackAuditPrefix($this->queryModuleTablePrefix($cleanName));
            BoundedLruMap::put(self::$modulePrefixCache, $cacheKey, $resolved, self::MAX_PREFIX_CACHE, self::class);
        }

        return self::$modulePrefixCache[$cacheKey];
    }

    public function logCreate(string $moduleName, int $recordId, array $payload, PermissionContext $context): void
    {
        if (OnDemandAuditRedactionPolicy::shouldSkipAuditWrite()) {
            return;
        }
        $this->persistSnapshotAudit('logs_audit_create_records', 'payload', $moduleName, $recordId, $payload, $context);
    }

    public function logRead(string $moduleName, ?int $recordId, ?array $filters, PermissionContext $context): void
    {
        if (
            OnDemandAuditRedactionPolicy::shouldSkipAuditWrite()
            || ($this->settings !== null && !$this->settings->isAuditReadEnabled())
        ) {
            return;
        }
        $pfx = SqlAuditChainHelper::assertValidTierPrefix($this->resolveTablePrefix($moduleName));
        $safeFilters = OnDemandAuditRedactionPolicy::redactReadFiltersIfOnDemand(
            $this->pdo,
            $pfx,
            $moduleName,
            $filters
        );
        $safeTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_read_records');
        $sql = "INSERT INTO {$safeTable} "
            . '(`module_name`, `record_id`, `filter_json`, `actor_id`, `actor_tier_id`, `ip_address`, `request_id`) '
            . 'VALUES (:module_name, :record_id, :filter_json, :actor_id, :actor_tier_id, :ip_address, :request_id)';
        $filterJson = $safeFilters !== null ? (string) json_encode($safeFilters, JSON_UNESCAPED_UNICODE) : null;
        $this->executeSafe($sql, [
            ':module_name'   => $moduleName,
            ':record_id'     => $recordId,
            ':filter_json'   => $filterJson,
            ':actor_id'      => $context->getAuditActorUserId(),
            ':actor_tier_id' => $context->getAuditActorTierId(),
            ':ip_address'    => $context->actorIp,
            ':request_id'    => $context->requestId,
        ]);
    }

    public function logUpdate(string $moduleName, int $recordId, array $diff, PermissionContext $context): void
    {
        if ($diff === [] || OnDemandAuditRedactionPolicy::shouldSkipAuditWrite()) {
            return;
        }
        $pfx = SqlAuditChainHelper::assertValidTierPrefix($this->resolveTablePrefix($moduleName));
        $effectiveDiff = OnDemandAuditRedactionPolicy::redactUpdateDiffIfOnDemand($this->pdo, $pfx, $moduleName, $diff);
        $safeTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_update_records');

        $newHash = $this->chainHelper->runAtomicChainWrite(function () use (
            $safeTable,
            $pfx,
            $moduleName,
            $recordId,
            $effectiveDiff,
            $context
        ): ?string {
            $runningHash = $this->resolveLatestHashLocked('logs_audit_update_records', $pfx);
            [$rowPlaceholders, $params, $i] = [[], [], 0];
            foreach ($effectiveDiff as $fieldKey => $change) {
                $row = $this->chainHelper->buildUpdateAuditRow(
                    $moduleName, $recordId, $fieldKey, $change, $context, $i, $runningHash
                );
                if ($row === null) {
                    continue;
                }
                $rowPlaceholders[] = $row[0];
                $params = array_merge($params, $row[1]);
                $runningHash = $row[2];
                $i++;
            }
            if ($rowPlaceholders === []) {
                return null;
            }

            $sql = "INSERT INTO {$safeTable} "
                . '(`module_name`, `record_id`, `field_key`, `old_value`, `new_value`, `actor_id`,'
                . ' `actor_tier_id`, `ip_address`, `request_id`, `prev_hash`, `record_hash`) VALUES '
                . implode(', ', $rowPlaceholders);
            $this->executeStrict($sql, $params);

            return $runningHash;
        }, $pfx . 'logs_audit_update_records');

        if ($newHash !== null) {
            $this->rememberBatchHash('logs_audit_update_records', $pfx, $newHash);
        }
    }

    public function logDelete(string $moduleName, int $recordId, array $snapshot, PermissionContext $context): void
    {
        if (OnDemandAuditRedactionPolicy::shouldSkipAuditWrite()) {
            return;
        }
        $this->persistSnapshotAudit(
            'logs_audit_delete_records', 'snapshot', $moduleName, $recordId, $snapshot, $context
        );
    }

    /**
     * @param list<string>|null $readableFieldKeys
     * @return list<array<string, mixed>>
     */
    public function getTimeline(
        string $moduleName,
        int $recordId,
        ?array $readableFieldKeys = null,
        bool $includeActorIp = true,
    ): array {
        $pfx = SqlAuditChainHelper::assertValidTierPrefix($this->resolveTablePrefix($moduleName));
        $bareModule = str_contains($moduleName, '.') ? explode('.', $moduleName, 2)[1] : $moduleName;

        return $this->timelineReader->getTimeline(
            $bareModule, $recordId, $pfx, 500, $readableFieldKeys, $includeActorIp
        );
    }

    /**
     * @param list<string>|null $readableFieldKeys
     * @return array{events: list<array<string, mixed>>, total_count: int}
     */
    public function getTimelinePage(
        string $moduleName,
        int $recordId,
        int $page = 1,
        int $limit = 20,
        ?array $readableFieldKeys = null,
        bool $includeActorIp = true,
    ): array {
        $pfx = SqlAuditChainHelper::assertValidTierPrefix($this->resolveTablePrefix($moduleName));
        $bareModule = str_contains($moduleName, '.') ? explode('.', $moduleName, 2)[1] : $moduleName;

        return $this->timelineReader->getTimelinePage(
            $bareModule, $recordId, $pfx, $page, $limit, $readableFieldKeys, $includeActorIp
        );
    }

    private function resolveExplicitDotPrefix(string $cleanName): ?string
    {
        if (!str_contains($cleanName, '.')) {
            return null;
        }
        $explicitTier = AppTier::tryFromProfile(explode('.', $cleanName, 2)[0]);

        return $explicitTier !== null ? $this->fallbackAuditPrefix($explicitTier->prefix()) : null;
    }

    private function fallbackAuditPrefix(string $candidate): string
    {
        $validCandidate = SqlAuditChainHelper::assertValidTierPrefix($candidate);

        return (!$this->auditTableExists("{$validCandidate}logs_audit_create_records")
            && $this->auditTableExists("{$this->prefix}logs_audit_create_records"))
            ? $this->prefix
            : $validCandidate;
    }

    private function auditTableExists(string $tableName): bool
    {
        $exists = false;
        if (SqlIdentifierValidator::isValid($tableName)) {
            try {
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $stmt = $this->pdo->query("SELECT 1 FROM {$safeTable} LIMIT 1");
                if ($stmt !== false) {
                    $stmt->closeCursor();
                    $exists = true;
                }
            } catch (\Exception) {
                $exists = false;
            }
        }

        return $exists;
    }

    private function queryModuleTablePrefix(string $cleanName): string
    {
        try {
            $modTable = SqlIdentifierValidator::quote($this->prefix . 'core_module_records');
            $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `name` = :name LIMIT 1");
            $stmt->execute([':name' => $cleanName]);
            $tableName = $stmt->fetchColumn();
            $stmt->closeCursor();
            $extracted = is_string($tableName) ? TierRegistry::extractTablePrefix($tableName) : null;
            if ($extracted !== null) {
                return $extracted;
            }
        } catch (\Exception) {
            $tableName = null;
        }

        $defaultTier = AppTier::tryFromPrefix($this->prefix) ?? AppTier::from('panel');

        return (new TierPrefixResolver($defaultTier, $this->pdo))->resolvePrefix($cleanName);
    }

    /** @param array<string, mixed> $data */
    private function persistSnapshotAudit(
        string $tableName,
        string $columnName,
        string $moduleName,
        int $recordId,
        array $data,
        PermissionContext $context
    ): void {
        $pfx = SqlAuditChainHelper::assertValidTierPrefix($this->resolveTablePrefix($moduleName));
        $effectiveData = OnDemandAuditRedactionPolicy::redactSnapshotIfOnDemand($this->pdo, $pfx, $moduleName, $data);
        $safeTable = SqlIdentifierValidator::quote($pfx . $tableName);
        $safeCol = SqlIdentifierValidator::quote($columnName);
        $json = (string) json_encode($this->sanitizer->sanitize($effectiveData), JSON_UNESCAPED_UNICODE);

        $newHash = $this->chainHelper->runAtomicChainWrite(function () use (
            $tableName, $pfx, $safeTable, $safeCol, $columnName, $moduleName, $recordId, $json, $context
        ): string {
            $prevHash = $this->resolveLatestHashLocked($tableName, $pfx);
            $actorUid = $context->getAuditActorUserId();
            $recordHash = $this->integrityService->computeRecordHash(
                $prevHash, $moduleName, $recordId, $json, $actorUid, $context->actorIp, $context->requestId
            );
            $sql = "INSERT INTO {$safeTable} "
                . "(`module_name`, `record_id`, {$safeCol}, `actor_id`, `actor_tier_id`, `ip_address`,"
                . ' `request_id`, `prev_hash`, `record_hash`) '
                . "VALUES (:module_name, :record_id, :{$columnName}, :actor_id, :actor_tier_id, :ip_address,"
                . ' :request_id, :prev_hash, :record_hash)';
            $this->executeStrict($sql, [
                ':module_name' => $moduleName, ':record_id' => $recordId, ':' . $columnName => $json,
                ':actor_id' => $actorUid, ':actor_tier_id' => $context->getAuditActorTierId(),
                ':ip_address' => $context->actorIp, ':request_id' => $context->requestId,
                ':prev_hash' => $prevHash, ':record_hash' => $recordHash,
            ]);
            return $recordHash;
        }, $pfx . $tableName);

        if ($newHash !== null) {
            $this->rememberBatchHash($tableName, $pfx, $newHash);
        }
    }

    private function resolveLatestHashLocked(string $tableName, string $pfx): string
    {
        if (self::$batchChainDepth > 0) {
            $batchKey = spl_object_id($this->pdo) . ':' . $pfx . ':' . $tableName;
            if (isset(self::$batchLatestHashes[$batchKey])) {
                return self::$batchLatestHashes[$batchKey];
            }
            $latest = $this->chainHelper->fetchLatestHashForUpdate($tableName, $pfx);
            self::$batchLatestHashes[$batchKey] = $latest;
            return $latest;
        }

        return $this->chainHelper->fetchLatestHashForUpdate($tableName, $pfx);
    }

    private function rememberBatchHash(string $tableName, string $pfx, string $recordHash): void
    {
        if (self::$batchChainDepth > 0) {
            self::$batchLatestHashes[spl_object_id($this->pdo) . ':' . $pfx . ':' . $tableName] = $recordHash;
        }
    }

    /** @param array<string, mixed> $params */
    private function executeStrict(string $sql, array $params): void
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $stmt->closeCursor();
    }

    /** @param array<string, mixed> $params */
    private function executeSafe(string $sql, array $params): void
    {
        try {
            $this->executeStrict($sql, $params);
        } catch (\PDOException $e) {
            error_log($e->getMessage());
        }
    }
}
