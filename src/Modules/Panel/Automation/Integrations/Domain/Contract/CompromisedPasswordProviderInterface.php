<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for breached / compromised password detection providers (HaveIBeenPwned, etc.).
 *
 * Implements NIST SP 800-63B and OWASP ASVS v5 requirements for password breach inspection.
 */
interface CompromisedPasswordProviderInterface
{
    /**
     * Unique driver machine name matching registered integrations driver.
     */
    public function getDriver(): string;

    /**
     * Inspects whether the given password exists in known breach datasets.
     *
     * @param string               $password Plain text password candidate.
     * @param string|null          $apiUrl   Optional API endpoint URL override.
     * @param array<string, mixed> $config   Custom parameters from config_parameters JSON.
     * @return bool True if password is known to be compromised, false otherwise.
     */
    public function isCompromised(string $password, ?string $apiUrl = null, array $config = []): bool;
}
