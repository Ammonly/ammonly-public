<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Exception;

/**
 * Enterprise Organization Internal Domain Resolver and Cache Service.
 *
 * Resolves configured internal email domains from organizational structure units
 * across architectural tiers and caches results to optimize lookup latency.
 *
 * @package App\Modules\Structure\Application\Service
 */
final class OrganizationDomainService
{
    /**
     * In-memory cached list of lowercase internal domain strings.
     *
     * @var list<string>|null
     */
    private static ?array $cachedDomains = null;

    /**
     * Default fallback domains if database returns empty or unconfigured state.
     *
     * @var list<string>
     */
    private const array FALLBACK_DOMAINS = [];

    private string $tablePrefix;

    /**
     * OrganizationDomainService constructor.
     *
     * @param PDO|null $pdo Database connection handle.
     * @param string|null $tablePrefix Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Creates an instance scoped to a specific architectural tier.
     */
    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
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

        $resolved = $this->loadDomainsFromDatabase();
        if ($resolved === []) {
            $resolved = self::FALLBACK_DOMAINS;
        }

        self::$cachedDomains = $resolved;
        return self::$cachedDomains;
    }

    /**
     * Checks if a given email address belongs to one of the internal organization domains.
     *
     * @param string $email Candidate email address.
     * @return bool True if email belongs to an internal organization domain.
     */
    public function isInternalEmail(string $email): bool
    {
        $email = trim(strtolower($email));
        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return false;
        }

        $domain = substr($email, $atPos + 1);
        return $this->isInternalDomain($domain);
    }

    /**
     * Checks if a domain string matches an internal organization domain.
     *
     * @param string $domain Domain name (e.g. 'example.org').
     * @return bool True if domain is internal.
     */
    public function isInternalDomain(string $domain): bool
    {
        $domain = trim(strtolower($domain));
        if ($domain === '') {
            return false;
        }

        $internalDomains = $this->getInternalDomains();
        return in_array($domain, $internalDomains, true);
    }

    /**
     * Invalidates the static in-memory domain cache.
     */
    public static function invalidateCache(): void
    {
        self::$cachedDomains = null;
    }

    /**
     * Loads raw domain strings from structure units in the database.
     *
     * @return list<string> Normalized unique domain list.
     */
    private function loadDomainsFromDatabase(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $candidates = array_unique([
            $this->tablePrefix . 'mod_structure_records',
            AppTier::from('crm')->moduleTable('structure'),
            AppTier::from('helpdesk')->moduleTable('structure'),
            AppTier::from('panel')->moduleTable('structure'),
        ]);

        $domains = [];
        foreach ($candidates as $table) {
            try {
                $sql = "SELECT `domains` FROM `{$table}` "
                    . "WHERE `special_access` = 1 "
                    . "AND `domains` IS NOT NULL AND `domains` != ''";
                $stmt = $this->pdo->query($sql);
                if ($stmt === false) {
                    continue;
                }

                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $raw = (string) ($row['domains'] ?? '');
                    foreach ($this->splitDomainTokens($raw) as $d) {
                        $domains[$d] = true;
                    }
                }

                if ($domains !== []) {
                    break;
                }
            } catch (Exception) {
                // Candidate table or column might not exist yet, continue to next candidate
                continue;
            }
        }

        return array_keys($domains);
    }

    /**
     * Splits JSON, comma, semicolon, space, or newline-separated domains.
     *
     * @param string $raw Raw domain input string.
     * @return list<string>
     */
    private function splitDomainTokens(string $raw): array
    {
        $rawTokens = $this->extractRawTokens(trim($raw));
        $result = [];

        foreach ($rawTokens as $token) {
            $cleaned = $this->cleanDomainToken($token);
            if ($cleaned !== null) {
                $result[] = $cleaned;
            }
        }

        return $result;
    }

    /**
     * @return list<mixed>
     */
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
