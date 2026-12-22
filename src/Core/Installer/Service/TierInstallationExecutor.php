<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Cron\Application\Service\CronRunner;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\MetadataCompilerService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Application\Service\ModuleWidgetAutoInstaller;
use App\Core\Installer\ApiSeederService;
use App\Core\Installer\Dto\TierInstallContext;
use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Installer\InstallerException;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Shared\Infrastructure\Config\InstanceConfigWriter;
use Exception;
use PDO;

/** Service executing technical installation pipeline for a single platform architectural tier. */
final class TierInstallationExecutor implements TierInstallationExecutorInterface
{
    private ?PDO $cachedPdo = null;
    private string $cachedDsnKey = '';

    public function __construct(
        private readonly string $rootDir,
        private readonly InitialUserInputResolver $userInputResolver = new InitialUserInputResolver(),
        ?InstallerConfigFileGenerator $configGenerator = null,
        private readonly InitialUserProvisioner $provisioner = new InitialUserProvisioner(),
        private readonly InstallerCredentialEncryptor $credentialEncryptor = new InstallerCredentialEncryptor()
    ) {
        unset($configGenerator);
    }

    public function installTier(int $tierIndex, TierInstallDefinition $tierDef, TierInstallContext $context): PDO
    {
        $options = $context->options;
        $config = $context->config;
        $dbConfig = $context->dbConfig;
        $profile = $tierDef->name;
        $rawPrefix = isset($options['table-prefix']) ? (string) $options['table-prefix'] : $tierDef->prefix;
        $prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix, 'table_prefix');
        $userOptions = $this->resolveUserOptions($options, $config, $profile, $context->allTierDefs);
        $dbname = $this->resolveDbName($options, $dbConfig);

        echo "\n==================================================\n"
            . '    Ammonly Database Installer [Tier: ' . $tierDef->label . " ({$prefix})]\n"
            . "==================================================\n\n";

        $pdo = $this->prepareDatabaseConnection($dbConfig, $dbname, $tierIndex === 0, $options);
        if (!in_array($profile, ['panel', 'helpdesk', 'crm', 'shop'], true)) {
            (new DeclarativeSchemaSynchronizer($pdo, $this->rootDir))->fix([$prefix]);
        }
        $this->importDatasets($context->datasetImporter, $pdo, $profile, $prefix, $options, $tierIndex === 0);
        $executedSql = $context->datasetImporter->getExecutedFilesForConnection($pdo);
        ModuleAutoRegistrar::install($pdo, $this->rootDir, $profile, 1, $prefix, $executedSql);
        (new ExtensionRecordInstallerService($this->rootDir))->installForTier($pdo, $profile, $prefix, $options);
        ModuleWidgetAutoInstaller::install($pdo, $this->rootDir, $profile, $prefix);
        if (empty($options['_defer_physical_sync'])) {
            TierPhysicalTableSynchronizer::synchronize($pdo);
            (new SearchIndexOptimizer($pdo))->synchronizeAllGlobalSearchIndexes($prefix);
        }
        ModuleAssetPublisher::publishAll($this->rootDir, $profile);
        (new InstanceConfigWriter())->ensureSecurityAppKey($this->rootDir, AppSecretKeyResolver::resolveMasterKey());
        echo $this->provisioner->formatSummary(
            $this->provisioner->provision($pdo, $profile, $userOptions, $context->allTierDefs)
        );
        (new SystemTokenAndSettingsInitializer())->initialize(
            $pdo, $this->rootDir, $config, $prefix, $context->sharedApiToken
        );
        $this->cleanupSessions($pdo, $tierDef->sessionTable);
        $this->seedBaselineRecords($pdo, $prefix, $profile, $tierDef, !empty($userOptions['with_test']));
        $this->encryptMailCredentials($pdo, $prefix, $config);
        $this->executePostInstallHooks($pdo, $prefix, $tierDef, $userOptions);
        if (!empty($userOptions['with_test']) && empty($options['_defer_off_post_install'])) {
            WorkspaceExtensionBridge::runPostInstall($pdo, $this->rootDir, $profile, $prefix, $userOptions);
        }
        $effectiveDb = $this->buildEffectiveDbConfig($dbConfig, $options, $dbname, $prefix);
        $this->saveConfigurations($options, $effectiveDb, $userOptions, $profile, $context->allTierDefs, $config);
        RuntimeCachePurgerService::purgeTier($this->rootDir, AppTier::fromProfile($profile), true, false);
        $this->recordVersionAndCompileMetadata($pdo, $prefix, $profile, empty($options['_defer_off_post_install']));
        if (empty($options['_defer_physical_sync'])) {
            $this->triggerInitialCron($pdo, $prefix, $context->logger);
        }
        RuntimeMemoryCleaner::collectAndReset(true);

