<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Service\SystemSerialNumberGenerator;
use App\Modules\Panel\Server\Updates\Domain\Repository\TierSerialNumberRepositoryInterface;
use PDO;
use PDOException;

/**
 * PDO-backed repository persisting immutable per-tier `system_serial_number` in `{prefix}core_settings_records`.
 *
 * @package App\Modules\Panel\Server\Updates\Infrastructure\Repository
 */
final readonly class SqlTierSerialNumberRepository implements TierSerialNumberRepositoryInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private SystemSerialNumberGenerator $serialGenerator = new SystemSerialNumberGenerator(),
    ) {
    }

    public function resolveOrCreate(AppTier $tier): string
    {
        $table = $tier->prefix() . 'core_settings_records';
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return $this->serialGenerator->generate($tier->value);
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $lookup = $this->readStoredSerial($this->pdo, $quotedTable);
        if ($lookup['value'] !== null || !$lookup['table_exists']) {
            return $lookup['value'] ?? '';
        }

        $serial = $this->serialGenerator->generate($tier->value);
        $this->persistSerial($this->pdo, $quotedTable, $serial);

        return $this->readStoredSerial($this->pdo, $quotedTable)['value'] ?? $serial;
    }

    /** @return array{value: ?string, table_exists: bool} */
    private function readStoredSerial(PDO $pdo, string $quotedTable): array
    {
        try {
            $stmt = $pdo->prepare("SELECT `setting_value` FROM {$quotedTable} WHERE `setting_key` = :k LIMIT 1");
            $stmt->execute([':k' => SystemSerialNumberGenerator::SETTING_KEY]);
            $val = $stmt->fetchColumn();

            return ['value' => is_string($val) && trim($val) !== '' ? trim($val) : null, 'table_exists' => true];
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            $missing = (string) $e->getCode() === '42S02'
                || (string) $e->getCode() === '42000'
                || str_contains($msg, 'no such table')
                || str_contains($msg, "doesn't exist")
                || str_contains($msg, 'command denied');
            if (!$missing) {
                error_log('[SqlTierSerialNumberRepository] Read serial notice: ' . $e->getMessage());
            }

            return ['value' => null, 'table_exists' => !$missing];
        }
    }

    private function persistSerial(PDO $pdo, string $quotedTable, string $serial): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "INSERT OR IGNORE INTO {$quotedTable} "
                . '(`setting_key`, `setting_value`, `description`, `category`, `used_by`, `created_by`, `owner`) '
                . "VALUES (:k, :v, :d, 'system', :u, 1, 1)"
            : "INSERT INTO {$quotedTable} "
                . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
                . '`description`, `category`, `used_by`, `created_by`, `owner`) '
                . "VALUES (:k, :v, 'string', 1, 1, :d, 'system', :u, 1, 1) "
                . 'ON DUPLICATE KEY UPDATE '
                . "`setting_value` = IF(`setting_value` IS NULL OR `setting_value` = '', "
                . 'VALUES(`setting_value`), `setting_value`), `is_system` = 1, `is_readonly` = 1';

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':k' => SystemSerialNumberGenerator::SETTING_KEY,
                ':v' => $serial,
                ':d' => 'Unique immutable system installation serial number',
                ':u' => self::class,
            ]);
        } catch (PDOException $e) {
            error_log('[SqlTierSerialNumberRepository] Persist serial notice: ' . $e->getMessage());
        }
    }
}
