<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use PDO;

/**
 * Infrastructure SQL repository upserting official EU OSS destination VAT matrices
 * (`standard`, `reduced`, `super_reduced`, `parking`) into `{prefix}mod_tax_rates_records`.
 */
final readonly class SqlEuOssVatRateMatrixRepository
{
    public function __construct(
        private PDO $pdo,
        private ?string $tablePrefix = null,
    ) {
    }

    /**
     * @param array<string, array<string, float>> $ratesByCountry
     */
    public function upsertMatrix(array $ratesByCountry): int
    {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $this->tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix()
        );
        $rawTable = $prefix . 'mod_tax_rates_records';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $hasClassAndCountry = isset($cols['tax_class'], $cols['country_code']);

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        $committed = false;
        $upserted = 0;

        try {
            $upserted = $this->persistFetchedMatrix($ratesByCountry, $quotedTable, $cols, $hasClassAndCountry);
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $committed = true;
        } finally {
            if ($ownsTx && !$committed && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        SqlTaxRateRepository::clearCache();

        return $upserted;
    }

    /**
     * @param array<string, array<string, float>> $ratesByCountry
     * @param array<string, mixed>                $cols
     */
    private function persistFetchedMatrix(
        array $ratesByCountry,
        string $quotedTable,
        array $cols,
        bool $hasClassAndCountry,
    ): int {
        $upserted = 0;
        foreach ($ratesByCountry as $cc => $classRates) {
            if (preg_match('/^[A-Z]{2}$/', (string) $cc) !== 1 || !is_array($classRates)) {
                continue;
            }
            $upserted += $this->persistCountryRates(
                $quotedTable,
                $cols,
                $hasClassAndCountry,
                (string) $cc,
                $classRates
            );
        }

        return $upserted;
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, float> $classRates
     */
    private function persistCountryRates(
        string $quotedTable,
        array $cols,
        bool $hasClassAndCountry,
        string $cc,
        array $classRates,
    ): int {
        $count = 0;
        foreach ($classRates as $rawClass => $rateVal) {
            $taxClass = TaxRateClass::tryNormalize((string) $rawClass);
            if ($taxClass === null || !is_numeric($rateVal) || (float) $rateVal <= 0.0) {
                continue;
            }
            $this->upsertSingleOssRate(
                $quotedTable,
                $cols,
                $hasClassAndCountry,
                $cc,
                $taxClass,
                round((float) $rateVal, 2)
            );
            $count++;
        }

        return $count;
    }

    /** @param array<string, mixed> $cols */
    private function upsertSingleOssRate(
        string $quotedTable,
        array $cols,
        bool $hasClassAndCountry,
        string $cc,
        TaxRateClass $taxClass,
        float $ratePercent,
    ): void {
        $taxCode = 'OSS_' . $cc . $taxClass->ossCodeSuffix();
        $labelClass = ucwords(str_replace('_', '-', $taxClass->value));
        $taxName = sprintf('EU OSS %s %s VAT', $cc, $labelClass);
        $note = sprintf('EU OSS VAT (%s)', $cc);

        $existing = $this->findExistingOssRow($quotedTable, $cols, $hasClassAndCountry, $taxCode, $cc, $taxClass);
        if ($existing !== null) {
            if (isset($existing['special_access']) && (int) $existing['special_access'] !== 1) {
                return;
            }
            $setParts = ['`rate_percent` = :rate', '`tax_name` = :name'];
            $params = [':rate' => $ratePercent, ':name' => $taxName, ':id' => (int) $existing['id']];
            if ($hasClassAndCountry) {
                $setParts[] = '`tax_class` = :cls';
                $setParts[] = '`country_code` = :cc';
                $params[':cls'] = $taxClass->value;
                $params[':cc'] = $cc;
            }
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET " . implode(', ', $setParts) . ' WHERE `id` = :id'
            );
            $stmt->execute($params);

            return;
        }

        $insertCols = ['`tax_code`', '`tax_name`', '`rate_percent`', '`calculation_mode`', '`tax_status`'];
        $placeholders = [':code', ':name', ':rate', "'exclusive'", "'standard'"];
        $params = [':code' => $taxCode, ':name' => $taxName, ':rate' => $ratePercent];

        if ($hasClassAndCountry) {
            $insertCols[] = '`tax_class`';
            $insertCols[] = '`country_code`';
            $placeholders[] = ':cls';
            $placeholders[] = ':cc';
            $params[':cls'] = $taxClass->value;
            $params[':cc'] = $cc;
        }
        if ($cols === [] || isset($cols['legal_exemption_note'])) {
            $insertCols[] = '`legal_exemption_note`';
            $placeholders[] = ':note';
            $params[':note'] = $note;
        }
        if ($cols === [] || isset($cols['fiscal_code'])) {
            $insertCols[] = '`fiscal_code`';
            $placeholders[] = ':fcode';
            $params[':fcode'] = $taxCode;
        }

        $sql = "INSERT INTO {$quotedTable} (" . implode(', ', $insertCols)
            . ') VALUES (' . implode(', ', $placeholders) . ')';
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $cols
     * @return array<string, mixed>|null
     */
    private function findExistingOssRow(
        string $quotedTable,
        array $cols,
        bool $hasClassAndCountry,
        string $taxCode,
        string $cc,
        TaxRateClass $taxClass,
    ): ?array {
        $accessCol = ($cols === [] || isset($cols['special_access'])) ? ', `special_access`' : '';
        if ($hasClassAndCountry) {
            $stmt = $this->pdo->prepare(
                "SELECT `id`{$accessCol} FROM {$quotedTable} "
                . 'WHERE `tax_code` = :code OR (`country_code` = :cc AND `tax_class` = :cls) '
                . 'ORDER BY (`tax_code` = :code_exact) DESC, `id` ASC LIMIT 1'
            );
            $stmt->execute([
                ':code' => $taxCode,
                ':cc' => $cc,
                ':cls' => $taxClass->value,
                ':code_exact' => $taxCode,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT `id`{$accessCol} FROM {$quotedTable} WHERE `tax_code` = :code LIMIT 1"
            );
            $stmt->execute([':code' => $taxCode]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
