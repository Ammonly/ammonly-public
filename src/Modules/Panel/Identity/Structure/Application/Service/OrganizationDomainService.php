<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Repository\OrganizationDomainRepositoryInterface;
use App\Modules\Panel\Identity\Structure\Infrastructure\Repository\SqlOrganizationDomainRepository;
use PDO;

/**
 * Enterprise Organization Internal Domain Resolver and Cache Service.
 *
 * Resolves configured internal email domains from organizational structure units
 * across architectural tiers and caches results to optimize lookup latency.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
final class OrganizationDomainService
{
    /** @var list<string>|null */
    private static ?array $cachedDomains = null;

    /** @var list<string> */
    private const array FALLBACK_DOMAINS = [];

    private OrganizationDomainRepositoryInterface $domainRepository;

    public function __construct(
        PDO|OrganizationDomainRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->domainRepository = self::resolveDomainRepository($pdo, $tablePrefix, $resolvedPrefix);
    }

    private static function resolveDomainRepository(
        PDO|OrganizationDomainRepositoryInterface|null $source,
        ?string $explicitPrefix,
        string $resolvedPrefix,
    ): OrganizationDomainRepositoryInterface {
        if ($source instanceof OrganizationDomainRepositoryInterface) {
            return $explicitPrefix !== null ? $source->forPrefix($resolvedPrefix) : $source;
        }

        return new SqlOrganizationDomainRepository($source, $resolvedPrefix);
    }

    /**
     * Creates an instance scoped to a specific architectural tier.
     */
    public function forTier(AppTier $tier): self
    {
        return new self($this->domainRepository->forPrefix($tier->prefix()), $tier->prefix());
    }

    /**
     * Returns a unique, lowercase list of all internal organization domains.
     *
     * @return list<string>
     */
    public function getInternalDomains(): array
    {
        if (self::$cachedDomains !== null) {
            return self::$cachedDomains;
        }

        $resolved = $this->loadDomainsFromRepository();
        if ($resolved === []) {
            $resolved = self::FALLBACK_DOMAINS;
        }

        return self::$cachedDomains = $resolved;
    }

    /**
     * Checks if a given email address belongs to one of the internal organization domains.
     */
    public function isInternalEmail(string $email): bool
    {
        $email = trim(strtolower($email));
        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return false;
        }

        return $this->isInternalDomain(substr($email, $atPos + 1));
    }

    /**
     * Checks if a domain string matches an internal organization domain.
     */
    public function isInternalDomain(string $domain): bool
    {
        $domain = trim(strtolower($domain));
        if ($domain === '') {
            return false;
        }

        return in_array($domain, $this->getInternalDomains(), true);
    }

    /**
     * Invalidates the static in-memory domain cache.
     */
    public static function invalidateCache(): void
    {
        self::$cachedDomains = null;
    }

    /**
     * @return list<string>
     */
    private function loadDomainsFromRepository(): array
    {
        $domains = [];
        foreach ($this->domainRepository->fetchRawDomainEntries() as $raw) {
            foreach ($this->splitDomainTokens($raw) as $token) {
                $domains[$token] = true;
            }
        }

        return array_keys($domains);
    }

    /**
     * Splits JSON, comma, semicolon, space, or newline-separated domains.
     *
     * @return list<string>
     */
    private function splitDomainTokens(string $raw): array
    {
        $result = [];
        foreach ($this->extractRawTokens(trim($raw)) as $token) {
            $cleaned = $this->cleanDomainToken($token);
            if ($cleaned !== null) {
                $result[] = $cleaned;
            }
        }

        return $result;
    }

    /** @return list<mixed> */
    private function extractRawTokens(string $rawTrimmed): array
    {
        if (str_starts_with($rawTrimmed, '[') && str_ends_with($rawTrimmed, ']')) {
            $decoded = json_decode($rawTrimmed, true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        $tokens = preg_split('/[,;\s]+/', $rawTrimmed);

        return $tokens !== false ? $tokens : [];
    }

    private function cleanDomainToken(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $cleaned = ltrim(trim(strtolower((string) $raw)), '@');

        return ($cleaned !== '' && str_contains($cleaned, '.')) ? $cleaned : null;
    }
}
