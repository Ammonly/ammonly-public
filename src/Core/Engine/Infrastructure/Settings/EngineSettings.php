<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Settings;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/**
 * Engine Settings.
 *
 * Reads engine-specific configuration values from the p_core_settings_records table.
 * Initialized once per request via constructor injection.
 *
 * @package App\Core\Engine\Infrastructure\Settings
 */
final readonly class EngineSettings
{
    /**
     * Whether READ audit logging is enabled.
     *
     * Driven by the engine_audit_read_log setting (0=off, 1=on).
     *
     * @var bool
     */
    private bool $auditReadEnabled;

    private string $prefix;

    /**
     * EngineSettings constructor.
     *
     * @param PDO         $pdo    Database connection.
     * @param string|null $prefix Table name prefix.
     */
    public function __construct(
        PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->auditReadEnabled = $this->loadBoolSetting($pdo, 'engine_audit_read_log');
    }

    /**
     * Returns whether READ operation audit logging is enabled.
     *
     * @return bool True if read audit logging is active.
     */
    public function isAuditReadEnabled(): bool
    {
        return $this->auditReadEnabled;
    }

    /**
     * Loads a boolean setting from the database settings table.
     *
     * @param PDO    $pdo Database connection.
     * @param string $key Setting key to look up.
     * @return bool Parsed boolean value (default false if not found).
     */
    private function loadBoolSetting(PDO $pdo, string $key): bool
    {
        try {
            $table = "{$this->prefix}core_settings_records";
            $stmt = $pdo->prepare(
                "SELECT `setting_value` FROM `{$table}` WHERE `setting_key` = :key LIMIT 1"
            );
            $stmt->execute([':key' => $key]);
            $value = $stmt->fetchColumn();

            return $value !== false && in_array((string) $value, ['1', 'true', 'on'], true);
        } catch (Exception $e) {
            error_log('[EngineSettings] isFeatureEnabled notice: ' . $e->getMessage());
            return false;
        }
    }
}
