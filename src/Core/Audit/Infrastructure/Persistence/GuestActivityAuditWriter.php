<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Infrastructure\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Infrastructure persistence writer for 4-tier guest activity audit records (`{prefix}logs_audit_guest_records`).
 *
 * @package App\Core\Audit\Infrastructure\Persistence
 */
final readonly class GuestActivityAuditWriter
{
    public function __construct(private ?PDO $pdo)
    {
    }

    public function isAvailable(): bool
    {
        return $this->pdo !== null;
    }

    /**
     * Persists a single guest telemetry row into `{prefix}logs_audit_guest_records`.
     *
     * @param array<string, int|string|null> $bindings
     */
    public function writeRecord(AppTier $tier, array $bindings): void
    {
        if ($this->pdo === null) {
            return;
        }
        $table = $tier->prefix() . 'logs_audit_guest_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'event_category')) {
            return;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $sql = "INSERT INTO {$quoted} "
            . '(`session_hash`, `request_path`, `http_method`, `module_name`, `record_id`, `event_category`, '
            . '`search_query`, `referrer_url`, `referrer_host`, `utm_source`, `utm_medium`, `utm_campaign`, '
            . '`status_code`, `duration_ms`, `ip_address`, `device_type`, `browser_family`, `os_family`, '
            . '`accept_language`, `country_code`, `is_bot`, `special_access`, `created_at`) '
            . 'VALUES (:session_hash, :request_path, :http_method, :module_name, :record_id, :event_category, '
            . ':search_query, :referrer_url, :referrer_host, :utm_source, :utm_medium, :utm_campaign, '
            . ':status_code, :duration_ms, :ip_address, :device_type, :browser_family, :os_family, '
            . ':accept_language, :country_code, :is_bot, 1, :created_at)';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $stmt->closeCursor();
        } catch (PDOException $e) {
            error_log('[GuestActivityAuditWriter] Failed to persist guest log: ' . $e->getMessage());
        }
    }
}
