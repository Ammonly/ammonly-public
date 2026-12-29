<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Password;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Application\Service\CompromisedPasswordCheckService;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\HaveIBeenPwnedProvider;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Closure;
use PDO;

/**
 * HaveIBeenPwned & Offline Hybrid Compromised Password Validator.
 *
 * Implements NIST SP 800-63B §5.1.1.2 and OWASP ASVS v5 V2.1.7 by delegating password
 * breach verification to the registered HaveIBeenPwned security integration service.
 *
 * @package App\Core\Security\Password
 */
final readonly class HibpCompromisedPasswordValidator implements CompromisedPasswordValidatorInterface
{
    private CompromisedPasswordCheckService $checkService;

    /**
     * HibpCompromisedPasswordValidator constructor.
     *
     * @param CompromisedPasswordCheckService|Closure|null $serviceOrFetcher Custom check service or fetcher closure.
     * @param (Closure(string): ?string)|null              $httpFetcher      Alternative HTTP fetcher for testing.
     * @param PDO|null                                     $pdo              Database connection instance.
     */
    public function __construct(
        CompromisedPasswordCheckService|Closure|null $serviceOrFetcher = null,
        ?Closure $httpFetcher = null,
        ?PDO $pdo = null
    ) {
        if ($serviceOrFetcher instanceof CompromisedPasswordCheckService) {
            $this->checkService = $serviceOrFetcher;
        } else {
            $effectiveFetcher = $serviceOrFetcher instanceof Closure ? $serviceOrFetcher : $httpFetcher;
            if ($effectiveFetcher !== null) {
                $client = new class ($effectiveFetcher) implements SsrfProtectionClientInterface {
                    public function __construct(private readonly Closure $fetcher)
                    {
                    }

                    public function get(string $url, array $headers = [], int $timeout = 3): array
                    {
                        $body = ($this->fetcher)($url);
                        return ['status' => $body !== null ? 200 : 500, 'body' => (string) $body];
                    }

                    public function post(
                        string $url,
                        array $headers = [],
                        ?string $body = null,
                        int $timeout = 3
                    ): array {
                        return ['status' => 500, 'body' => ''];
                    }

                    public function request(
                        string $url,
                        string $method = 'GET',
                        array $headers = [],
                        ?string $body = null,
                        int $timeout = 3
                    ): array {
                        return $this->get($url, $headers, $timeout);
                    }
                };

                $provider = new HaveIBeenPwnedProvider($client, 'http://localhost/range');
                $this->checkService = new CompromisedPasswordCheckService($pdo, $provider);
            } else {
                $this->checkService = new CompromisedPasswordCheckService($pdo);
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function isCompromised(string $password): bool
    {
        return $this->checkService->isCompromised($password);
    }
}
