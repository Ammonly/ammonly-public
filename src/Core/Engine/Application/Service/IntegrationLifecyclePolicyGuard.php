<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Infrastructure\Repository\SqlEngineSystemPolicyRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Enforces `#80 Integrations` configuration readiness and mutual-exclusion invariants
 * (at most one active exchange-rate provider `nbp_rates_a` or `ecb_rates` per tier).
 */
final readonly class IntegrationLifecyclePolicyGuard
{
    private const array KEYLESS_URL_DRIVERS = [
        'osm_geocoding',
        'urlhaus',
        'nbp_rates_a',
        'ecb_rates',
        'haveibeenpwned',
        'vies_vat',
        'mf_whitelist',
    ];

    private const array SELF_HOSTED_FEED_DRIVERS = [
        'ceneo_feed',
        'google_merchant_feed',
        'ai_commerce_feed',
    ];

    private const array MUTUALLY_EXCLUSIVE_RATE_DRIVERS = [
        'nbp_rates_a',
        'ecb_rates',
    ];

    public function __construct(
        private ?PDO $pdo = null
    ) {
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     * @throws ValidationException
     */
    public function enforce(array &$data, ?array $snapshot = null, ?string $tableName = null): void
    {
        $apiKey = trim((string) ($data['api_key'] ?? $snapshot['api_key'] ?? ''));
        $apiUrl = trim((string) ($data['api_url'] ?? $snapshot['api_url'] ?? ''));
        $driver = trim((string) ($data['driver'] ?? $snapshot['driver'] ?? ''));
        $allowLan = !empty($data['allow_private_network'] ?? $snapshot['allow_private_network'] ?? 0);

        $isFeed = in_array($driver, self::SELF_HOSTED_FEED_DRIVERS, true);
        $isKeylessUrl = in_array($driver, self::KEYLESS_URL_DRIVERS, true)
            || ($driver === 'openai_compatible' && $allowLan);
        $hasValidKey = $apiKey !== '' && !str_starts_with($apiKey, 'demo_key_');
        $isIndexNowReady = $driver === 'indexnow' && $hasValidKey && $apiUrl !== '';
        $isTinyAsrReady = $driver === 'tinyasr_local' && $this->isTinyAsrConfigured($data, $snapshot);
        $isStandardReady = !in_array($driver, ['indexnow', 'tinyasr_local'], true)
            && ($hasValidKey || ($isKeylessUrl && $apiUrl !== ''));
        $isConfigured = $isFeed || $isIndexNowReady || $isTinyAsrReady || $isStandardReady;

        $data['setup_status'] = $isConfigured ? 'configured' : 'requires_configuration';
        $effectiveStatus = (string) ($data['status'] ?? $snapshot['status'] ?? 'inactive');
        if ($effectiveStatus !== 'active') {
            return;
        }

        if (!$isConfigured) {
            $message = $driver === 'tinyasr_local'
                ? 'Cannot activate TinyASR before installing and enabling at least one language pack.'
                : 'Cannot activate an integration that requires configuration. '
                    . 'Please enter a valid API key or endpoint URL before activating the service.';
            throw new ValidationException(['status' => $message]);
        }

        if (in_array($driver, self::MUTUALLY_EXCLUSIVE_RATE_DRIVERS, true)) {
            $currentId = (int) ($snapshot['id'] ?? $data['id'] ?? 0);
            $this->assertSingleActiveCurrencyProvider($driver, $currentId, $tableName);
        }
    }

    private function assertSingleActiveCurrencyProvider(string $driver, int $currentId, ?string $tableName): void
    {
        if ($this->pdo === null) {
            return;
        }

        $resolvedTable = ($tableName !== null && trim($tableName) !== '')
            ? trim($tableName)
            : ((new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix() . 'mod_integrations_records');
        $otherDriver = (new SqlEngineSystemPolicyRepository($this->pdo))
            ->findOtherActiveExchangeRateDriver($resolvedTable, $currentId);

        if ($otherDriver !== null && $otherDriver !== $driver) {
            throw new ValidationException([
                'status' => sprintf(
                    'Only one currency exchange rate integration can be active on this tier at a time '
                    . '(%s is currently active). Disable %s first before activating %s.',
                    $otherDriver,
                    $otherDriver,
                    $driver
                ),
            ]);
        }
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function isTinyAsrConfigured(array $data, ?array $snapshot): bool
    {
        $rawParams = $data['config_parameters'] ?? $snapshot['config_parameters'] ?? null;
        $params = [];
        if (is_array($rawParams)) {
            $params = $rawParams;
        } elseif (is_string($rawParams) && trim($rawParams) !== '') {
            try {
                $decoded = json_decode($rawParams, true, 16, JSON_THROW_ON_ERROR);
                $params = is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                return false;
            }
        }

        $langs = $params['enabled_languages'] ?? [];
        if (!is_array($langs) || $langs === []) {
            return false;
        }

        return !empty($params['packs_ready']);
    }
}
