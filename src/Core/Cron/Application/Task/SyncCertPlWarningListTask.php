<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\CertPlWarningListProvider;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use PDO;

/**
 * Synchronizes the CERT Polska Warning List v2 phishing/malware domain feed into
 * `p_security_threat_feed_domains` when explicitly enabled by the administrator
 * in `#7 automation_cron` (`is_active = 0` by default) and configured in `#80 integrations`.
 */
final readonly class SyncCertPlWarningListTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?SsrfProtectionClientInterface $httpClient = null,
    ) {
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $provider = new CertPlWarningListProvider($pdo, $this->httpClient ?? new SsrfProtectionClient());

        return $provider->syncFromActiveIntegrationRecord();
    }
}
