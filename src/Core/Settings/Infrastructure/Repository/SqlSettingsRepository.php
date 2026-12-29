<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Settings\Domain\Contract\SettingsSourceProviderInterface;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use PDOException;

/**
 * SQL & API Implementation of SettingsRepositoryInterface (Infrastructure Layer).
 *
 * Reads system parameters through REST API /api/v1/settings with direct database fallback.
 *
 * @package App\Core\Settings\Infrastructure\Repository
 */
final class SqlSettingsRepository implements SettingsRepositoryInterface
{
    private const string TABLE_SUFFIX = 'core_settings_records';

    /** @var array<string, string> In-memory cached settings map. */
    private array $cache = [];
    private bool $isBulkLoaded = false;

    private readonly string $tablePrefix;

    public function __construct(
        private readonly SettingsSourceProviderInterface|ApiClientInterface|PDO $source,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public function get(string $key, string $default = ''): string
    {
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        try {
            $val = $this->fetchRawSetting($key);
            if ($val !== null) {
                $this->cache[$key] = $val;
            }

            return $this->cache[$key] ?? $default;
        } catch (Exception) {
            return $default;
        }
    }

    public function clearCache(): void
    {
        $this->cache = [];
        $this->isBulkLoaded = false;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->get($key, '');
        if ($val === '') {
            return $default;
        }

        return is_numeric($val) ? (int) $val : $default;
    }

    public function all(): array
    {
        if ($this->isBulkLoaded) {
            return $this->cache;
        }

        $data = $this->source instanceof ApiClientInterface
            ? $this->fetchAllFromApi()
            : $this->fetchAllFromPdo();

        $this->cache = array_merge($this->cache, $data);
        $this->isBulkLoaded = true;

        return $this->cache;
    }

    public function set(string $key, string $value): bool
    {
        if ($this->source instanceof ApiClientInterface) {
            $res = $this->source->put('/api/v1/settings/' . rawurlencode($key), ['value' => $value]);
            $ok = !empty($res['status']);
            if ($ok) {
                $this->cache[$key] = $value;
            }

            return $ok;
        }

        $pdo = $this->source instanceof PDO ? $this->source : null;
        if ($pdo === null) {
            return false;
        }

        return $this->updateSettingInPdo($pdo, $key, $value);
    }

    private function updateSettingInPdo(PDO $pdo, string $key, string $value): bool
    {
        $quotedTable = $this->quotedTableName();
        $sql = sprintf(
            'UPDATE %s SET `setting_value` = :val, `updated_at` = :now WHERE `setting_key` = :key',
            $quotedTable
        );

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':val' => $value,
                ':now' => date('Y-m-d H:i:s'),
                ':key' => $key,
            ]);
            $updated = $stmt->rowCount() > 0 || $this->settingKeyExistsInPdo($pdo, $quotedTable, $key);
            if ($updated) {
                $this->cache[$key] = $value;
                if ($key === 'default_currency') {
                    (new \App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository(
                        $pdo,
                        $this->tablePrefix
                    ))->setBaseCurrency($value);
                }
            }

            return $updated;
        } catch (PDOException $e) {
            error_log('[SqlSettingsRepository] set error: ' . $e->getMessage());

            return false;
        }
    }

    private function settingKeyExistsInPdo(PDO $pdo, string $quotedTable, string $key): bool
    {
        $stmt = $pdo->prepare(sprintf('SELECT 1 FROM %s WHERE `setting_key` = :key LIMIT 1', $quotedTable));
        $stmt->execute([':key' => $key]);

        return $stmt->fetchColumn() !== false;
    }

    private function fetchRawSetting(string $key): ?string
    {
        if ($this->isBulkLoaded) {
            return $this->cache[$key] ?? null;
        }
        if ($this->source instanceof SettingsSourceProviderInterface || $this->source instanceof ApiClientInterface) {
            return $this->fetchFromSource($key);
        }

        $this->warmupBulkCache();

        return $this->cache[$key] ?? $this->fetchFromPdo($key);
    }

    private function fetchFromSource(string $key): ?string
    {
        if ($this->source instanceof SettingsSourceProviderInterface) {
            return $this->source->getSettingFromDb($key);
        }
        if ($this->source instanceof ApiClientInterface) {
            $res = $this->source->get('/api/v1/settings/' . rawurlencode($key));

            return (!empty($res['status']) && isset($res['value'])) ? (string) $res['value'] : null;
        }

        return null;
    }

    private function warmupBulkCache(): void
    {
        if (!$this->source instanceof PDO) {
            return;
        }

        $this->isBulkLoaded = true;
        try {
            $stmt = $this->source->query(
                sprintf('SELECT `setting_key`, `setting_value` FROM %s', $this->quotedTableName())
            );
            if ($stmt !== false) {
                /** @var array<string, string> $pairs */
                $pairs = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
                $this->cache = array_merge($pairs, $this->cache);
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private function fetchFromPdo(string $key): ?string
    {
        $sql = sprintf('SELECT `setting_value` FROM %s WHERE `setting_key` = :key LIMIT 1', $this->quotedTableName());
        /** @var PDO $pdo */
        $pdo = $this->source;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':key' => $key]);
        $val = $stmt->fetchColumn();

        return ($val !== false && $val !== null) ? (string) $val : null;
    }

    /** @return array<string, string> */
    private function fetchAllFromApi(): array
    {
        /** @var ApiClientInterface $api */
        $api = $this->source;
        $res = $api->get('/api/v1/settings');

        return (!empty($res['status']) && isset($res['data']) && is_array($res['data'])) ? $res['data'] : [];
    }

    /** @return array<string, string> */
    private function fetchAllFromPdo(): array
    {
        $pdo = $this->source instanceof PDO ? $this->source : null;
        if ($pdo === null) {
            return [];
        }

        $settings = [];
        try {
            $stmt = $pdo->query(sprintf('SELECT `setting_key`, `setting_value` FROM %s', $this->quotedTableName()));
            if ($stmt !== false) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $settings[(string) $row['setting_key']] = (string) $row['setting_value'];
                }
            }
        } catch (Exception $e) {
            error_log('[SqlSettingsRepository] all error: ' . $e->getMessage());
        }

        return $settings;
    }

    private function quotedTableName(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_SUFFIX);
    }
}
