<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxSettingsRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL repository persisting and resolving Tax Engine settings in `{prefix}core_settings_records` (`#694`).
 */
final readonly class SqlTaxSettingsRepository implements TaxSettingsRepositoryInterface
{
    private const array DEFINITIONS = [
        'tax_default_price_mode' => ['string', 'Default tax calculation price mode (exclusive or inclusive)'],
        'tax_wht_enabled'        => ['boolean', 'Enable cross-border withholding tax (WHT) deductions'],
        'tax_rounding_strategy'  => ['string', 'Tax rounding strategy level (line_level or header_level)'],
        'tax_math_rounding_mode' => ['string', 'Tax mathematical rounding mode (half_up or half_even)'],
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix !== null && trim($tablePrefix) !== ''
            ? trim($tablePrefix)
            : (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::workspace()->prefix();
    }

    /** {@inheritdoc} */
    public function loadSettings(): array
    {
        $priceMode = RuntimeSettingResolver::getString('tax_default_price_mode', $this->pdo, $this->tablePrefix);
        $strategy = RuntimeSettingResolver::getString('tax_rounding_strategy', $this->pdo, $this->tablePrefix);
        $mathMode = RuntimeSettingResolver::getString('tax_math_rounding_mode', $this->pdo, $this->tablePrefix);

        return [
            'default_price_mode' => in_array($priceMode, ['exclusive', 'inclusive'], true) ? $priceMode : 'exclusive',
            'wht_enabled'        => RuntimeSettingResolver::getBool(
                'tax_wht_enabled',
                $this->pdo,
                $this->tablePrefix,
                true
            ),
            'rounding_strategy'  => in_array($strategy, ['line_level', 'header_level'], true)
                ? $strategy : 'line_level',
            'math_rounding_mode' => in_array($mathMode, ['half_up', 'half_even'], true) ? $mathMode : 'half_up',
        ];
    }

    /** {@inheritdoc} */
    public function saveSettings(array $settings): bool
    {
        $table = $this->tablePrefix . 'core_settings_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return false;
        }

        $pairs = [
            'tax_default_price_mode' => $settings['default_price_mode'],
            'tax_wht_enabled'        => $settings['wht_enabled'] ? '1' : '0',
            'tax_rounding_strategy'  => $settings['rounding_strategy'],
            'tax_math_rounding_mode' => $settings['math_rounding_mode'],
        ];
        $quotedTable = SqlIdentifierValidator::quote($table);
        $now = date('Y-m-d H:i:s');

        try {
            SqlTransactionManager::forPdo($this->pdo)->transactional(
                function () use ($pairs, $quotedTable, $now): void {
                    foreach ($pairs as $key => $val) {
                        $this->upsertSettingRow($quotedTable, $key, $val, $now);
                    }
                }
            );
            RuntimeSettingResolver::resetMemoryState();

            return true;
        } catch (PDOException $e) {
            error_log('[SqlTaxSettingsRepository] saveSettings failed: ' . $e->getMessage());

            return false;
        }
    }

    private function upsertSettingRow(string $quotedTable, string $key, string $value, string $now): void
    {
        /** @var PDO $pdo */
        $pdo = $this->pdo;
        $upd = $pdo->prepare(
            "UPDATE {$quotedTable} SET `setting_value` = :val, `updated_at` = :now WHERE `setting_key` = :key"
        );
        $upd->execute([':val' => $value, ':now' => $now, ':key' => $key]);
        if ($upd->rowCount() > 0) {
            return;
        }

        $existsStmt = $pdo->prepare("SELECT 1 FROM {$quotedTable} WHERE `setting_key` = :key LIMIT 1");
        $existsStmt->execute([':key' => $key]);
        if ($existsStmt->fetchColumn() !== false) {
            return;
        }

        [$type, $desc] = self::DEFINITIONS[$key] ?? ['string', 'Tax Engine setting'];
        $ins = $pdo->prepare(
            "INSERT INTO {$quotedTable} "
            . '(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, '
            . '`description`, `category`, `used_by`, `created_by`, `owner`) '
            . "VALUES (:key, :val, :type, 0, 0, :desc, 'general', 'TaxApplicationService', 1, 1)"
        );
        $ins->execute([':key' => $key, ':val' => $value, ':type' => $type, ':desc' => $desc]);
    }
}
