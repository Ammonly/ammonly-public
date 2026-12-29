<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Format\Domain\Model\UserNumberFormatSettings;
use App\Core\Format\Domain\Repository\UserNumberFormatRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL persistence implementation loading user number formatting preferences from `{prefix}mod_users_records`.
 */
final readonly class SqlUserNumberFormatRepository implements UserNumberFormatRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    public function findUserSettings(int $userId): ?UserNumberFormatSettings
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($userId <= 0 || ($tier !== null && $tier->hasCapability('company_isolation'))) {
            return null;
        }

        $tableName = $tier !== null ? $tier->usersTable() : ($this->tablePrefix . 'mod_users_records');
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $sql = "SELECT `number_format_preset`, `decimal_separator`, `thousands_separator`,
                       `currency_symbol_placement`, `currency_display_mode`, `currency_decimal_places`,
                       `negative_number_format`
                FROM {$quotedTable}
                WHERE `id` = :id
                LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? UserNumberFormatSettings::fromArray($row) : null;
        } catch (Exception $e) {
            error_log('[SqlUserNumberFormatRepository] Failed loading user settings: ' . $e->getMessage());

            return null;
        }
    }
}
