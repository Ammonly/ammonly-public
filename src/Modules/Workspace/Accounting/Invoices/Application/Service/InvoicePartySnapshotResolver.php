<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\TaxIdentifierKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use App\Shared\Domain\Country\IsoCountryCatalog;

/**
 * Resolves buyer (B2B COMP with NIP/EU-VAT/Foreign-ID/No-ID vs B2C PERS), seller (`#82` Structure + `#110` Bank
 * Account + `KRS`/`REGON`/`BDO`), and fiscal exchange-rate snapshots without fabricated address/country fallbacks.
 */
final readonly class InvoicePartySnapshotResolver
{
    private FiscalExchangeRateResolver $fxResolver;

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        ?FiscalExchangeRateResolver $fxResolver = null,
    ) {
        $this->fxResolver = $fxResolver ?? ($repository instanceof SqlInvoicePersistenceRepository
            ? new FiscalExchangeRateResolver($repository->pdo(), $repository->prefix())
            : new FiscalExchangeRateResolver());
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $options
     * @param array<string, mixed> $sellerSnapshot
     */
    public function resolveOrderCurrency(array $order, array $options, array $sellerSnapshot): string
    {
        $raw = strtoupper(trim((string) (
            $options['currency'] ?? $order['currency'] ?? $sellerSnapshot['currency'] ?? ''
        )));
        if ($raw === '') {
            throw InvoiceDomainException::validationFailed([
                'missing_order_currency: Order currency must be explicitly configured.',
            ]);
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $options
     */
    public function resolveEffectiveSaleDate(array $order, array $options, ?string $fallbackToday = null): string
    {
        return $this->fxResolver->resolveEffectiveSaleDate($order, $options, $fallbackToday);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $options
     * @param array<string, mixed> $sellerSnapshot
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    public function resolveFiscalExchangeRate(
        array $order,
        array $options,
        string $currency,
        array $sellerSnapshot,
        ?ExchangeRatesProviderInterface $provider = null,
    ): array {
        return $this->fxResolver->resolve($order, $options, $currency, $sellerSnapshot, $provider);
    }

    /**
     * @param array<string, mixed> $order
     * @return array{0: BuyerEntityType, 1: CalculationBasis, 2: array<string, mixed>}
     */
    public function resolveBuyerProfile(array $order): array
    {
        $existingSnap = CounterpartyRolesTransformer::decodeSnapshot($order['buyer_snapshot_json'] ?? null);
        $companyId = (int) ($order['company_id'] ?? 0);
        $contactId = (int) ($order['account_id'] ?? $order['contact_id'] ?? 0);
        if ($existingSnap !== [] && !empty($existingSnap['name'])) {
            $isPerson = (($order['buyer_entity_type'] ?? '') === BuyerEntityType::Person->value)
                || ($companyId <= 0 && $contactId > 0);
            $type = $isPerson ? BuyerEntityType::Person : BuyerEntityType::Company;
            $basis = $isPerson ? CalculationBasis::Gross : CalculationBasis::Net;

            return [$type, $basis, $existingSnap];
        }

        $company = $companyId > 0 ? $this->repository->findCompanyById($companyId) : null;
        if ($company !== null) {
            return [BuyerEntityType::Company, CalculationBasis::Net, $this->buildCompanyBuyerSnapshot($company)];
        }

        $contact = $contactId > 0 ? $this->repository->findContactById($contactId) : null;

        return [BuyerEntityType::Person, CalculationBasis::Gross, $this->buildPersonBuyerSnapshot($contact)];
    }

    /**
     * @param array<string, mixed> $company
     * @return array<string, mixed>
     */
    public function buildCompanyBuyerSnapshot(array $company): array
    {
        $country = self::normalizeCountryCode($company['address_country'] ?? null);
        $rawTaxId = trim((string) ($company['tax_identifier'] ?? ''));
        $kind = TaxIdentifierKind::inferFromRaw(
            isset($company['tax_identifier_kind']) ? (string) $company['tax_identifier_kind'] : null,
            $rawTaxId,
            $country
        );

        $snapshot = [
            'entity_type' => 'company',
            'source_id' => isset($company['id']) ? (int) $company['id'] : null,
            'tax_id_kind' => $kind->value,
            'nip' => '',
            'eu_code' => '',
            'eu_vat_id' => '',
            'foreign_tax_id' => '',
            'internal_id' => '',
            'no_tax_id' => $kind === TaxIdentifierKind::None,
            'name' => trim((string) ($company['name'] ?? '')),
            'country_code' => $country,
            'street' => trim(((string) ($company['address_street'] ?? '')) . ' '
                . ((string) ($company['address_building_number'] ?? ''))),
            'postal_code' => trim((string) ($company['address_postal_code'] ?? '')),
            'city' => trim((string) ($company['address_city'] ?? '')),
            'address_line_1' => self::formatAddressLine($company),
            'eori' => trim((string) ($company['eori_number'] ?? '')),
            'gln' => trim((string) ($company['gln_number'] ?? '')),
            'customer_code' => trim((string) ($company['customer_code'] ?? '')),
            'email' => trim((string) ($company['email'] ?? '')),
            'phone' => trim((string) ($company['phone'] ?? '')),
            'jst_flag' => (int) ($company['jst_flag'] ?? 2) === 1 ? 1 : 2,
            'gv_flag' => (int) ($company['vat_group_gv_flag'] ?? 2) === 1 ? 1 : 2,
            'is_related_party_tp' => ((int) ($company['is_related_party_tp'] ?? 0)) === 1,
        ];

        return $this->populatePolymorphicTaxFields($snapshot, $kind, $rawTaxId, $country);
    }

    /** @return array<string, mixed> */
    public function resolveSellerSnapshot(
        ?int $structureId,
        ?int $explicitBankAccountId = null,
        string $currency = '',
    ): array {
        $structure = $this->repository->findDefaultStructure($structureId);
        $baseCurrency = $this->fxResolver->resolveConfiguredBaseCurrency();
        if ($structure === null) {
            $empty = [
                'structure_id' => null,
                'nip' => '',
                'name' => '',
                'country_code' => '',
                'address_line_1' => '',
                'issue_place' => null,
                'iban' => null,
                'bank_account_id' => null,
            ];
            if ($baseCurrency !== '') {
                $empty['base_currency'] = $baseCurrency;
            }

            return $empty;
        }

        $resolvedStructureId = (int) $structure['id'];
        $bankAccount = $this->resolveBankAccount($structure, $resolvedStructureId, $explicitBankAccountId, $currency);

        $snapshot = [
            'structure_id' => $resolvedStructureId,
            'nip' => trim((string) ($structure['tax_identifier'] ?? '')),
            'name' => trim((string) ($structure['full_legal_name'] ?? $structure['name'] ?? '')),
            'full_legal_name' => trim((string) ($structure['full_legal_name'] ?? $structure['name'] ?? '')),
            'eu_vat_prefix' => strtoupper(trim((string) ($structure['eu_vat_prefix'] ?? ''))),
            'eori' => trim((string) ($structure['eori_number'] ?? '')),
            'krs' => trim((string) ($structure['krs_number'] ?? '')),
            'regon' => trim((string) ($structure['regon_number'] ?? '')),
            'bdo' => trim((string) ($structure['bdo_number'] ?? '')),
            'taxpayer_status_code' => $structure['taxpayer_status_code'] ?? null,
            'country_code' => self::normalizeCountryCode($structure['address_country'] ?? null),
            'address_line_1' => self::formatAddressLine($structure),
            'issue_place' => $structure['default_issue_place'] ?? ($structure['address_city'] ?? null),
            'bank_account_id' => $bankAccount['id'] ?? null,
            'iban' => $bankAccount['iban'] ?? null,
            'swift' => $bankAccount['swift'] ?? null,
            'bank_name' => $bankAccount['bank_name'] ?? null,
            'own_bank_account_type' => $bankAccount['own_bank_account_type'] ?? null,
            'account_description' => $bankAccount['account_description'] ?? null,
        ];
        if ($baseCurrency !== '') {
            $snapshot['base_currency'] = $baseCurrency;
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed>|null $contact
     * @return array<string, mixed>
     */
    private function buildPersonBuyerSnapshot(?array $contact): array
    {
        $fullName = $contact !== null
            ? trim(((string) ($contact['first_name'] ?? '')) . ' ' . ((string) ($contact['last_name'] ?? '')))
            : '';

        return [
            'entity_type' => 'person',
            'source_id' => $contact !== null && isset($contact['id']) ? (int) $contact['id'] : null,
            'tax_id_kind' => TaxIdentifierKind::None->value,
            'nip' => '',
            'no_tax_id' => true,
            'name' => $fullName,
            'country_code' => self::normalizeCountryCode($contact['address_country'] ?? null),
            'street' => $contact !== null ? trim((string) ($contact['address_street'] ?? '')) : '',
            'postal_code' => $contact !== null ? trim((string) ($contact['address_postal_code'] ?? '')) : '',
            'city' => $contact !== null ? trim((string) ($contact['address_city'] ?? '')) : '',
            'address_line_1' => $contact !== null ? self::formatAddressLine($contact) : '',
            'email' => $contact !== null ? trim((string) ($contact['email'] ?? '')) : '',
            'phone' => $contact !== null ? trim((string) ($contact['phone'] ?? '')) : '',
            'jst_flag' => 2,
            'gv_flag' => 2,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function populatePolymorphicTaxFields(
        array $snapshot,
        TaxIdentifierKind $kind,
        string $rawTaxId,
        string $country,
    ): array {
        $compact = (string) preg_replace('/[\s\-]/', '', strtoupper($rawTaxId));
        if ($kind === TaxIdentifierKind::Nip) {
            $snapshot['nip'] = str_starts_with($compact, 'PL') ? substr($compact, 2) : $compact;
            if ($snapshot['country_code'] === '') {
                $snapshot['country_code'] = 'PL';
            }
        } elseif ($kind === TaxIdentifierKind::EuVat) {
            $prefix = preg_match('/^[A-Z]{2}/', $compact) === 1 ? substr($compact, 0, 2) : $country;
            $number = preg_match('/^[A-Z]{2}/', $compact) === 1 ? substr($compact, 2) : $compact;
            $snapshot['eu_code'] = $prefix;
            $snapshot['eu_vat_id'] = $number;
        } elseif ($kind === TaxIdentifierKind::InternalId) {
            $snapshot['internal_id'] = strtoupper(trim($rawTaxId));
        } elseif ($kind === TaxIdentifierKind::Other) {
            $snapshot['foreign_tax_id'] = trim($rawTaxId);
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $structure
     * @return array<string, mixed>
     */
    private function resolveBankAccount(
        array $structure,
        int $structureId,
        ?int $explicitBankAccountId,
        string $currency,
    ): array {
        $targetId = $explicitBankAccountId ?? (!empty($structure['default_bank_account_id'])
            ? (int) $structure['default_bank_account_id']
            : 0);
        $relRow = $targetId > 0
            ? $this->repository->findBankAccountById($targetId)
            : $this->repository->findDefaultBankAccount($structureId, $currency);

        if ($relRow !== null && !empty($relRow['account_number_iban'])) {
            return [
                'id' => (int) $relRow['id'],
                'iban' => (string) $relRow['account_number_iban'],
                'swift' => $relRow['swift_bic'] ?? null,
                'bank_name' => $relRow['bank_name'] ?? null,
                'own_bank_account_type' => $relRow['own_bank_account_type'] ?? null,
                'account_description' => $relRow['invoice_account_description'] ?? null,
            ];
        }

        $legacyAccounts = json_decode((string) ($structure['invoice_bank_accounts_json'] ?? '[]'), true);
        $legacyFirst = is_array($legacyAccounts) && isset($legacyAccounts[0]) && is_array($legacyAccounts[0])
            ? $legacyAccounts[0]
            : [];

        return [
            'id' => null,
            'iban' => $legacyFirst['iban'] ?? null,
            'swift' => $legacyFirst['swift'] ?? null,
            'bank_name' => $legacyFirst['bank_name'] ?? null,
            'own_bank_account_type' => $legacyFirst['own_bank_account_type'] ?? null,
            'account_description' => $legacyFirst['account_description'] ?? null,
        ];
    }

    private static function normalizeCountryCode(mixed $raw): string
    {
        return is_scalar($raw) ? IsoCountryCatalog::normalizeToCode((string) $raw) : '';
    }

    /** @param array<string, mixed> $row */
    private static function formatAddressLine(array $row): string
    {
        $street = trim((string) ($row['address_street'] ?? ''));
        $bldg = trim((string) ($row['address_building_number'] ?? ''));
        $apt = trim((string) ($row['address_apartment_number'] ?? ''));
        $bldgFull = $apt !== '' && $bldg !== '' ? ($bldg . '/' . $apt) : $bldg;
        $addr1 = trim($street . ' ' . $bldgFull);
        $addr2 = trim(((string) ($row['address_postal_code'] ?? '')) . ' ' . ((string) ($row['address_city'] ?? '')));

        return trim($addr1 . ($addr1 !== '' && $addr2 !== '' ? ', ' : '') . $addr2);
    }
}
