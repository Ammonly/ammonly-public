<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Profile\Domain\Repository\ProfileSettingsRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of `ProfileSettingsRepositoryInterface` reading `app_profile` and `app_name`
 * from `<prefix>core_settings_records`.
 *
 * @package App\Core\Profile\Infrastructure\Repository
 */
final readonly class SqlProfileSettingsRepository implements ProfileSettingsRepositoryInterface
{
    public function __construct(private ?PDO $pdo = null)
    {
    }

    /** {@inheritdoc} */
    public function readIdentitySettings(string $tablePrefix): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $quotedTable = SqlIdentifierValidator::quote($safePrefix . 'core_settings_records');

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM {$quotedTable} "
                . "WHERE `setting_key` IN ('app_profile', 'app_name')"
            );
            $stmt->execute();

            return $this->normalizeSettingsMap($stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        } catch (Exception $e) {
            error_log('[SqlProfileSettingsRepository] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<mixed, mixed> $rows
     * @return array<string, string>
     */
    private function normalizeSettingsMap(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $key => $value) {
            if (is_string($key) && $key !== '' && (is_string($value) || is_numeric($value))) {
                $normalized[$key] = (string) $value;
            }
        }

        return $normalized;
    }
}
