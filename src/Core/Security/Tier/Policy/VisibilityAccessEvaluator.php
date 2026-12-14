<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Centralized fail-close multi-target visibility evaluator across Pages (#128), Menu (#1082),
 * Layout Plugins (#1081), Categories (#94), and Record Views (#1083).
 *
 * Evaluates:
 * 1. Multi-value `view_access` audience states (`guest`, `guest_only`, `public`, `authenticated`, `private`) as OR.
 * 2. Simultaneous multi-profile (`allowed_profile_ids` -> #83) and multi-access (`allowed_access_ids` -> #84) grants.
 * 3. Intersection (`AND`) with `PermissionGuard` module/record CBAC when a module target is bound.
 */
final readonly class VisibilityAccessEvaluator
{
    public const array VALID_LEVELS = [
        StorefrontViewAccessPolicy::ACCESS_GUEST,
        StorefrontViewAccessPolicy::ACCESS_GUEST_ONLY,
        StorefrontViewAccessPolicy::ACCESS_PUBLIC,
        StorefrontViewAccessPolicy::ACCESS_AUTHENTICATED,
        StorefrontViewAccessPolicy::ACCESS_B2B_ONLY,
        StorefrontViewAccessPolicy::ACCESS_PRIVATE,
    ];

    private StorefrontViewAccessPolicy $audiencePolicy;

    public function __construct(
        ?StorefrontViewAccessPolicy $audiencePolicy = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->audiencePolicy = $audiencePolicy ?? new StorefrontViewAccessPolicy();
    }

    /**
     * Evaluates whether the actor can see `$entity` (`view_access`, `allowed_profile_ids`, `allowed_access_ids`),
     * intersected (`AND`) with `PermissionGuard::canView()` when `$targetModule` is non-empty.
     *
     * @param array<string, mixed> $entity
     * @param array<string, mixed> $context
     */
    public function canViewEntity(
        array $entity,
        array $context = [],
        ?PermissionContext $permissionContext = null,
        ?string $targetModule = null,
    ): bool {
        $mergedContext = $this->enrichContext($context, $permissionContext);
        $rawViewAccess = $entity['view_access'] ?? StorefrontViewAccessPolicy::ACCESS_GUEST;
        $allowed = (is_string($rawViewAccess) || is_array($rawViewAccess))
            && $this->audiencePolicy->canAccess($rawViewAccess, $mergedContext, $entity);

        if ($allowed && $targetModule !== null && trim($targetModule) !== '' && $this->permissionGuard !== null) {
            $allowed = $permissionContext !== null
                && $this->permissionGuard->canView($permissionContext, trim($targetModule));
        }

        return $allowed;
    }

    /**
     * Parses scalar, CSV, JSON-encoded array, or PHP array `view_access` into validated lowercase tokens.
     * Returns `[]` (fail-close) if empty, non-string/array, or if ANY token is unknown.
     *
     * @return list<string>
     */
    public static function parseAccessTokens(mixed $raw): array
    {
        $items = self::extractRawStringList($raw);
        if ($items === []) {
            return [];
        }

        $tokens = [];
        foreach ($items as $item) {
            $norm = strtolower(trim($item));
            if (!in_array($norm, self::VALID_LEVELS, true)) {
                return [];
            }
            if (!in_array($norm, $tokens, true)) {
                $tokens[] = $norm;
            }
        }

        return $tokens;
    }

    /**
     * Parses CSV, JSON-encoded array, scalar positive integer, or PHP array into unique positive integer IDs.
     * Returns `null` if malformed non-empty input is supplied so callers fail closed.
     *
     * @return list<int>|null `[]` when unrestricted (`null`/`''`/`'[]'`), `list<int>` when restricted, `null` on error.
     */
    public static function parsePositiveIdScope(mixed $raw): ?array
    {
        if ($raw === null || $raw === '' || $raw === [] || $raw === '[]') {
            return [];
        }

        $candidates = self::decodeIdCandidates($raw);
        if ($candidates === null) {
            return null;
        }

        return self::collectPositiveIds($candidates);
    }

    /**
     * Evaluates multi-profile (`allowed_profile_ids`) and multi-access (`allowed_access_ids`) restrictions.
     * When neither restriction is configured (`[]`), returns `true`. When malformed, fails closed (`false`).
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
     */
    public static function matchesProfileAndAccessScope(array $context, array $entity): bool
    {
        $allowedProfiles = self::parsePositiveIdScope($entity['allowed_profile_ids'] ?? null);
        $allowedAccesses = self::parsePositiveIdScope($entity['allowed_access_ids'] ?? null);
        if ($allowedProfiles === null || $allowedAccesses === null) {
            return false;
        }
        if ($allowedProfiles === [] && $allowedAccesses === []) {
            return true;
        }

        return self::evaluateScopedActorMatch($context, $allowedProfiles, $allowedAccesses);
    }

    /**
     * Builds a visibility context map from `PermissionContext`, delegating superuser capability to `PermissionGuard`.
     *
     * @param array<string, mixed> $baseContext
     * @return array<string, mixed>
     */
    public function enrichContext(array $baseContext, ?PermissionContext $permissionContext): array
    {
        if ($permissionContext === null) {
            return $baseContext;
        }

        $enriched = $baseContext;
        $enriched['is_authenticated'] ??= $permissionContext->isAuthenticated();
        $enriched['user_id'] ??= $permissionContext->actorUserId;
        $enriched['profile_id'] ??= $permissionContext->actorProfileId;
        $enriched['access_id'] ??= $permissionContext->actorAccessId;
        $enriched['has_visibility_superuser'] ??= PermissionGuard::hasSuperuserCapability($permissionContext);

        return $enriched;
    }

    /**
     * @param array<string, mixed> $context
     * @param list<int>            $allowedProfiles
     * @param list<int>            $allowedAccesses
     */
    private static function evaluateScopedActorMatch(
        array $context,
        array $allowedProfiles,
        array $allowedAccesses,
    ): bool {
        $isAuth = ($context['is_authenticated'] ?? false) === true
            || (is_numeric($context['user_id'] ?? null) && (int) $context['user_id'] > 0);
        if (!$isAuth) {
            return false;
        }
        if (($context['has_visibility_superuser'] ?? false) === true) {
            return true;
        }

        $actorProfiles = self::extractActorIds($context, 'profile_id', 'profile_ids');
        $actorAccesses = self::extractActorIds($context, 'access_id', 'access_ids');
        $profileMatch = $allowedProfiles !== [] && array_intersect($actorProfiles, $allowedProfiles) !== [];
        $accessMatch = $allowedAccesses !== [] && array_intersect($actorAccesses, $allowedAccesses) !== [];

        return $profileMatch || $accessMatch;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<int>
     */
    private static function extractActorIds(array $context, string $scalarKey, string $listKey): array
    {
        $parsedList = self::parsePositiveIdScope($context[$listKey] ?? null) ?? [];
        $scalar = $context[$scalarKey] ?? null;
        if (is_numeric($scalar) && (int) $scalar > 0) {
            $id = (int) $scalar;
            if (!in_array($id, $parsedList, true)) {
                $parsedList[] = $id;
            }
        }

        return $parsedList;
    }

    /** @return list<string> */
    private static function extractRawStringList(mixed $raw): array
    {
        if (is_array($raw)) {
            return self::stringifyList($raw);
        }
        $trimmed = is_string($raw) ? trim($raw) : '';
        if ($trimmed === '') {
            return [];
        }
        $result = array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn($s) => $s !== ''));
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            $result = is_array($decoded) ? self::stringifyList($decoded) : ['__invalid__'];
        }

        return $result;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function stringifyList(array $items): array
    {
        if ($items === []) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item) || trim($item) === '') {
                return ['__invalid__'];
            }
            $out[] = trim($item);
        }

        return $out;
    }

    /** @return list<mixed>|null */
    private static function decodeIdCandidates(mixed $raw): ?array
    {
        if (is_int($raw)) {
            return $raw > 0 ? [$raw] : null;
        }
        if (is_array($raw)) {
            return array_values($raw);
        }

        return is_string($raw) ? self::decodeStringIdCandidates(trim($raw)) : null;
    }

    /** @return list<mixed>|null */
    private static function decodeStringIdCandidates(string $trimmed): ?array
    {
        if ($trimmed === '' || $trimmed === '[]') {
            return [];
        }
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);

            return is_array($decoded) ? array_values($decoded) : null;
        }

        return array_map('trim', explode(',', $trimmed));
    }

    /**
     * @param list<mixed> $candidates
     * @return list<int>|null
     */
    private static function collectPositiveIds(array $candidates): ?array
    {
        $ids = [];
        foreach ($candidates as $item) {
            if (is_int($item) && $item > 0) {
                $id = $item;
            } elseif (is_string($item) && ctype_digit($item) && (int) $item > 0) {
                $id = (int) $item;
            } else {
                return null;
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
