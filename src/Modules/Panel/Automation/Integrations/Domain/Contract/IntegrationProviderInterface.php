<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for external security integration providers (AbuseIPDB, VirusTotal, Google Safe Browsing, etc.).
 */
interface IntegrationProviderInterface
{
    /**
     * Unique driver machine name matching registered integrations driver.
     *
     * @return string
     */
    public function getDriver(): string;

    /**
     * Inspects IP address for abuse, malicious activity, or proxy/bot usage.
     *
     * @param string               $ip     IPv4 or IPv6 address.
     * @param string|null          $apiKey API authorization key.
     * @param array<string, mixed> $config Custom parameters from config_parameters JSON.
     * @return SecurityCheckResult
     */
    public function checkIp(string $ip, ?string $apiKey, array $config = []): SecurityCheckResult;

    /**
     * Inspects domain for reputation, blacklist status, or domain age.
     *
     * @param string               $domain FQDN domain name.
     * @param string|null          $apiKey API authorization key.
     * @param array<string, mixed> $config Custom parameters from config_parameters JSON.
     * @return SecurityCheckResult
     */
    public function checkDomain(string $domain, ?string $apiKey, array $config = []): SecurityCheckResult;

    /**
     * Inspects link URL for malware, phishing, or social engineering threats.
     *
     * @param string               $url    Full HTTP/HTTPS URL.
     * @param string|null          $apiKey API authorization key.
     * @param array<string, mixed> $config Custom parameters from config_parameters JSON.
     * @return SecurityCheckResult
     */
    public function checkUrl(string $url, ?string $apiKey, array $config = []): SecurityCheckResult;
}
