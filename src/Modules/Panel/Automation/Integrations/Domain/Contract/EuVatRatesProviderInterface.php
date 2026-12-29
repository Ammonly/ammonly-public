<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;

/**
 * Contract for official EU destination VAT rate matrix providers (e.g. European Commission TEDB).
 */
interface EuVatRatesProviderInterface
{
    public function getDriver(): string;

    /**
     * Fetches official EU member-state VAT rates grouped by country ISO code and canonical tax class
     * (`standard`, `reduced`, `super_reduced`, `parking`).
     *
     * @param list<string> $memberStates Optional subset of ISO 3166-1 alpha-2 member-state codes (`EL` for Greece).
     * @return array{
     *     situation_on: string,
     *     source: string,
     *     rates_by_country: array<string, array<string, float>>
     * }
     * @throws ExchangeRatesException When the integration is inactive, unreachable, or returns invalid XML/SOAP Fault.
     */
    public function fetchEuVatRates(?string $situationOn = null, array $memberStates = []): array;
}
