<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Per-tier search engine indexing gate enforcing fail-closed `noindex` policies
 * across `panel`, `helpdesk`, `crm`, and `shop` based on `<prefix>core_tiers.is_search_indexable`.
 *
 * @package App\Core\Tier\Application\Service
 */
final class TierSearchIndexingPolicy
{
    public const string NOINDEX_DIRECTIVE = 'noindex, nofollow, noarchive, nosnippet';
    public const string REQUEST_FRAME_ORIGINS_ATTR = 'cms_allowed_frame_origins';

    /** @var array<string, bool> */
    private array $tierCache = [];

    /**
     * @param array<string, bool> $explicitOverrides Optional tier code => indexable overrides.
     */
    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly array $explicitOverrides = [],
    ) {
    }

    public function clearCache(): void
    {
        $this->tierCache = [];
    }

    /**
     * Evaluates whether search engine indexing is enabled for the given tier.
     * Fails closed (`false`) when unconfigured, missing in DB, or `is_search_indexable = 0`.
     */
    public function isTierIndexable(AppTier $tier): bool
    {
        if (array_key_exists($tier->value, $this->explicitOverrides)) {
            return (bool) $this->explicitOverrides[$tier->value];
        }
        if (isset($this->tierCache[$tier->value])) {
            return $this->tierCache[$tier->value];
        }

        $result = $this->pdo instanceof PDO
            ? $this->queryTierIndexableFlag($tier->prefix() . 'core_tiers', $tier->tierId())
            : false;

        return $this->tierCache[$tier->value] = ($result === true);
    }

    /**
     * Resolves the effective `AppTier` for an incoming HTTP request and checks its indexing policy.
     */
    public function isRequestIndexable(ServerRequestInterface $request): bool
    {
        return $this->isTierIndexable($this->resolveRequestTier($request));
    }

    /**
     * Returns the mandatory `X-Robots-Tag` header directive when indexing is disabled for the request's tier,
     * or `null` when the tier permits search engine indexing.
     */
    public function resolveForcedRobotsDirective(ServerRequestInterface $request): ?string
    {
        return $this->isRequestIndexable($request) ? null : self::NOINDEX_DIRECTIVE;
    }

    public function resolveRequestTier(ServerRequestInterface $request): AppTier
    {
        $fromAttr = $this->resolveAttributeTier($request);
        if ($fromAttr !== null) {
            return $fromAttr;
        }
        $path = '/' . ltrim($request->getUri()->getPath(), '/');
        $fromPath = $this->matchPathPrefixTier($path) ?? (
            defined('AMMONLY_APP_PROFILE')
                ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                : null
        );

        return $fromPath ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier($path);
    }

    private function resolveAttributeTier(ServerRequestInterface $request): ?AppTier
    {
        $attrTier = $request->getAttribute('active_tier') ?? $request->getAttribute('scope_tier');
        if ($attrTier instanceof AppTier) {
            return $attrTier;
        }

        return is_string($attrTier) && trim($attrTier) !== ''
            ? AppTier::tryFromProfile(trim($attrTier))
            : null;
    }

    private function matchPathPrefixTier(string $path): ?AppTier
    {
        foreach (AppTier::cases() as $candidate) {
            $prefix = '/' . $candidate->folderName();
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $candidate;
            }
        }

        return null;
    }

    private function queryTierIndexableFlag(string $tableName, int $tierId): ?bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if ($cols !== [] && !isset($cols['is_search_indexable'])) {
            return false;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo?->prepare(
                "SELECT `is_search_indexable`, `is_active`, `special_access` FROM {$quoted} WHERE `id` = :id LIMIT 1"
            );
            $row = ($stmt !== false && $stmt !== null && $stmt->execute([':id' => $tierId]))
                ? $stmt->fetch(PDO::FETCH_ASSOC)
                : false;

            return is_array($row)
                ? (((int) ($row['is_active'] ?? 1)) === 1
                    && ((int) ($row['special_access'] ?? 1)) === 1
                    && ((int) ($row['is_search_indexable'] ?? 0)) === 1)
                : null;
        } catch (Exception $e) {
            error_log('[TierSearchIndexingPolicy] Flag lookup failed: ' . $e->getMessage());
            return null;
        }
    }
}