        echo "\n" . InstallationProgressReporter::format(8, 8, "Installation Summary:\n")
            . "  - System API Bearer Token: [stored in config/settings/api.php (mode 0640)]\n"
            . '  - Diagnostic Log File: ' . $context->logger->getLogFilePath() . "\n"
            . "\nSUCCESS: Installation completed successfully! [Tier: " . $tierDef->label . "]\n";

        return $pdo;
    }

    public function runDeferredCron(PDO $pdo, string $prefix, InstallerLogger $logger): void
    {
        $this->triggerInitialCron($pdo, $prefix, $logger);
    }

    public function recompileDeferredTierApi(PDO $pdo, string $profile): void
    {
        $tier = AppTier::tryFromProfile($profile);
        if ($tier !== null) {
            (new SearchIndexOptimizer($pdo))->synchronizeAllGlobalSearchIndexes($tier->prefix());
            try {
                $compiler = new \App\Core\Api\Application\Compiler\TierApiCompilerService($pdo, $this->rootDir);
                $compiler->compileTier($tier);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $dbConfig @param array<string, mixed> $options @return array<string, mixed> */
    private function buildEffectiveDbConfig(array $dbConfig, array $options, string $dbname, string $prefix): array
    {
        $resolved = (new CliOptionCredentialResolver())->resolveDatabaseConfig($dbConfig, $options);
        $resolved['dbname'] = $dbname;
        $resolved['table_prefix'] = $prefix;

        return $resolved;
    }

    /** @param array<string, mixed> $dbConfig @param array<string, mixed> $options */
    private function prepareDatabaseConnection(array $dbConfig, string $dbname, bool $isFirst, array $options): PDO
    {
        if (isset($dbConfig['pdo']) && $dbConfig['pdo'] instanceof PDO) {
            return $dbConfig['pdo'];
        }
        $host = (string) ($dbConfig['host'] ?? '127.0.0.1');
        $port = (int) ($dbConfig['port'] ?? 3306);
        $user = (string) ($options['db-admin-user'] ?? ($dbConfig['username'] ?? 'root'));
        $pass = (string) ($options['db-admin-pass'] ?? ($dbConfig['password'] ?? ''));
        $safeCharset = ((string) ($dbConfig['charset'] ?? 'utf8mb4') === 'utf8') ? 'utf8' : 'utf8mb4';
        $safeDb = SqlIdentifierValidator::isValid($dbname) ? $dbname : 'ammonly_dev';
        $hasMysqlClass = class_exists(\Pdo\Mysql::class);
        $pdoOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ($hasMysqlClass ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => true,
            ($hasMysqlClass ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND) =>
                "SET NAMES {$safeCharset} COLLATE {$safeCharset}_unicode_ci",
        ];
        $explicitDrop = isset($options['force']) || isset($options['f'])
            || isset($options['drop-tables']) || isset($options['clean']);
        $shouldDrop = $isFirst && $explicitDrop && !isset($options['no-drop']) && !isset($options['keep-db']);
        $dsnKey = "{$host}:{$port}:{$safeDb}:{$user}:{$safeCharset}";
        if (!$shouldDrop && $this->cachedPdo instanceof PDO && $this->cachedDsnKey === $dsnKey) {
            return $this->cachedPdo;
        }
        try {
            $serverPdo = new PDO("mysql:host={$host};port={$port};charset={$safeCharset}", $user, $pass, $pdoOptions);
        } catch (\PDOException $e) {
            throw new InstallerException(sprintf(
                "Cannot connect to MySQL server on %s:%d (User: '%s'). Error: %s",
                $host, $port, $user, $e->getMessage()
            ), (int) $e->getCode(), $e);
        }
        $serverPdo->exec(sprintf(
            'CREATE DATABASE IF NOT EXISTS %s CHARACTER SET %s COLLATE %s_unicode_ci',
            SqlIdentifierValidator::quote($safeDb), $safeCharset, $safeCharset
        ));
        $dbPdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$safeDb};charset={$safeCharset}", $user, $pass, $pdoOptions
        );
        if ($shouldDrop) {
            $this->dropAmmonlyViewsAndTables($dbPdo);
        }
        $this->cachedPdo = $dbPdo;
        $this->cachedDsnKey = $dsnKey;

        return $dbPdo;
    }

    private function dropAmmonlyViewsAndTables(PDO $dbPdo): void
    {
        $dbPdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        try {
            foreach (['VIEW' => 'DROP VIEW IF EXISTS', 'BASE TABLE' => 'DROP TABLE IF EXISTS'] as $type => $cmd) {
                $stmt = $dbPdo->query("SHOW FULL TABLES WHERE Table_type = '{$type}'");
                $quoted = [];
                foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $item) {
                    $safe = (string) $item;
                    if (SqlIdentifierValidator::isValid($safe) && $this->isAmmonlyTableOrView($safe)) {
                        $quoted[] = SqlIdentifierValidator::quote($safe);
                    }
                }
                foreach (array_chunk($quoted, 60) as $chunk) {
                    $dbPdo->exec($cmd . ' ' . implode(', ', $chunk) . ';');
                }
            }
        } finally {
            $dbPdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
        }
    }

    /** @param array<string, mixed> $options */
    private function importDatasets(
        SqlDatasetImporter $importer, PDO $pdo, string $profile, string $prefix, array $options, bool $isFirst
    ): void {
        $isAgent = !empty($options['agent']) || !empty($options['agent_mode']);
        $withTest = (isset($options['with-test']) || isset($options['with-demo']))
            && !isset($options['without-test']) && !isset($options['without-demo']);
        $withOptional = !(!empty($options['_defer_physical_sync']) && !$isFirst)
            && ($isAgent || isset($options['with-optional']) || isset($options['o']))
            && !isset($options['without-optional']);
        $datasets = $importer->buildDatasetMap(
            $this->rootDir, $profile, $withOptional, $withTest, $isFirst && !isset($options['no-core'])
        );
        $importer->importDatasets($pdo, $datasets, $prefix, true);
    }

    /**
     * @param array<string, mixed> $options @param array<string, mixed> $config
     * @param array<string, TierInstallDefinition> $allTierDefs @return array<string, mixed>
     */
    private function resolveUserOptions(array $options, array $config, string $profile, array $allTierDefs): array
    {
        $userOptions = $this->userInputResolver->resolve(
            $options, (array) ($config['users'] ?? []), $profile,
            isset($options['interactive']) || isset($options['i']), null, null, $allTierDefs
        );
        $isAgent = !empty($options['agent']) || !empty($options['agent_mode']);
        $userOptions['with_test'] = (isset($options['with-test']) || isset($options['with-demo']))
            && !isset($options['without-test']) && !isset($options['without-demo']);
        $userOptions['agent_mode'] = $isAgent;
        $userOptions['default_mode'] = !empty($options['default']) || !empty($options['default_mode']);
        $userOptions['all_tiers'] = $isAgent || !empty($options['with-demo']);
        $userOptions['_defer_physical_sync'] = !empty($options['_defer_physical_sync']);

        return $userOptions;
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $dbConfig */
    private function resolveDbName(array $options, array $dbConfig): string
    {
        $custom = (string) ($options['db'] ?? ($options['d'] ?? ''));

        return $custom !== '' ? $custom : (string) ($dbConfig['dbname'] ?? 'ammonly_dev');
    }

    private function cleanupSessions(PDO $pdo, string $sessionTable): void
    {
        try {
            if (SqlIdentifierValidator::isValid($sessionTable)) {
                $pdo->exec(sprintf('TRUNCATE TABLE %s', SqlIdentifierValidator::quote($sessionTable)));
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private function seedBaselineRecords(
        PDO $pdo, string $prefix, string $profile, TierInstallDefinition $tierDef, bool $withTest = true
    ): void {
        if (!$withTest || $tierDef->seeds === []) {
            return;
        }
        ApiSeederService::create($pdo, $prefix, $profile, $tierDef->seeds)
            ->seedAll(PermissionContext::createSuperuser(1));
    }

    /** @param array<string, mixed> $config */
    private function encryptMailCredentials(PDO $pdo, string $prefix, array $config): void
    {
        $rawKey = AppSecretKeyResolver::resolveMasterKey()
            ?? (new InstanceConfigWriter())->ensureSecurityAppKey($this->rootDir);
        $mail = (array) ($config['mail'] ?? []);
        $this->credentialEncryptor->encryptMailCredentials(
            $pdo, $prefix, new AesGcmEncryptionService($rawKey),
            (array) ($mail['accounts'] ?? []), (string) ($mail['default_password'] ?? '')
        );
    }

    /** @param array<string, mixed> $userOptions */
    private function executePostInstallHooks(
        PDO $pdo, string $prefix, TierInstallDefinition $tierDef, array $userOptions
    ): void {
        foreach ($tierDef->postInstallHooks as $hookClass) {
            if (class_exists($hookClass)) {
                (new $hookClass())->execute($pdo, $prefix, (array) $tierDef, $userOptions);
            }
        }
    }

    /**
     * @param array<string, mixed> $options @param array<string, mixed> $effectiveDbConfig
     * @param array<string, mixed> $userOptions @param array<string, TierInstallDefinition> $allTierDefs
     * @param array<string, mixed> $config
     */
    private function saveConfigurations(
        array $options, array $effectiveDbConfig, array $userOptions,
        string $profile, array $allTierDefs, array $config = []
    ): void {
        unset($userOptions, $allTierDefs);
        $writer = new InstanceConfigWriter();
        $writer->ensureSecurityAppKey($this->rootDir, AppSecretKeyResolver::resolveMasterKey());
        $sanitizedDb = $effectiveDbConfig;
        unset($sanitizedDb['pdo'], $sanitizedDb['tiers']);

        $isMultiTier = isset($options['default']) || isset($options['agent']) || isset($options['tiers']);
        $envProfile = trim((string) ($_ENV['AMMONLY_APP_PROFILE'] ?? (getenv('AMMONLY_APP_PROFILE') ?: '')));
        $defaultHost = $isMultiTier ? 'panel' : $profile;
        $hostProfile = $envProfile !== '' ? strtolower($envProfile) : $defaultHost;
        $isPrimary = !$isMultiTier || ($profile === $hostProfile);
        $hasAdminOverride = isset($options['db-admin-user']) && trim((string) $options['db-admin-user']) !== '';
        $tierOverrides = ($isMultiTier && !$hasAdminOverride) ? [$profile => $sanitizedDb] : [];
        $writer->writeDatabaseConfig($this->rootDir, $sanitizedDb, $tierOverrides, $isPrimary);
        if ($isPrimary) {
            $writer->writeIntegrationsConfig(
                $this->rootDir,
                is_array($config['maps'] ?? null) ? $config['maps'] : [],
                is_array($config['mail'] ?? null) ? $config['mail'] : []
            );
            $writer->writeInstalledConfig($this->rootDir, $profile, [$profile]);
        } elseif (is_file($this->rootDir . '/config/settings/installed.php')) {
            $writer->writeInstalledConfig($this->rootDir, $hostProfile, [$profile]);
        }
        \App\Shared\Infrastructure\Config\InstallerConfigLoader::reset();
        \App\Core\Database\FallbackPdoResolver::resetMemoryState();
    }

    private function recordVersionAndCompileMetadata(
        PDO $pdo, string $prefix, string $profile, bool $compileMetadata = true
    ): void {
        InstallerReleaseVersionResolver::seedInitialVersionIfAbsent($pdo, $this->rootDir, $prefix, $profile);
        if (!$compileMetadata) {
            return;
        }
        $tierCacheDir = (new TierStoragePathResolver())->getRuntimeCachePath(
            $this->rootDir, AppTier::fromProfile($profile)
        );
        $legacyBaseDir = $this->rootDir . '/runtime/cache';
        try {
            $compiledPath = (new MetadataCompilerService($pdo, $tierCacheDir, $prefix))->compile($profile);
            if (is_file($compiledPath)) {
                $legacyTierDir = $legacyBaseDir . '/' . $profile;
                InstallerFileSystemHelper::ensureDirectory($legacyTierDir, 0755);
                InstallerFileSystemHelper::safeCopy($compiledPath, $legacyBaseDir . '/metadata_' . $profile . '.php');
                InstallerFileSystemHelper::safeCopy($compiledPath, $legacyTierDir . '/compiled_metadata.php');
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private function triggerInitialCron(PDO $pdo, string $prefix, InstallerLogger $logger): void
    {
        try {
            (new CronRunner($pdo, $prefix))->run();
        } catch (Exception $e) {
            $logger->warning('Initial cron execution deferred: ' . $e->getMessage());
        }
    }

    private function isAmmonlyTableOrView(string $name): bool
    {
        $panelPrefix = AppTier::panel()->prefix();
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        $shopPrefix = AppTier::shop()->prefix();
        $prefixes = array_values(array_unique([
            $panelPrefix, $helpdeskPrefix, $crmPrefix, $shopPrefix, 'a_', 'u_', 'ammonly_',
            ...TierRegistry::prefixes($this->rootDir),
        ]));
        $group = implode('|', array_map(static fn(string $p): string => preg_quote($p, '/'), $prefixes));

        return (bool) preg_match('/^(?:' . $group . ')/i', $name);
    }
}
