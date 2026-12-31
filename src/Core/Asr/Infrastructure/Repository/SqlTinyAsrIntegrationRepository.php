<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Repository\TinyAsrIntegrationRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * MariaDB repository for tier-scoped `tinyasr_local` rows in `{prefix}mod_integrations_records`.
 *
 * @package App\Core\Asr\Infrastructure\Repository
 */
final readonly class SqlTinyAsrIntegrationRepository implements TinyAsrIntegrationRepositoryInterface
{
    private const string SELECT_COLUMNS = '`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, '
        . '`category`, `target_tiers`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`, '
        . '`owner`, `shared_with`, `is_shared`, `created_by`, `special_access`';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function findById(AppTier $tier, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $table = $this->quotedTable($tier);
        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM {$table} "
            . 'WHERE `id` = :id AND `driver` = :driver AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id, ':driver' => TinyAsrPackCatalog::DRIVER_KEY]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function findDriverRecord(AppTier $tier, bool $requireActive = true): ?array
    {
        $table = $this->quotedTable($tier);
        $statusSql = $requireActive ? " AND `status` = 'active' AND `setup_status` = 'configured'" : '';
        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM {$table} "
            . 'WHERE `driver` = :driver AND `special_access` = 1' . $statusSql . ' ORDER BY `id` ASC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':driver' => TinyAsrPackCatalog::DRIVER_KEY]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function updateConfiguration(
        AppTier $tier,
        int $id,
        array $configParameters,
        string $status,
        string $setupStatus,
        ?string $targetTiers = null,
    ): void {
        $table = $this->quotedTable($tier);
        $encoded = json_encode($configParameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $params = [
            ':cfg'   => $encoded,
            ':st'    => $status,
            ':setup' => $setupStatus,
            ':id'    => $id,
            ':drv'   => TinyAsrPackCatalog::DRIVER_KEY,
        ];
        $tierClause = '';
        if ($targetTiers !== null && trim($targetTiers) !== '') {
            $tierClause = ', `target_tiers` = :tiers';
            $params[':tiers'] = trim($targetTiers);
        }
        $sql = "UPDATE {$table} SET `config_parameters` = :cfg, `status` = :st, `setup_status` = :setup"
            . "{$tierClause}, `last_test_status` = 'success', `updated_at` = CURRENT_TIMESTAMP "
            . 'WHERE `id` = :id AND `driver` = :drv AND `special_access` = 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function upsertSyncedTierRecord(AppTier $targetTier, array $recordPayload): void
    {
        SyncExecutionContext::runSuppressed(function () use ($targetTier, $recordPayload): void {
            $table = $this->quotedTable($targetTier);
            $id = max(1, (int) ($recordPayload['id'] ?? 24));
            $cfgRaw = $recordPayload['config_parameters'] ?? '{}';
            $cfgJson = is_array($cfgRaw)
                ? json_encode($cfgRaw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                : (string) $cfgRaw;
            $existing = $this->findDriverRecord($targetTier, false);
            if ($existing !== null) {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$table} SET `status` = :st, `setup_status` = :setup, `target_tiers` = :tiers, "
                    . '`config_parameters` = :cfg, `updated_at` = CURRENT_TIMESTAMP '
                    . 'WHERE `id` = :id AND `driver` = :drv'
                );
                $stmt->execute([
                    ':st'    => (string) ($recordPayload['status'] ?? 'inactive'),
                    ':setup' => (string) ($recordPayload['setup_status'] ?? 'requires_configuration'),
                    ':tiers' => (string) ($recordPayload['target_tiers'] ?? 'panel,workspace,cms'),
                    ':cfg'   => $cfgJson,
                    ':id'    => (int) $existing['id'],
                    ':drv'   => TinyAsrPackCatalog::DRIVER_KEY,
                ]);

                return;
            }

            $stmt = $this->pdo->prepare(
                "INSERT INTO {$table} (`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, "
                . '`category`, `target_tiers`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`, '
                . '`created_by`, `owner`, `special_access`) '
                . 'VALUES (:id, :name, :drv, :st, :setup, :type, :cat, :tiers, :url, :cfg, :doc, :guide, 1, 1, 1)'
            );
            $stmt->execute([
                ':id'    => $id,
                ':name'  => (string) ($recordPayload['name'] ?? 'TinyASR - Local Voice-to-Text (On-Device CPU / WASM)'),
                ':drv'   => TinyAsrPackCatalog::DRIVER_KEY,
                ':st'    => (string) ($recordPayload['status'] ?? 'inactive'),
                ':setup' => (string) ($recordPayload['setup_status'] ?? 'requires_configuration'),
                ':type'  => 'sdk',
                ':cat'   => 'ai_llm',
                ':tiers' => (string) ($recordPayload['target_tiers'] ?? 'panel,workspace,cms'),
                ':url'   => $recordPayload['api_url'] ?? null,
                ':cfg'   => $cfgJson,
                ':doc'   => $recordPayload['documentation_url'] ?? null,
                ':guide' => (string) ($recordPayload['setup_guide'] ?? 'Local on-device voice-to-text integration.'),
            ]);
        });
    }

    private function quotedTable(AppTier $tier): string
    {
        return SqlIdentifierValidator::quote($tier->moduleTable('integrations'));
    }
}
