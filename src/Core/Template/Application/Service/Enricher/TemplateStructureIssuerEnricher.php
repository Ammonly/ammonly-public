<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Resolves issuing company identity and banking details from the active tier's organization
 * structure table (and settings fallback) with safe empty defaults when unconfigured
 * (zero hardcoded demo company names, tax IDs, or IBANs).
 */
final class TemplateStructureIssuerEnricher
{
    private const array EMPTY_ISSUER = [
        'id'                       => 0,
        'name'                     => '',
        'code'                     => '',
        'structure_type'           => '',
        'tax_identifier'           => '',
        'nip'                      => '',
        'email'                    => '',
        'phone'                    => '',
        'website'                  => '',
        'bank_name'                => '',
        'bank_account'             => '',
        'logo'                     => '',
        'address_street'           => '',
        'address_building_number'  => '',
        'address_apartment_number' => '',
        'address_postal_code'      => '',
        'address_city'             => '',
        'address_country'          => '',
        'address'                  => '',
    ];

    private const array STRUCTURE_SELECT_COLUMNS = [
        'id', 'name', 'code', 'structure_type', 'description', 'logo',
        'address_street', 'address_building_number', 'address_apartment_number',
        'address_postal_code', 'address_city', 'address_country',
        'tax_identifier', 'email', 'phone', 'website',
        'bank_account', 'bank_name', 'invoice_bank_accounts_json',
    ];

    private string $tablePrefix;
    /** @var array<string, mixed>|null */
    private ?array $cachedIssuer = null;

    public function __construct(private readonly ?PDO $pdo = null, ?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    /**
     * Resolves issuer identity details from the primary organizational structure record.
     *
     * @return array<string, mixed>
     */
    public function resolveIssuer(): array
    {
        if ($this->cachedIssuer !== null) {
            return $this->cachedIssuer;
        }
        $row = $this->queryPrimaryStructureRow();
        if ($row !== null && !empty($row['name'])) {
            return $this->cachedIssuer = $this->formatIssuerRow($row);
        }

        $fallback = self::EMPTY_ISSUER;
        $resolvedBase = AppUrlResolver::resolveBaseUrl(null, false);
        if ($resolvedBase !== '') {
            $fallback['website'] = $resolvedBase;
        }

        return $this->cachedIssuer = $fallback;
    }

    /** @return array<string, mixed>|null */
    private function queryPrimaryStructureRow(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $result = null;
        try {
            $rawTable = $this->tablePrefix . 'mod_structure_records';
            $table = SqlIdentifierValidator::quote($rawTable);
            $selectCols = $this->resolveSelectableStructureColumns($rawTable);
            if ($selectCols !== []) {
                $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectCols));
                $sql = "SELECT {$colSql} FROM {$table} "
                    . 'WHERE `special_access` = 1 AND `status` = \'active\' '
                    . 'ORDER BY CASE WHEN `structure_type` IN (\'headquarters\', \'company\') THEN 0 ELSE 1 END, '
                    . '`sort_order` ASC, `id` ASC LIMIT 1';
                $stmt = $this->pdo->query($sql);
                $row = ($stmt !== false) ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
                $result = is_array($row) ? $row : null;
            }
        } catch (Exception $e) {
            error_log('[TemplateStructureIssuerEnricher] Query error: ' . $e->getMessage());
        }

        return $result;
    }

    /** @return list<string> */
    private function resolveSelectableStructureColumns(string $rawTable): array
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return self::STRUCTURE_SELECT_COLUMNS;
        }
        $existing = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($existing === []) {
            return [];
        }

        return array_values(array_filter(
            self::STRUCTURE_SELECT_COLUMNS,
            static fn(string $col): bool => isset($existing[$col])
        ));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatIssuerRow(array $row): array
    {
        $taxId = trim((string)($row['tax_identifier'] ?? ''));
        $street = trim((string)($row['address_street'] ?? ''));
        $bld = trim((string)($row['address_building_number'] ?? ''));
        $apt = trim((string)($row['address_apartment_number'] ?? ''));
        $post = trim((string)($row['address_postal_code'] ?? ''));
        $city = trim((string)($row['address_city'] ?? ''));
        $country = trim((string)($row['address_country'] ?? ''));

        $bldApt = $bld;
        if ($apt !== '') {
            $bldApt = $bld !== '' ? "{$bld}/{$apt}" : $apt;
        }
        $line1 = trim($street . ($bldApt !== '' ? ' ' . $bldApt : ''));
        $line2 = trim($post . ($city !== '' ? ' ' . $city : ''));
        $parts = array_values(array_filter([$line1, $line2], static fn(string $p): bool => $p !== ''));
        $fullAddr = implode(', ', $parts);
        if ($country !== '' && ($fullAddr === '' || !str_contains($fullAddr, $country))) {
            $fullAddr = $fullAddr !== '' ? "{$fullAddr}, {$country}" : $country;
        }

        [$bankName, $bankAccount] = $this->resolveBankDetails($row);

        return [
            'id'                       => (int)($row['id'] ?? 0),
            'name'                     => trim((string)($row['name'] ?? '')),
            'code'                     => trim((string)($row['code'] ?? '')),
            'structure_type'           => trim((string)($row['structure_type'] ?? '')),
            'tax_identifier'           => $taxId,
            'nip'                      => $taxId,
            'email'                    => trim((string)($row['email'] ?? '')),
            'phone'                    => trim((string)($row['phone'] ?? '')),
            'website'                  => trim((string)($row['website'] ?? '')),
            'bank_name'                => $bankName,
            'bank_account'             => $bankAccount,
            'logo'                     => trim((string)($row['logo'] ?? '')),
            'address_street'           => $street,
            'address_building_number'  => $bld,
            'address_apartment_number' => $apt,
            'address_postal_code'      => $post,
            'address_city'             => $city,
            'address_country'          => $country,
            'address'                  => $fullAddr,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string}
     */
    private function resolveBankDetails(array $row): array
    {
        $bankName = trim((string)($row['bank_name'] ?? ''));
        $bankAccount = trim((string)($row['bank_account'] ?? ''));
        if ($bankAccount !== '' && $bankName !== '') {
            return [$bankName, $bankAccount];
        }

        $rawJson = $row['invoice_bank_accounts_json'] ?? null;
        if (is_string($rawJson) && trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                [$jsonBankName, $jsonBankAccount] = $this->extractPrimaryBankFromJson($decoded);
                if ($bankName === '') {
                    $bankName = $jsonBankName;
                }
                if ($bankAccount === '') {
                    $bankAccount = $jsonBankAccount;
                }
            }
        }

        return [$bankName, $bankAccount];
    }

    /**
     * @param array<mixed> $accounts
     * @return array{0: string, 1: string}
     */
    private function extractPrimaryBankFromJson(array $accounts): array
    {
        $fallback = ['', ''];
        foreach ($accounts as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $iban = trim((string)($entry['iban'] ?? $entry['bank_account'] ?? $entry['account_number'] ?? ''));
            $name = trim((string)($entry['bank_name'] ?? $entry['name'] ?? ''));
            if ($iban === '' && $name === '') {
                continue;
            }
            if (!empty($entry['is_default'])) {
                return [$name, $iban];
            }
            if ($fallback === ['', '']) {
                $fallback = [$name, $iban];
            }
        }

        return $fallback;
    }
}
