<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Shop\Infrastructure\Repository\SqlShopIntegrationConfigRepository;
use Closure;
use InvalidArgumentException;

/**
 * SSRF-guarded EU VIES VAT verification connector driven strictly by `#80 Integrations`
 * (`s_mod_integrations_records` where `driver = 'vies_vat'` and `status = 'active'`).
 *
 * Returns a safe `false` result without initiating any outbound network request when `vies_vat`
 * is `inactive` or unconfigured, and enforces DNS-pinned `CURLOPT_RESOLVE` options via `SsrfGuard`.
 */
final class ConfigurableViesVerifier
{
    private ?string $lastConsultationNumber = null;

    /**
     * @param Closure(string, array<string, string>): array<string, mixed>|null $httpTransport
     * @param Closure(string): list<string>|null                                $dnsResolver
     */
    public function __construct(
        private readonly ?SqlShopIntegrationConfigRepository $integrationRepo = null,
        private readonly ?Closure $httpTransport = null,
        private readonly ?Closure $dnsResolver = null
    ) {
    }

    public function lastConsultationNumber(): ?string
    {
        return $this->lastConsultationNumber;
    }

    /**
     * Verifies intra-EU VAT activity via the active `vies_vat` integration and captures consultation number.
     */
    public function verify(string $countryPrefix, string $vatBody): bool
    {
        $this->lastConsultationNumber = null;
        $integration = $this->integrationRepo?->findActiveIntegration('vies_vat');
        $endpoint = is_array($integration) ? trim($integration['api_url']) : '';
        if ($endpoint === '') {
            return false;
        }

        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($endpoint, false, $this->dnsResolver);
        } catch (InvalidArgumentException) {
            return false;
        }

        $payload = [
            'countryCode' => strtoupper(trim($countryPrefix)),
            'vatNumber'   => strtoupper(trim($vatBody)),
        ];

        $response = $this->httpTransport !== null
            ? ($this->httpTransport)($endpoint, $payload)
            : $this->executeJsonPost($endpoint, $payload, $pinnedOptions);

        $isValid = ($response['valid'] ?? null) === true || ($response['isValid'] ?? null) === true;
        if ($isValid) {
            $consult = trim((string) (
                $response['requestIdentifier']
                ?? $response['consultationNumber']
                ?? $response['vies_consultation_number']
                ?? ''
            ));
            $this->lastConsultationNumber = $consult !== ''
                ? substr($consult, 0, 64)
                : sprintf('VIES-%s-%s', $payload['countryCode'], date('YmdHis'));
        }

        return $isValid;
    }

    /**
     * @param array<string, string> $payload
     * @param array<int, mixed>     $pinnedOptions
     * @return array<string, mixed>
     */
    private function executeJsonPost(string $endpoint, array $payload, array $pinnedOptions): array
    {
        $ch = function_exists('curl_init') ? curl_init($endpoint) : false;
        if ($ch === false) {
            return [];
        }
        $json = (string) json_encode($payload);
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $decoded = (is_string($raw) && $code >= 200 && $code < 300) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
