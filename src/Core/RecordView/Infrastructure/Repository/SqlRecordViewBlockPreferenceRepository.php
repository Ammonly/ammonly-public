<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Persists per-user zoned block layout preferences for 360° Record Views inside `*_core_user_preference_records`.
 *
 * @package App\Core\RecordView\Infrastructure\Repository
 */
final readonly class SqlRecordViewBlockPreferenceRepository
{
    public const string PREF_KEY_PREFIX = 'record_view_blocks:';

    /**
     * @return array<string, mixed>
     */
    public function read(
        ?PDO $pdo,
        string $prefix,
        int $userId,
        string $moduleName,
        string $viewSlug,
    ): array {
        $mod = strtolower(trim($moduleName));
        $slug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $table = $this->resolveValidatedTable($pdo, $prefix, $userId, $mod);
        if ($pdo === null || $table === null) {
            return [];
        }

        $sql = "SELECT `preference_value` FROM `{$table}` "
            . 'WHERE `user_id` = :uid AND `preference_key` = :pkey AND `module_name` = :mod '
            . 'ORDER BY `id` DESC LIMIT 1';

        $raw = false;
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':uid' => $userId, ':pkey' => self::PREF_KEY_PREFIX . $slug, ':mod' => $mod]);
            $raw = $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlRecordViewBlockPreferenceRepository::read] ' . $e->getMessage());
        }

        $decoded = (is_string($raw) && trim($raw) !== '') ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $preferences
     */
    public function save(
        ?PDO $pdo,
        string $prefix,
        int $userId,
        string $moduleName,
        string $viewSlug,
        array $preferences,
    ): void {
        $mod = strtolower(trim($moduleName));
        $slug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $table = $this->resolveValidatedTable($pdo, $prefix, $userId, $mod);
        if ($pdo === null || $table === null) {
            return;
        }
        $prefKey = self::PREF_KEY_PREFIX . $slug;
        $encoded = (string) json_encode($preferences, JSON_UNESCAPED_UNICODE);

        try {
            $upd = $pdo->prepare(
                "UPDATE `{$table}` SET `preference_value` = :val "
                . 'WHERE `user_id` = :uid AND `preference_key` = :pkey AND `module_name` = :mod'
            );
            $upd->execute([':val' => $encoded, ':uid' => $userId, ':pkey' => $prefKey, ':mod' => $mod]);
            if ($upd->rowCount() === 0 && $this->read($pdo, $prefix, $userId, $mod, $slug) === []) {
                $ins = $pdo->prepare(
                    "INSERT INTO `{$table}` (`user_id`, `module_name`, `preference_key`, `preference_value`) "
                    . 'VALUES (:uid, :mod, :pkey, :val)'
                );
                $ins->execute([':uid' => $userId, ':mod' => $mod, ':pkey' => $prefKey, ':val' => $encoded]);
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordViewBlockPreferenceRepository::save] ' . $e->getMessage());
        }
    }

    public function reset(
        ?PDO $pdo,
        string $prefix,
        int $userId,
        string $moduleName,
        string $viewSlug,
    ): void {
        $mod = strtolower(trim($moduleName));
        $slug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $table = $this->resolveValidatedTable($pdo, $prefix, $userId, $mod);
        if ($pdo === null || $table === null) {
            return;
        }

        try {
            $del = $pdo->prepare(
                "DELETE FROM `{$table}` WHERE `user_id` = :uid AND `preference_key` = :pkey AND `module_name` = :mod"
            );
            $del->execute([':uid' => $userId, ':pkey' => self::PREF_KEY_PREFIX . $slug, ':mod' => $mod]);
        } catch (PDOException $e) {
            error_log('[SqlRecordViewBlockPreferenceRepository::reset] ' . $e->getMessage());
        }
    }

    private function resolveValidatedTable(?PDO $pdo, string $prefix, int $userId, string $mod): ?string
    {
        if ($pdo === null || $userId <= 0 || $mod === '') {
            return null;
        }
        $trimmed = trim($prefix);
        $safePrefix = TierRegistry::isValidPrefix($trimmed) ? $trimmed : AppTier::panel()->prefix();
        $tableName = $safePrefix . 'core_user_preference_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $tableName) === []) {
            return null;
        }

        return SqlIdentifierValidator::assertIdentifier($tableName, 'preference_table');
    }
}
