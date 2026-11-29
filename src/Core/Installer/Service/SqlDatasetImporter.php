<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Domain\Exception\SqlDatasetImportException;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Service responsible for parsing and executing SQL datasets during system installation.
 *
 * Batches pure-DML files inside explicit transactions, enforces optional tier DML prefix isolation,
 * and releases cached SQL file strings immediately upon dataset import completion.
 */
class SqlDatasetImporter implements ResettableCacheInterface
{
    private const string SQL_GLOB_PATTERN = '/*.sql';
    private const string PROFILES_DIR = '/profiles/';
    private const int MAX_FILE_CACHE = 128;

    /** @var array<string, string> */
    private static array $cleanedFileCache = [];

    /** @var array<string, bool> */
    private array $executedSharedFiles = [];

    /** @var array<string, bool> */
    private array $executedSharedRaw = [];

    /** @var array<int, array<string, bool>> */
    private array $executedFilesByPdo = [];

    public function __construct(
        private readonly ?ModuleDatasetResolver $moduleDatasetResolver = null,
        private readonly ?InstallerLoggerInterface $logger = null
    ) {
    }

    public static function resetMemoryState(): void
    {
        self::$cleanedFileCache = [];
    }

    /**
     * Returns normalized paths of all SQL files already executed on the given PDO connection.
     *
     * @return array<string, bool>
     */
    public function getExecutedFilesForConnection(PDO $pdo): array
    {
        return $this->executedFilesByPdo[spl_object_id($pdo)] ?? [];
    }

