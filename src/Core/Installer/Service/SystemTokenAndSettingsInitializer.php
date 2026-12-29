<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Service\SystemSerialNumberGenerator;
use App\Shared\Infrastructure\Config\InstanceConfigWriter;
use PDO;

/**
 * System Token, Unique System Serial Number, and Core Settings Initializer for Ammonly Platform Installer.
 *
 * @package App\Core\Installer\Service
 */
final readonly class SystemTokenAndSettingsInitializer
{
    private const string SETTINGS_COLS_BASE =
        '(`setting_key`, `setting_value`, `description`, `category`, `used_by`, `created_by`, `owner`) ';

    public function __construct(
        private SystemSerialNumberGenerator $serialGenerator = new SystemSerialNumberGenerator(),
    ) {
    }

    /**
     * Initializes unique API token, immutable system serial number, and map server configuration settings.
     *
     * @param PDO                  $pdo     Database connection instance.
     * @param string               $rootDir Application root directory.
     * @param array<string, mixed> $config  Loaded installer configuration array.
     * @param string|null          $prefix  Database table prefix.
     * @return string Generated System API Bearer Token.
     */
    public function initialize(
        PDO $pdo,
        string $rootDir,
        array $config,
        ?string $prefix = null,
        ?string $existingToken = null
    ): string {
        $prefix ??= (new TierPrefixResolver())->resolvePrefix();
        $apiToken = ($existingToken !== null && trim($existingToken) !== '')
            ? trim($existingToken)
            : bin2hex(random_bytes(32));
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $this->persistApiTokenSetting($pdo, $driver, $prefix, $apiToken);
        (new InstanceConfigWriter())->writeApiConfig($rootDir, $apiToken);
        $this->ensureImmutableSystemSerialNumber($pdo, $driver, $prefix);
        $this->persistMapsSettings($pdo, $driver, $prefix, $config);

        return $apiToken;
    }

    /**
     * Ensures a unique Windows 11-style `5x5` serial number exists in `{prefix}core_settings_records`
     * without ever overwriting a previously generated valid serial number.
     */
    public function ensureImmutableSystemSerialNumber(PDO $pdo, string $driver, string $prefix): string
    {
        $table = $prefix . 'core_settings_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return $this->serialGenerator->generate();
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $existing = $this->readExistingSerialNumber($pdo, $quotedTable);
        if ($existing !== null) {
            return $existing;
        }

        // Each tier is an independent installation with its own unique tier-scoped serial number
        $serial = $this->serialGenerator->generate($prefix);

        if ($driver === 'sqlite') {
            $cols = $this->discoverSqliteColumns($pdo, $quotedTable);
            $hasFlags = in_array('is_system', $cols, true) && in_array('is_readonly', $cols, true);
            $sql = $hasFlags
                ? "INSERT OR IGNORE INTO {$quotedTable} "
                    . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
                    . '`description`, `category`, `used_by`, `created_by`, `owner`) '
                    . "VALUES (:k, :v, 'string', 1, 1, :d, 'system', :u, 1, 1)"
                : "INSERT OR IGNORE INTO {$quotedTable} "
                    . self::SETTINGS_COLS_BASE
                    . "VALUES (:k, :v, :d, 'system', :u, 1, 1)";
        } else {
            $sql = "INSERT INTO {$quotedTable} "
                . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
                . '`description`, `category`, `used_by`, `created_by`, `owner`) '
                . "VALUES (:k, :v, 'string', 1, 1, :d, 'system', :u, 1, 1) "
                . 'ON DUPLICATE KEY UPDATE '
                . "`setting_value` = IF(`setting_value` IS NULL OR `setting_value` = '', "
                . 'VALUES(`setting_value`), `setting_value`), '
                . '`is_system` = 1, `is_readonly` = 1';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':k' => SystemSerialNumberGenerator::SETTING_KEY,
            ':v' => $serial,
            ':d' => 'Unique immutable system installation serial number',
            ':u' => 'App\\Modules\\Panel\\Server\\Updates\\Application\\Service\\SystemUpdatesApplicationService',
        ]);

        return $this->readExistingSerialNumber($pdo, $quotedTable) ?? $serial;
    }

    private function readExistingSerialNumber(PDO $pdo, string $quotedTable): ?string
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT `setting_value` FROM {$quotedTable} WHERE `setting_key` = :k LIMIT 1"
            );
            $stmt->execute([':k' => SystemSerialNumberGenerator::SETTING_KEY]);
            $val = $stmt->fetchColumn();
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        } catch (\PDOException $e) {
            error_log('[SystemTokenAndSettingsInitializer] Read serial notice: ' . $e->getMessage());

            return null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function discoverSqliteColumns(PDO $pdo, string $quotedTable): array
    {
        $cols = [];
        try {
            $stmt = $pdo->query("PRAGMA table_info({$quotedTable})");
            if ($stmt !== false) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (is_array($row) && isset($row['name']) && is_string($row['name'])) {
                        $cols[] = $row['name'];
                    }
                }
            }
        } catch (\PDOException $e) {
            error_log('[SystemTokenAndSettingsInitializer] SQLite column probe notice: ' . $e->getMessage());

            return [];
        }

        return $cols;
    }

    private function persistApiTokenSetting(PDO $pdo, string $driver, string $prefix, string $apiToken): void
    {
        $quotedTable = SqlIdentifierValidator::quote($prefix . 'core_settings_records');
        $pdo->prepare("DELETE FROM {$quotedTable} WHERE `setting_key` = 'system_api_token'")->execute();

        $resolvedTier = AppTier::tryFromPrefix($prefix);
        if ($resolvedTier !== null && !$resolvedTier->isControlPlane()) {
            $pdo->prepare("DELETE FROM {$quotedTable} WHERE `setting_key` = 'system_api_token_hash'")->execute();

            return;
        }

        $tokenHash = hash('sha256', $apiToken);
        if ($driver === 'sqlite') {
            $cols = $this->discoverSqliteColumns($pdo, $quotedTable);
            $hasFlags = in_array('is_system', $cols, true) && in_array('is_readonly', $cols, true);
            $sql = $hasFlags
                ? "INSERT OR REPLACE INTO {$quotedTable} "
                    . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
                    . '`description`, `category`, `used_by`, `created_by`, `owner`) '
                    . "VALUES ('system_api_token_hash', :hash, 'string', 1, 1, "
                    . "'SHA-256 hash of Panel System API Bearer Token', 'security', "
                    . "'App\\Core\\Api\\Middleware\\ApiTokenMiddleware::process()', 1, 1)"
                : "INSERT OR REPLACE INTO {$quotedTable} "
                    . self::SETTINGS_COLS_BASE
                    . "VALUES ('system_api_token_hash', :hash, "
                    . "'SHA-256 hash of Panel System API Bearer Token', 'security', "
                    . "'App\\Core\\Api\\Middleware\\ApiTokenMiddleware::process()', 1, 1)";
        } else {
            $sql = "INSERT INTO {$quotedTable} "
                . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
                . '`description`, `category`, `used_by`, `created_by`, `owner`) '
                . "VALUES ('system_api_token_hash', :hash, 'string', 1, 1, "
                . "'SHA-256 hash of Panel System API Bearer Token', 'security', "
                . "'App\\Core\\Api\\Middleware\\ApiTokenMiddleware::process()', 1, 1) "
                . 'ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), '
                . '`is_system` = 1, `is_readonly` = 1, `used_by` = VALUES(`used_by`)';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':hash' => $tokenHash]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function persistMapsSettings(PDO $pdo, string $driver, string $prefix, array $config): void
    {
        $quotedTable = SqlIdentifierValidator::quote($prefix . 'core_settings_records');
        $mapUrl = (string) ($config['maps']['api_url'] ?? '');
        $mapKey = (string) ($config['maps']['api_key'] ?? '');
        $mapClient = 'App\\Modules\\Workspace\\Desk\\Maps\\Infrastructure\\Client\\AmmonlyMapApiClient';

        $sql = $driver === 'sqlite'
            ? "INSERT OR REPLACE INTO {$quotedTable} "
                . self::SETTINGS_COLS_BASE
                . "VALUES (:k, :v, :d, 'maps', '{$mapClient}', 1, 1)"
            : "INSERT INTO {$quotedTable} "
                . self::SETTINGS_COLS_BASE
                . "VALUES (:k, :v, :d, 'maps', '{$mapClient}', 1, 1) "
                . 'ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)';

        $mapStmt = $pdo->prepare($sql);
        $mapStmt->execute([':k' => 'map_api_url', ':v' => $mapUrl, ':d' => 'Ammonly Maps Server URL']);
        if ($mapKey !== '') {
            $mapStmt->execute([':k' => 'map_api_key', ':v' => $mapKey, ':d' => 'Ammonly Maps Private API Key']);
        }
    }
}
