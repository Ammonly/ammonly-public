<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Model\TierResidencyMode;
use App\Core\Tier\Domain\Repository\ClusterTierRegistryRepositoryInterface;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;
use PDOException;

/**
 * SQL repository managing `p_core_tiers` topology state and `<prefix>core_api_key_records` cluster tokens.
 *
 * @package App\Core\Tier\Infrastructure\Repository
 */
final readonly class SqlClusterTierRegistryRepository implements ClusterTierRegistryRepositoryInterface
{
    private const string WHERE_ID_CLAUSE = 'WHERE `id` = :id';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $rootDir = null,
    ) {
    }

    private static function updateTiersPrefix(): string
    {
        return 'UPDATE ' . SqlIdentifierValidator::quote(AppTier::controlPlaneTiersTable()) . ' ';
    }

    /**
     * Resolves a tier-scoped repository using `InstallerConfigLoader` when local installation markers exist.
     */
    public static function createDefault(?string $basePath = null, ?AppTier $defaultTier = null): self
    {
        $tier = $defaultTier ?? AppTier::from('panel');
        $root = rtrim($basePath ?? dirname(__DIR__, 5), '/\\');
        $isInstalled = InstanceConfigPaths::isInstalled($root)
            || is_file(InstanceConfigPaths::databaseFile($root))
            || is_file($root . '/storage/installed.lock')
            || is_file($root . '/storage/installer.local.php')
            || is_file($root . '/storage/installer.local.' . $tier->value . '.php');

        if (!$isInstalled) {
            return new self(null);
        }

        try {
            $dbParams = InstallerConfigLoader::resolveTierDbConfig($tier);
            $pdo = (new MultiDbRouter(['default' => $dbParams]))->getConnection('default');

            return new self($pdo, $root);
        } catch (Exception) {
            return new self(null, $root);
        }
    }

    public function fetchTierRows(?AppTier $targetTier = null): array
    {
        if (!$this->pdo instanceof PDO) {
            return [];
        }

        $controlTable = AppTier::controlPlaneTiersTable();
        $defaultTables = array_values(array_unique([
            $controlTable,
            ...array_map(static fn(string $pfx): string => $pfx . 'core_tiers', TierRegistry::prefixes($this->rootDir)),
        ]));
        $tables = $targetTier !== null ? [$targetTier->coreTable('tiers'), $controlTable] : $defaultTables;

        foreach ($tables as $table) {
            $rows = $this->trySelectFromTable($table);
            if ($rows !== []) {
                return $rows;
            }
        }

        return [];
    }

    public function upsertClusterApiKey(
        string $keyName, string $rawBearerToken, AppTier $storageTier,
        array $scopes = ['*'], ?int $actorTierId = null, ?int $ownerId = null,
    ): void {
        if (!$this->pdo instanceof PDO || trim($rawBearerToken) === '') {
            return;
        }
        $rawTable = $storageTier->prefix() . 'core_api_key_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $hasSysCols = isset($cols['api_plane'], $cols['ownership_mode'], $cols['is_system_account']);
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare("DELETE FROM {$table} WHERE `name` = :name")->execute([':name' => $keyName]);
            $safeOwner = ($ownerId !== null && $ownerId > 0) ? $ownerId : null;
            $sysCols = $hasSysCols ? '`api_plane`, `ownership_mode`, `is_system_account`, ' : '';
            $sysVals = $hasSysCols ? "'system', 'user', 1, " : '';
            $insStmt = $this->pdo->prepare(
                "INSERT INTO {$table} (`name`, {$sysCols}`key_prefix`, `key_hash`, `scopes`, `rate_limit`, "
                . '`is_active`, `tier_id`, `created_by`, `owner`) '
                . "VALUES (:name, {$sysVals}:prefix, :hash, :scopes, 1000, 1, :tier_id, :created_by, :owner)"
            );
            $insStmt->execute([
                ':name' => $keyName, ':prefix' => substr($rawBearerToken, 0, 12),
                ':hash' => hash('sha256', $rawBearerToken),
                ':scopes' => json_encode($scopes !== [] ? array_values($scopes) : ['*'], JSON_THROW_ON_ERROR),
                ':tier_id' => $actorTierId ?? $storageTier->tierId(),
                ':created_by' => $safeOwner, ':owner' => $safeOwner,
            ]);
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function revokeClusterApiKey(string $keyName, AppTier $storageTier): void
    {
        if (!$this->pdo instanceof PDO || trim($keyName) === '') {
            return;
        }

        $table = SqlIdentifierValidator::quote($storageTier->prefix() . 'core_api_key_records');
        $del = $this->pdo->prepare("DELETE FROM {$table} WHERE `name` = :name");
        $del->execute([':name' => $keyName]);
    }

    public function savePairedRemoteTier(AppTier $tier, array $attributes): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $tierCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::controlPlaneTiersTable());
        $hasResidency = isset($tierCols['residency_mode']);
        $residencySql = $hasResidency ? '`residency_mode` = :res_mode, ' : '';
        $stmt = $this->pdo->prepare(
            self::updateTiersPrefix()
            . 'SET `environment` = :env, `topology_mode` = :mode, `pairing_status` = :status, ' . $residencySql
            . '`web_url` = :web, `api_base_url` = :api, `api_doc_url` = :doc, '
            . '`node_uuid` = :uuid, `node_fingerprint` = :fp, `node_public_key` = :pub, '
            . '`tls_cert_fingerprint` = :tls, `paired_at` = :paired, `last_heartbeat_at` = :hb, '
            . '`is_active` = 1, `special_access` = 1 ' . self::WHERE_ID_CLAUSE
        );
        $params = [
            ':env' => (string) ($attributes['environment'] ?? 'production'), ':mode' => 'remote',
            ':status' => 'paired', ':web' => (string) ($attributes['web_url'] ?? ''),
            ':api' => (string) ($attributes['api_base_url'] ?? ''),
            ':doc' => (string) ($attributes['api_doc_url'] ?? ''),
            ':uuid' => $attributes['node_uuid'] ?? null, ':fp' => $attributes['node_fingerprint'] ?? null,
            ':pub' => $attributes['node_public_key'] ?? null, ':tls' => $attributes['tls_cert_fingerprint'] ?? null,
            ':paired' => $attributes['paired_at'] ?? null, ':hb' => $attributes['last_heartbeat_at'] ?? null,
            ':id' => $tier->tierId(),
        ];
        if ($hasResidency) {
            $rawRes = isset($attributes['residency_mode']) ? (string) $attributes['residency_mode'] : null;
            $params[':res_mode'] = TierResidencyMode::fromRaw(
                $rawRes,
                $tier->descriptor()->defaultRemoteResidencyMode()
            )->value;
        }
        $stmt->execute($params);
    }

    public function updateHeartbeatStatus(AppTier $tier, string $pairingStatus, ?string $heartbeatAt): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }

        if ($heartbeatAt !== null) {
            $stmt = $this->pdo->prepare(
                self::updateTiersPrefix()
                . 'SET `pairing_status` = :status, `last_heartbeat_at` = :hb ' . self::WHERE_ID_CLAUSE
            );
            $stmt->execute([':status' => $pairingStatus, ':hb' => $heartbeatAt, ':id' => $tier->tierId()]);

            return;
        }
        $stmt = $this->pdo->prepare(
            self::updateTiersPrefix() . 'SET `pairing_status` = :status ' . self::WHERE_ID_CLAUSE
        );
        $stmt->execute([':status' => $pairingStatus, ':id' => $tier->tierId()]);
    }

    public function markTierUninstalled(AppTier $tier): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $stmt = $this->pdo->prepare(
            self::updateTiersPrefix()
            . "SET `topology_mode` = 'local', `pairing_status` = 'uninstalled', `is_active` = 0, `special_access` = 0, "
            . '`node_uuid` = NULL, `node_fingerprint` = NULL, `node_public_key` = NULL, '
            . '`tls_cert_fingerprint` = NULL, `paired_at` = NULL, `last_heartbeat_at` = NULL '
            . self::WHERE_ID_CLAUSE
        );
        $stmt->execute([':id' => $tier->tierId()]);

        $this->revokeClusterApiKey('cluster_peer_' . $tier->value, AppTier::from('panel'));
    }

    public function syncInstalledTiersTopology(
        array $enabledTiers,
        array $tierUrls = [],
        string $environment = 'production',
    ): void {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $enabledMap = [];
        foreach ($enabledTiers as $enabledTier) {
            $enabledMap[$enabledTier->value] = true;
        }
        foreach (TierRegistry::all($this->rootDir) as $desc) {
            $urls = $tierUrls[$desc->name] ?? [
                'web_url' => '/' . $desc->folderName,
                'api_base_url' => '/api/v1/' . $desc->folderName,
                'api_doc_url' => '/' . $desc->folderName . '/api',
            ];
            $this->upsertTierTopologyRow($desc, isset($enabledMap[$desc->name]), $urls, $environment);
        }
    }

    public function updateTierSearchIndexing(AppTier $tier, bool $isSearchIndexable): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $flag = $isSearchIndexable ? 1 : 0;
        $tables = array_values(array_unique([AppTier::controlPlaneTiersTable(), $tier->coreTable('tiers')]));
        foreach ($tables as $table) {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            if ($cols === [] || !isset($cols['is_search_indexable'])) {
                continue;
            }
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "UPDATE {$quoted} SET `is_search_indexable` = :flag " . self::WHERE_ID_CLAUSE
            );
            if ($stmt !== false) {
                $stmt->execute([':flag' => $flag, ':id' => $tier->tierId()]);
            }
        }
    }

    /** @param array<string, string> $urls */
    private function upsertTierTopologyRow(
        TierDescriptor $desc, bool $isEnabled, array $urls, string $environment,
    ): void {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $quotedControl = SqlIdentifierValidator::quote(AppTier::controlPlaneTiersTable());
        $existsStmt = $this->pdo->prepare("SELECT 1 FROM {$quotedControl} " . self::WHERE_ID_CLAUSE . ' LIMIT 1');
        if ($existsStmt === false) {
            return;
        }
        $existsStmt->execute([':id' => $desc->id]);
        $exists = $existsStmt->fetchColumn() !== false;
        $existsStmt->closeCursor();
        if ($exists) {
            $this->updateExistingTierTopologyRow($this->pdo, $desc, $isEnabled, $urls, $environment);
            return;
        }
        $this->insertNewTierTopologyRow($this->pdo, $desc, $isEnabled, $urls, $environment);
    }

    /** @param array<string, string> $urls */
    private function updateExistingTierTopologyRow(
        PDO $pdo, TierDescriptor $desc, bool $isEnabled, array $urls, string $environment,
    ): void {
        $stmt = $pdo->prepare(
            self::updateTiersPrefix()
            . 'SET `environment` = :env, `topology_mode` = :mode, `pairing_status` = :status, '
            . '`web_url` = :web, `api_base_url` = :api, `api_doc_url` = :doc, '
            . '`is_active` = :active, `special_access` = :sa ' . self::WHERE_ID_CLAUSE
        );
        if ($stmt !== false) {
            $stmt->execute([
                ':env' => $environment, ':mode' => 'local',
                ':status' => $isEnabled ? 'local_active' : 'uninstalled',
                ':web' => $urls['web_url'], ':api' => $urls['api_base_url'], ':doc' => $urls['api_doc_url'],
                ':active' => $isEnabled ? 1 : 0, ':sa' => $isEnabled ? 1 : 0, ':id' => $desc->id,
            ]);
        }
    }

    /** @param array<string, string> $urls */
    private function insertNewTierTopologyRow(
        PDO $pdo,
        TierDescriptor $desc,
        bool $isEnabled,
        array $urls,
        string $environment,
    ): void {
        $controlTable = AppTier::controlPlaneTiersTable();
        $liveCols = SqlTableSchemaHelper::getTableColumns($pdo, $controlTable);
        $flag = $isEnabled ? 1 : 0;
        $candidates = [
            'id' => $desc->id, 'code' => $desc->name, 'name' => $desc->displayName, 'prefix' => $desc->prefix,
            'subdomain_prefix' => $desc->folderName, 'environment' => $environment, 'topology_mode' => 'local',
            'pairing_status' => $isEnabled ? 'local_active' : 'uninstalled',
            'web_url' => $urls['web_url'], 'api_base_url' => $urls['api_base_url'],
            'api_doc_url' => $urls['api_doc_url'],
            'description' => $desc->description, 'sort_order' => $desc->id * 10,
            'is_active' => $flag, 'special_access' => $flag, 'created_by' => 1, 'owner' => 1,
        ];
        [$cols, $placeholders, $params] = [[], [], []];
        foreach ($candidates as $col => $val) {
            if ($liveCols === [] || isset($liveCols[$col])) {
                $cols[] = SqlIdentifierValidator::quote($col);
                $placeholders[] = ':' . $col;
                $params[':' . $col] = $val;
            }
        }
        $quotedControl = SqlIdentifierValidator::quote($controlTable);
        $insStmt = $pdo->prepare(
            "INSERT INTO {$quotedControl} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')'
        );
        if ($insStmt !== false) {
            $insStmt->execute($params);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function trySelectFromTable(string $table): array
    {
        if (!$this->pdo instanceof PDO) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $indexCol = isset($cols['is_search_indexable']) ? '`is_search_indexable`, ' : '';
        $resCol = isset($cols['residency_mode']) ? '`residency_mode`, ' : '';
        $extendedSql = 'SELECT `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`, '
            . "`topology_mode`, `pairing_status`, {$resCol}`web_url`, `api_base_url`, `api_doc_url`, "
            . '`node_uuid`, `node_fingerprint`, `tls_cert_fingerprint`, `paired_at`, `last_heartbeat_at`, '
            . "`description`, `sort_order`, {$indexCol}`is_active`, `special_access` "
            . "FROM {$quotedTable} ORDER BY `sort_order` ASC, `id` ASC";

        $legacySql = 'SELECT `id`, `code`, `name`, `prefix`, `subdomain_prefix`, `environment`, '
            . '`web_url`, `api_base_url`, `api_doc_url`, `description`, `sort_order`, `is_active` '
            . "FROM {$quotedTable} ORDER BY `sort_order` ASC, `id` ASC";

        foreach ([$extendedSql, $legacySql] as $sql) {
            try {
                $stmt = $this->pdo->query($sql);
                if ($stmt === false) {
                    continue;
                }
                /** @var list<array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($rows !== []) {
                    return $rows;
                }
            } catch (Exception) {
                continue;
            }
        }

        return [];
    }
}
