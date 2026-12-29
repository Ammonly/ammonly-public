<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;

/**
 * Contract for external Company / Tax Registry drivers (`vies_vat`, `mf_whitelist`, `gus_bir1`).
 *
 * Implementations MUST NOT hardcode any external URL or domain; the target `$apiUrl` and `$apiKey`
 * are supplied strictly from `p_mod_integrations_records` and executed through an SSRF-guarded
 * HTTP transport closure.
 *
 * @package App\Modules\Panel\Automation\Integrations\Domain\Contract
 */
interface EntityRegistryDriverInterface
{
    /**
     * Returns the machine driver key matching `p_mod_integrations_records.driver`.
     */
    public function getDriverKey(): string;

    /**
     * Queries the configured registry endpoint and normalizes canonical entity fields.
     *
     * @param array<string, mixed>                                                            $config
     * @param Closure(string, string, array<string, string>, string|null): array<string, mixed> $httpCaller
     * @return array<string, mixed>|null Canonical entity data or null when no entity matched.
     */
    public function lookup(
        string $identifier,
        string $apiUrl,
        ?string $apiKey,
        array $config,
        Closure $httpCaller,
    ): ?array;
}
