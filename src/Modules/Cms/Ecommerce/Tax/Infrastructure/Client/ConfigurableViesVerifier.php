<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Closure;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Cache\File\FileCache;

/**
 * SSRF-guarded EU VIES VAT verification connector driven strictly by `#80 Integrations`
 * (`s_mod_integrations_records` where `driver = 'vies_vat'` and `status = 'active'`).
 *
 * Caches VIES verdicts in PSR-16 (`shop.vies_cache_ttl_seconds`), returns safe `false` when
 * `inactive` or unconfigured, and enforces DNS-pinned `CURLOPT_RESOLVE` options via `SsrfGuard`.
 */
final class ConfigurableViesVerifier
{
    private ?string $lastConsultationNumber = null;
    private readonly CacheInterface $cache;

    /**
     * @param Closure(string, array<string, string>): array<string, mixed>|null $httpTransport
     * @param Closure(string): list<string>|null                                $dnsResolver
     */
    public function __construct(
        private readonly ?SqlCmsIntegrationConfigRepository $integrationRepo = null,
        private readonly ?Closure $httpTransport = null,
        private readonly ?Closure $dnsResolver = null,
        ?CacheInterface $cache = null
    ) {
        $cacheDir = rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/runtime/vies_cache';
        $this->cache = $cache ?? ($httpTransport !== null
            ? new ArrayCache()
            : new ApcuWithFileFallbackCache(
                (new FileCache($cacheDir))->withDirectoryLevel(0),
                'ammonly:vies:'
            ));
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
        $payload = [
            'countryCode' => strtoupper(trim($countryPrefix)),
            'vatNumber'   => preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($vatBody))) ?? '',
        ];
        $ttl = max(0, min(604800, (int) RuntimeSettingResolver::getFloat(
            'cms.vies_cache_ttl_seconds',
            default: 86400.0
        )));
        $cacheKey = 'vies_' . hash('sha256', $endpoint . '|' . $payload['countryCode'] . '|' . $payload['vatNumber']);
        $cachedVerdict = $this->tryReadCachedVerdict($cacheKey, $ttl);
        if ($cachedVerdict !== null) {
            return $cachedVerdict;
        }

        return $this->queryLiveEndpointAndCache($endpoint, $payload, $cacheKey, $ttl);
    }

    private function tryReadCachedVerdict(string $cacheKey, int $ttl): ?bool
    {
        if ($ttl <= 0) {
            return null;
        }
        $cached = $this->cache->get($cacheKey);
        if (!is_array($cached) || !isset($cached['valid'])) {
            return null;
        }
        $this->lastConsultationNumber = isset($cached['consult']) && is_string($cached['consult'])
            ? $cached['consult']
            : null;

        return (bool) $cached['valid'];
    }

    /** @param array{countryCode: string, vatNumber: string} $payload */
    private function queryLiveEndpointAndCache(string $endpoint, array $payload, string $cacheKey, int $ttl): bool
    {
        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($endpoint, false, $this->dnsResolver);
        } catch (InvalidArgumentException) {
            return false;
        }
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
        $hasAuthoritativeBool = is_bool($response['valid'] ?? null) || is_bool($response['isValid'] ?? null);
        if ($ttl > 0 && $hasAuthoritativeBool) {
            $this->cache->set($cacheKey, ['valid' => $isValid, 'consult' => $this->lastConsultationNumber], $ttl);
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