    /** @param array<string, array<string, mixed>> $datasets */
    public function importDatasets(
        PDO $pdo, array $datasets, ?string $tablePrefix = null, bool $enforceTierIsolation = false
    ): void {
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($isMysql) {
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;');
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }
        try {
            foreach ($datasets as $datasetLabel => $config) {
                $guardPrefix = ($enforceTierIsolation && !empty($config['enforce_tier_prefix'])) ? $tablePrefix : null;
                $this->importSingleDataset($pdo, (string) $datasetLabel, $config, $tablePrefix, $guardPrefix);
            }
        } finally {
            self::$cleanedFileCache = [];
            if ($isMysql) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function buildDatasetMap(
        string $rootDir, string $profile, bool $withOptional, bool $withTest, bool $includeCoreSchema = true
    ): array {
        $datasets = [];
        if ($includeCoreSchema) {
            $coreFiles = array_values(array_filter(
                glob($rootDir . '/src/Core/*/Infrastructure/Sql/*schema*.sql') ?: [],
                'is_file'
            ));
            $datasets['Schema DDL'] = [
                'files' => $coreFiles,
                'dir' => $rootDir . '/database/sql/01_schema',
                'fallback' => $rootDir . '/database/sql/01_schema.sql',
                'apply_prefix' => false,
            ];
        }

        $this->appendModuleDatasets($rootDir, $profile, $datasets, $includeCoreSchema);
        $this->appendProfileDatasets($rootDir, $profile, $datasets);

        if ($withOptional && (is_dir($rootDir . '/database/sql/03_optional')
            || is_file($rootDir . '/database/sql/03_optional.sql'))
        ) {
            $datasets['Optional Data'] = [
                'dir' => $rootDir . '/database/sql/03_optional',
                'fallback' => $rootDir . '/database/sql/03_optional.sql',
            ];
        }

        if ($withTest) {
            $this->appendTestDatasets($rootDir, $profile, $datasets);
        }

        return $datasets;
    }

    /** @param array<string, array<string, mixed>> $datasets */
    private function appendModuleDatasets(
        string $rootDir, string $profile, array &$datasets, bool $includeCoreSchema = true
    ): void {
        $resolver = $this->moduleDatasetResolver ?? new ModuleDatasetResolver();
        $resolved = $resolver->resolveModuleDatasets($rootDir, $profile);
        $dedupShared = !$includeCoreSchema;

        if (!empty($resolved['schemas']) || !empty($resolved['synthesized_schemas'])) {
            $datasets['Domain Module Schemas (DDL)'] = [
                'files' => $resolved['schemas'], 'raw_statements' => $resolved['synthesized_schemas'],
                'dir' => '', 'fallback' => '', 'deduplicate_shared' => $dedupShared,
            ];
        }
        if ($includeCoreSchema && is_dir($rootDir . '/database/sql/02_system_core')) {
            $datasets['System Core Baseline Data'] = [
                'dir' => $rootDir . '/database/sql/02_system_core', 'fallback' => '', 'apply_prefix' => false,
            ];
        }
        if (!empty($resolved['metas']) || !empty($resolved['synthesized_metas'])) {
            $datasets['Domain Module Metadata & Seeds'] = [
                'files' => $resolved['metas'], 'raw_statements' => $resolved['synthesized_metas'],
                'dir' => '', 'fallback' => '', 'deduplicate_shared' => $dedupShared,
            ];
        }
        unset($resolved);
    }

    /** @param array<string, array<string, mixed>> $datasets */
    private function appendProfileDatasets(string $rootDir, string $profile, array &$datasets): void
    {
        $desc = TierRegistry::descriptor($profile, $rootDir);
        $canonical = $desc !== null ? $desc->name : (AppTier::tryFromProfile($profile)?->profileName() ?? $profile);
        $profileDir = $rootDir . self::PROFILES_DIR . $canonical . '/sql';
        if (!is_dir($profileDir) && $desc !== null && $desc->sqlDir !== '') {
            $extSqlDir = rtrim($rootDir, '/\\') . '/' . ltrim($desc->sqlDir, '/\\');
            if (is_dir($extSqlDir)) {
                $profileDir = $extSqlDir;
            }
        }
        if (!is_dir($profileDir)) {
            $altDir = $rootDir . self::PROFILES_DIR . $profile . '/sql';
            $profileDir = is_dir($altDir) ? $altDir : $rootDir . '/database/sql/profiles/' . $canonical;
        }

        if (is_dir($profileDir) && !empty(glob($profileDir . self::SQL_GLOB_PATTERN) ?: [])) {
            $datasets['Profile Data (' . $canonical . ')'] = [
                'dir' => $profileDir, 'fallback' => '',
                'enforce_tier_prefix' => true,
            ];
            return;
        }
        if ($desc !== null && $desc->isExtensionTier) {
            return;
        }

        $datasets['Required Baseline Data'] = [
            'dir' => $rootDir . '/database/sql/02_required',
            'fallback' => $rootDir . '/database/sql/02_required.sql',
        ];
    }

    /** @param array<string, array<string, mixed>> $datasets */
    private function appendTestDatasets(string $rootDir, string $profile, array &$datasets): void
    {
        $testDirs = [
            'Profile Test Data (' . $profile . ')' => $rootDir . '/database/test/' . $profile,
            'Profile Test Fixtures (' . $profile . ')' => $rootDir . self::PROFILES_DIR . $profile . '/test',
            'Developer Test Data' => $rootDir . '/database/sql/04_test',
        ];
        foreach ($testDirs as $label => $testDir) {
            if (is_dir($testDir) && !empty(glob($testDir . self::SQL_GLOB_PATTERN) ?: [])) {
                $datasets[$label] = [
                    'dir' => $testDir,
                    'fallback' => '',
                    'enforce_tier_prefix' => true,
                ];
            }
        }
    }

    /** @param array<string, mixed> $config */
    private function importSingleDataset(
        PDO $pdo, string $datasetLabel, array $config, ?string $tablePrefix = null, ?string $guardPrefix = null
    ): void {
        $filesToRun = $this->resolveFiles($config);
        /** @var list<string> $rawStatements */
        $rawStatements = (array) ($config['raw_statements'] ?? []);
        if ($filesToRun === [] && $rawStatements === []) {
            throw new SqlDatasetImportException("No SQL files or statements found for: {$datasetLabel}");
        }

        $prefixToApply = ($config['apply_prefix'] ?? false) ? $tablePrefix : null;
        $dedupShared = !empty($config['deduplicate_shared']) && $prefixToApply === null && $guardPrefix === null;
        $pdoId = spl_object_id($pdo);
        $totalCount = count($filesToRun) + count($rawStatements);
        $t0 = microtime(true);
        $this->logger?->info("Importing {$datasetLabel} ({$totalCount} items)...");
        echo "  -> Importing {$datasetLabel} ({$totalCount} items)... ";

        foreach ($filesToRun as $filePath) {
            $normPath = str_replace('\\', '/', $filePath);
            $execKey = $pdoId . ':' . $normPath;
            if ($dedupShared && isset($this->executedSharedFiles[$execKey])) {
                $this->executedFilesByPdo[$pdoId][$normPath] = true;
                continue;
            }
            $this->executeSqlFile($pdo, $filePath, $prefixToApply, $guardPrefix);
            $this->executedFilesByPdo[$pdoId][$normPath] = true;
            if ($prefixToApply === null && $guardPrefix === null) {
                $this->executedSharedFiles[$execKey] = true;
            }
        }
        $this->executeRawStatementsList(
            $pdo, $rawStatements, $datasetLabel, $prefixToApply, $guardPrefix, $dedupShared
        );
        printf("OK (%.2fs)\n", microtime(true) - $t0);
    }

    /** @param list<string> $rawStatements */
    private function executeRawStatementsList(
        PDO $pdo, array $rawStatements, string $datasetLabel, ?string $prefixToApply, ?string $guardPrefix, bool $dedup
    ): void {
        $pdoId = spl_object_id($pdo);
        $trackShared = $prefixToApply === null && $guardPrefix === null;
        foreach ($rawStatements as $rawSql) {
            $rawStr = (string) $rawSql;
            $rawKey = $pdoId . ':' . hash('sha256', $rawStr);
            if ($dedup && isset($this->executedSharedRaw[$rawKey])) {
                continue;
            }
            $this->executeCleanedSql(
                $pdo, trim(SqlStatementSplitter::cleanComments($rawStr)),
                "synthesized:{$datasetLabel}", $prefixToApply, $guardPrefix
            );
            if ($trackShared) {
                $this->executedSharedRaw[$rawKey] = true;
            }
        }
    }

    /** @param array<string, mixed> $config @return list<string> */
    private function resolveFiles(array $config): array
    {
        if (!empty($config['files']) && is_array($config['files'])) {
            return array_values($config['files']);
        }
        $filesToRun = [];
        if (!empty($config['dir']) && is_dir((string) $config['dir'])) {
            $globFiles = glob((string) $config['dir'] . self::SQL_GLOB_PATTERN);
            if ($globFiles !== false && $globFiles !== []) {
                natsort($globFiles);
                $filesToRun = array_values($globFiles);
            }
        }
        if ($filesToRun === [] && !empty($config['fallback']) && file_exists((string) $config['fallback'])) {
            $filesToRun = [(string) $config['fallback']];
        }

        return $filesToRun;
    }

    private function executeSqlFile(
        PDO $pdo, string $filePath, ?string $tablePrefix = null, ?string $guardPrefix = null
    ): void {
        $cacheKey = $filePath . ':' . InstallerFileSystemHelper::safeFileMtime($filePath);
        $cached = BoundedLruMap::get(self::$cleanedFileCache, $cacheKey);
        if (!is_string($cached)) {
            $cached = trim(SqlStatementSplitter::cleanComments((string) file_get_contents($filePath)));
            BoundedLruMap::put(self::$cleanedFileCache, $cacheKey, $cached, self::MAX_FILE_CACHE, self::class);
        }
        $this->executeCleanedSql($pdo, $cached, $filePath, $tablePrefix, $guardPrefix);
    }

    private function executeCleanedSql(
        PDO $pdo, string $cleanSql, string $sourceLabel, ?string $tablePrefix, ?string $guardPrefix
    ): void {
        if ($cleanSql === '') {
            return;
        }
        if ($tablePrefix !== null) {
            $cleanSql = (new SqlPrefixTransformerService())->transform($cleanSql, $tablePrefix);
        }
        $statements = SqlStatementSplitter::split($cleanSql);
        $t0 = microtime(true);
        $this->executeStatementsBatch($pdo, $statements, $sourceLabel, $guardPrefix);
        $this->logger?->logSqlExecution($sourceLabel, count($statements), microtime(true) - $t0);
    }

    /** @param list<string> $statements */
    private function executeStatementsBatch(
        PDO $pdo, array $statements, string $sourceLabel, ?string $guardPrefix = null
    ): void {
        if ($statements === []) {
            return;
        }
        $this->assertPrefixGuardOnBatch($statements, $guardPrefix, $sourceLabel);

        $canWrapTx = count($statements) > 1
            && !$pdo->inTransaction()
            && SqlStatementSplitter::isPureDmlBatch($statements);
        $startedTx = $canWrapTx && $pdo->beginTransaction();
        $stmtIndex = 0;

        try {
            foreach ($statements as $singleStmt) {
                $stmtIndex++;
                $stmtObj = $pdo->query($singleStmt);
                if ($stmtObj instanceof PDOStatement) {
                    $stmtObj->closeCursor();
                    unset($stmtObj);
                }
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (PDOException $e) {
            $this->handleBatchExecutionFailure($e, $startedTx, $pdo, $sourceLabel, $stmtIndex, $singleStmt ?? '');
        }
    }

    /** @param list<string> $statements */
    private function assertPrefixGuardOnBatch(array $statements, ?string $guardPrefix, string $sourceLabel): void
    {
        if ($guardPrefix === null) {
            return;
        }
        $shortName = basename($sourceLabel);
        foreach ($statements as $stmtSql) {
            TierDmlPrefixGuard::assertAllowed($stmtSql, $guardPrefix, $shortName);
        }
    }

    private function handleBatchExecutionFailure(
        PDOException $e, bool $startedTx, PDO $pdo, string $sourceLabel, int $stmtIndex, string $failedStatement,
    ): never {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $shortSource = str_starts_with($sourceLabel, 'synthesized:')
            ? substr($sourceLabel, 12)
            : basename($sourceLabel);
        $this->logger?->error(
            "SQL failed in {$shortSource} on statement #{$stmtIndex}: " . $e->getMessage(),
            ['statement' => $failedStatement, 'source' => $sourceLabel, 'index' => $stmtIndex]
        );
        echo "\nFailed in {$shortSource} on statement:\n" . $failedStatement . "\n";
        throw $e;
    }

    public static function cleanDirectory(string $target): void
    {
        InstallerFileSystemHelper::cleanDirectory($target);
    }

    public static function setPermissionsRecursive(string $target): void
    {
        InstallerFileSystemHelper::setPermissionsRecursive($target);
    }
}
