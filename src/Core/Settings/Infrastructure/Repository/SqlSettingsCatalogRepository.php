<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Settings\Domain\Repository\SettingsCatalogRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL implementation of SettingsCatalogRepositoryInterface using prepared statements and explicit columns.
 *
 * @package App\Core\Settings\Infrastructure\Repository
 */
final readonly class SqlSettingsCatalogRepository implements SettingsCatalogRepositoryInterface
{
    private const int ACTIVE_SPECIAL_ACCESS = 1;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function listCatalog(string $tablePrefix): array
    {
        $quotedTable = $this->quoteSettingsTable($tablePrefix);
        $conn = $this->resolveConnection($tablePrefix);
        $sql = sprintf(
            'SELECT `id`, `category`, `setting_key`, `name`, `setting_value`, `value_type`, '
            . '`description`, `used_by`, `is_system`, `is_readonly`, `updated_at` '
            . 'FROM %s WHERE `special_access` = :active ORDER BY `category` ASC, `id` ASC',
            $quotedTable
        );

        try {
            $stmt = $conn->prepare($sql);
            $stmt->execute([':active' => self::ACTIVE_SPECIAL_ACCESS]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return is_array($rows) ? $rows : [];
        } catch (PDOException $e) {
            if ($this->isMissingExtendedColumnError($e)) {
                return $this->listMinimalFallback($conn, $quotedTable);
            }
            throw $e;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findRecordByKey(string $key, string $tablePrefix): ?array
    {
        $quotedTable = $this->quoteSettingsTable($tablePrefix);
        $conn = $this->resolveConnection($tablePrefix);
        $sql = sprintf(
            'SELECT `id`, `category`, `setting_key`, `name`, `setting_value`, `value_type`, '
            . '`description`, `used_by`, `is_system`, `is_readonly`, `updated_at` '
            . 'FROM %s WHERE `setting_key` = :key AND `special_access` = :active LIMIT 1',
            $quotedTable
        );

        try {
            $stmt = $conn->prepare($sql);
            $stmt->execute([':key' => $key, ':active' => self::ACTIVE_SPECIAL_ACCESS]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            if ($this->isMissingExtendedColumnError($e)) {
                return $this->findMinimalFallback($conn, $quotedTable, $key);
            }
            throw $e;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateRecordValue(string $key, string $value, string $tablePrefix): bool
    {
        $quotedTable = $this->quoteSettingsTable($tablePrefix);
        $conn = $this->resolveConnection($tablePrefix);
        $sql = sprintf(
            'UPDATE %s SET `setting_value` = :val, `updated_at` = :now WHERE `setting_key` = :key',
            $quotedTable
        );
        $stmt = $conn->prepare($sql);

        return $stmt->execute([
            ':val' => $value,
            ':now' => date('Y-m-d H:i:s'),
            ':key' => $key,
        ]);
    }

    private function resolveConnection(string $tablePrefix): PDO
    {
        $tier = match ($tablePrefix) {
            AppTier::PREFIX_PANEL    => AppTier::Panel,
            AppTier::PREFIX_HELPDESK => AppTier::Helpdesk,
            AppTier::PREFIX_CRM      => AppTier::Crm,
            AppTier::PREFIX_SHOP     => AppTier::Shop,
            default                  => null,
        };

        return $tier !== null ? FallbackPdoResolver::resolveTierConnection($tier, $this->pdo) : $this->pdo;
    }

    private function quoteSettingsTable(string $tablePrefix): string
    {
        return SqlIdentifierValidator::quote($tablePrefix . 'core_settings_records');
    }

    private function isMissingExtendedColumnError(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'no such column') || str_contains($msg, 'unknown column');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listMinimalFallback(PDO $conn, string $quotedTable): array
    {
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `updated_at` FROM %s ORDER BY `id` ASC',
            $quotedTable
        );
        $stmt = $conn->query($sql);
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'enrichMinimalRow'], is_array($rows) ? $rows : []);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findMinimalFallback(PDO $conn, string $quotedTable, string $key): ?array
    {
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `updated_at` FROM %s WHERE `setting_key` = :key LIMIT 1',
            $quotedTable
        );
        $stmt = $conn->prepare($sql);
        $stmt->execute([':key' => $key]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->enrichMinimalRow($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichMinimalRow(array $row): array
    {
        return [
            'id'            => (int) ($row['id'] ?? 0),
            'category'      => 'general',
            'setting_key'   => (string) ($row['setting_key'] ?? ''),
            'name'          => null,
            'setting_value' => (string) ($row['setting_value'] ?? ''),
            'value_type'    => 'string',
            'description'   => '',
            'used_by'       => '',
            'is_system'     => 0,
            'is_readonly'   => 0,
            'updated_at'    => (string) ($row['updated_at'] ?? ''),
        ];
    }
}
