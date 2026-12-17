<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Integrations\Infrastructure\Currency\NbpExchangeRatesClient;
use App\Modules\User\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use DateTimeImmutable;

/**
 * Resolves buyer (B2B COMP / B2C PERS), seller (Organization Structure), and fiscal currency
 * exchange-rate snapshots for CRM invoices.
 */
final readonly class InvoicePartySnapshotResolver
{
    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
    ) {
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
        $explicitRate = trim((string) ($options['exchange_rate'] ?? ''));
        if ($explicitRate !== '') {
            return [
                $explicitRate,
                isset($options['currency_rate_date']) ? (string) $options['currency_rate_date'] : null,
                isset($options['currency_table_no']) ? (string) $options['currency_table_no'] : null,
            ];
        }

        $baseCurrency = strtoupper(trim((string) (
            $options['base_currency'] ?? $sellerSnapshot['base_currency'] ?? ''
        )));
        $providerResolved = ($provider !== null && ($baseCurrency === '' || $currency !== $baseCurrency))
            ? $this->fetchRateFromProvider($provider, $currency, $options)
            : null;

        return $providerResolved ?? [
            (string) ($order['exchange_rate'] ?? '1.000000'),
            isset($order['currency_rate_date']) ? (string) $order['currency_rate_date'] : null,
            isset($order['currency_table_no']) ? (string) $order['currency_table_no'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function fetchRateFromProvider(
        ExchangeRatesProviderInterface $provider,
        string $currency,
        array $options,
    ): ?array {
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $taxPoint = (string) ($options['sale_date'] ?? $options['issue_date'] ?? $today);
        $fetched = $provider instanceof NbpExchangeRatesClient
            ? $provider->fetchExchangeRates($taxPoint)
            : $provider->fetchExchangeRates();
        $decMap = is_array($fetched['rates_decimal'] ?? null) ? $fetched['rates_decimal'] : [];
        if (isset($decMap[$currency])) {
            return [
                (string) $decMap[$currency],
                (string) ($fetched['effective_date'] ?? ''),
                (string) ($fetched['table'] ?? ''),
            ];
        }
        if (isset($fetched['rates'][$currency])) {
            return [
                number_format((float) $fetched['rates'][$currency], 6, '.', ''),
                (string) ($fetched['effective_date'] ?? ''),
                (string) ($fetched['table'] ?? ''),
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $order
     * @return array{0: BuyerEntityType, 1: CalculationBasis, 2: array<string, mixed>}
     */
    public function resolveBuyerProfile(array $order): array
    {
        $companyId = (int) ($order['company_id'] ?? 0);
        $company = $companyId > 0 ? $this->repository->findCompanyById($companyId) : null;
        $nip = $company !== null ? trim((string) ($company['tax_identifier'] ?? '')) : '';

        if ($company !== null && $nip !== '') {
            return [BuyerEntityType::Company, CalculationBasis::Net, $this->buildCompanyBuyerSnapshot($company, $nip)];
        }

        $contactId = (int) ($order['account_id'] ?? 0);
        $contact = $contactId > 0 ? $this->repository->findContactById($contactId) : null;

        return [BuyerEntityType::Person, CalculationBasis::Gross, $this->buildPersonBuyerSnapshot($contact, $company)];
    }

    /**
     * @param array<string, mixed> $company
     * @return array<string, mixed>
     */
    private function buildCompanyBuyerSnapshot(array $company, string $nip): array
    {
        return [
            'nip'            => $nip,
            'name'           => (string) ($company['name'] ?? 'Company'),
            'country_code'   => self::resolveCountryCode($company['address_country'] ?? null),
            'address_line_1' => self::formatAddressLine($company),
            'jst_flag'       => 2,
            'gv_flag'        => 2,
        ];
    }

    /**
     * @param array<string, mixed>|null $contact
     * @param array<string, mixed>|null $company
     * @return array<string, mixed>
     */
    private function buildPersonBuyerSnapshot(?array $contact, ?array $company): array
    {
        $fullName = $contact !== null
            ? trim(((string) ($contact['first_name'] ?? '')) . ' ' . ((string) ($contact['last_name'] ?? '')))
            : '';
        $addrLine = $contact !== null
            ? trim(((string) ($contact['address_street'] ?? '')) . ' ' . ((string) ($contact['address_city'] ?? '')))
            : '';

        return [
            'nip'            => '',
            'no_tax_id'      => true,
            'name'           => $fullName !== '' ? $fullName : ((string) ($company['name'] ?? 'Individual Buyer')),
            'country_code'   => self::resolveCountryCode($contact['address_country'] ?? null),
            'address_line_1' => $addrLine !== '' ? $addrLine : 'Poland',
            'jst_flag'       => 2,
            'gv_flag'        => 2,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveSellerSnapshot(?int $structureId): array
    {
        $structure = $this->repository->findDefaultStructure($structureId);
        if ($structure === null) {
            return [
                'structure_id' => null, 'nip' => '', 'name' => 'Default Organization',
                'country_code' => 'PL', 'address_line_1' => 'Poland', 'issue_place' => null, 'iban' => null,
            ];
        }

        $accounts = json_decode((string) ($structure['invoice_bank_accounts_json'] ?? '[]'), true);
        $iban = is_array($accounts) && isset($accounts[0]['iban']) ? (string) $accounts[0]['iban'] : null;

        return [
            'structure_id'   => (int) $structure['id'],
            'nip'            => (string) ($structure['tax_identifier'] ?? ''),
            'name'           => (string) ($structure['name'] ?? 'Organization'),
            'country_code'   => self::resolveCountryCode($structure['address_country'] ?? null),
            'address_line_1' => self::formatAddressLine($structure),
            'issue_place'    => $structure['default_issue_place'] ?? ($structure['address_city'] ?? null),
            'iban'           => $iban,
        ];
    }

    private static function resolveCountryCode(mixed $raw): string
    {
        $upper = strtoupper(trim((string) ($raw ?? '')));

        return $upper !== '' ? $upper : 'PL';
    }

    /** @param array<string, mixed> $row */
    private static function formatAddressLine(array $row): string
    {
        $street = (string) ($row['address_street'] ?? '');
        $bldg = (string) ($row['address_building_number'] ?? '');
        $addr1 = trim($street . ' ' . $bldg);
        $addr2 = trim(((string) ($row['address_postal_code'] ?? '')) . ' ' . ((string) ($row['address_city'] ?? '')));
        $combined = trim($addr1 . ($addr2 !== '' ? ', ' . $addr2 : ''));

        return $combined !== '' ? $combined : 'Poland';
    }
}
