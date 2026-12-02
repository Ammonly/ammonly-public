<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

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
        $isStandardReady = $driver !== 'indexnow' && ($hasValidKey || ($isKeylessUrl && $apiUrl !== ''));
        $isConfigured = $isFeed || $isIndexNowReady || $isStandardReady;

        $data['setup_status'] = $isConfigured ? 'configured' : 'requires_configuration';
        $effectiveStatus = (string) ($data['status'] ?? $snapshot['status'] ?? 'inactive');
        if ($effectiveStatus !== 'active') {
            return;
        }

        if (!$isConfigured) {
            throw new ValidationException([
                'status' => 'Cannot activate an integration that requires configuration. '
                    . 'Please enter a valid API key or endpoint URL before activating the service.',
            ]);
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

        try {
            $quotedTable = SqlIdentifierValidator::quote($resolvedTable);
            $stmt = $this->pdo->prepare(
                "SELECT `driver` FROM {$quotedTable} "
                . "WHERE `driver` IN ('nbp_rates_a', 'ecb_rates') "
                . "AND `status` = 'active' AND `special_access` = 1 "
                . 'AND `id` <> :id LIMIT 1'
            );
            $stmt->execute([':id' => $currentId]);
            $otherDriver = $stmt->fetchColumn();
        } catch (PDOException) {
            return;
        }

        if (is_string($otherDriver) && $otherDriver !== '' && $otherDriver !== $driver) {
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
}
