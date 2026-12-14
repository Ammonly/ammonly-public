<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Evaluates four-level storefront visibility access (`guest`, `guest_only`, `public`, `private`)
 * compliant with Centralized Capability-Based Authorization (CBAC) and Fail-Close Security Invariant.
 *
 * Levels:
 * - `guest`: Accessible without login (unauthenticated guests and authenticated users).
 * - `guest_only`: Accessible strictly to unauthenticated guests (automatically hidden after login).
 * - `public`: Accessible only to authenticated users who hold view capability (`canView` / `can_view`).
 * - `private`: Accessible only to users directly assigned to the record (`owner`, `co_owners`, `client_id`)
 *              or holding explicit record/private capability (`canRecord` / `can_record` / `has_private_access`).
 * - Any unknown, empty, or malformed level strictly fails closed (`false`).
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class StorefrontViewAccessPolicy
{
    public const string ACCESS_GUEST = 'guest';
    public const string ACCESS_GUEST_ONLY = 'guest_only';
    public const string ACCESS_PUBLIC = 'public';
    public const string ACCESS_AUTHENTICATED = 'authenticated';
    public const string ACCESS_B2B_ONLY = 'b2b_only';
    public const string ACCESS_PRIVATE = 'private';

    /**
     * Evaluates whether the current visitor context can access an entity with `$viewAccess` (scalar or multi-value)
     * AND optional multi-profile (`allowed_profile_ids`) / multi-access (`allowed_access_ids`) constraints.
     *
     * @param string|array<mixed>  $viewAccess Visibility (guest, guest_only, public, authenticated, b2b_only, private).
     * @param array<string, mixed> $context    Visitor security context (`is_authenticated`, `user_id`, capabilities).
     * @param array<string, mixed> $entity     Optional record metadata (`owner`, `co_owners`, `allowed_profile_ids`).
     */
    public function canAccess(string|array $viewAccess, array $context = [], array $entity = []): bool
    {
        $tokens = VisibilityAccessEvaluator::parseAccessTokens($viewAccess);
        if ($tokens === []) {
            return false;
        }

        $audienceMatched = array_any(
            $tokens,
            fn(string $token): bool => $this->evaluateSingleToken($token, $context, $entity)
        );

        return $audienceMatched && VisibilityAccessEvaluator::matchesProfileAndAccessScope($context, $entity);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
     */
    private function evaluateSingleToken(string $normalized, array $context, array $entity): bool
    {
        return match ($normalized) {
            self::ACCESS_GUEST                          => true,
            self::ACCESS_GUEST_ONLY                     => !$this->isAuthenticated($context),
            self::ACCESS_PUBLIC,
            self::ACCESS_AUTHENTICATED                  => $this->evaluatePublicAccess($context),
            self::ACCESS_B2B_ONLY                       => $this->evaluateB2bAccess($context),
            self::ACCESS_PRIVATE                        => $this->evaluatePrivateAccess($context, $entity),
            default                                     => false,
        };
    }

    /**
     * Returns SQL `IN (...)` allowed `view_access` levels for fast catalog/article list queries
     * before per-record ownership evaluation.
     *
     * @param array<string, mixed> $context
     * @return list<string>
     */
    public function resolveAllowedQueryLevels(array $context = []): array
    {
        if (!$this->isAuthenticated($context)) {
            return [self::ACCESS_GUEST, self::ACCESS_GUEST_ONLY];
        }

        if (!$this->evaluatePublicAccess($context)) {
            return [self::ACCESS_GUEST];
        }

        $levels = [self::ACCESS_GUEST, self::ACCESS_PUBLIC, self::ACCESS_AUTHENTICATED, self::ACCESS_PRIVATE];
        if ($this->evaluateB2bAccess($context)) {
            $levels[] = self::ACCESS_B2B_ONLY;
        }

        return $levels;
    }

    /**
     * Filters a collection of entity rows (`array<string, mixed>`) by `view_access`.
     * Missing or non-string `view_access` fails closed (`false`).
     *
     * @param list<array<string, mixed>> $entities
     * @param array<string, mixed>       $context
     * @return list<array<string, mixed>>
     */
    public function filterAccessibleEntities(array $entities, array $context = []): array
    {
        $visible = [];
        foreach ($entities as $entity) {
            $rawAccess = $entity['view_access'] ?? '';
            if ((is_string($rawAccess) || is_array($rawAccess)) && $this->canAccess($rawAccess, $context, $entity)) {
                $visible[] = $entity;
            }
        }

        return $visible;
    }

    /**
     * `public`: Requires an authenticated user with view capability (`can_view` / `canView` defaults to true
     * for logged-in storefront accounts unless explicitly denied by CBAC).
     *
     * @param array<string, mixed> $context
     */
    private function evaluatePublicAccess(array $context): bool
    {
        if (
            !$this->isAuthenticated($context)
            || (array_key_exists('email_verified', $context) && $context['email_verified'] !== true)
        ) {
            return false;
        }

        $capabilities = is_array($context['capabilities'] ?? null) ? $context['capabilities'] : [];
        foreach ([$context, $capabilities] as $source) {
            foreach (['can_view', 'canView'] as $key) {
                if (array_key_exists($key, $source)) {
                    return (bool) $source[$key];
                }
            }
        }

        return true;
    }

    /**
     * `b2b_only`: Requires an authenticated, email-verified user belonging to a verified B2B company.
     *
     * @param array<string, mixed> $context
     */
    private function evaluateB2bAccess(array $context): bool
    {
        return $this->evaluatePublicAccess($context)
            && (!empty($context['is_verified_b2b']) || !empty($context['is_b2b']));
    }

    /**
     * `private`: Requires authentication AND either direct assignment (`owner`, `co_owners`, `client_id`)
     * or explicit CBAC record/private capability (`can_record`, `canRecord`, `has_private_access`).
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
     */
    private function evaluatePrivateAccess(array $context, array $entity): bool
    {
        if (!$this->evaluatePublicAccess($context)) {
            return false;
        }

        if ($this->hasExplicitPrivateCapability($context)) {
            return true;
        }

        return $this->isUserAssignedToEntity($context, $entity);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function isAuthenticated(array $context): bool
    {
        if (isset($context['is_authenticated']) && $context['is_authenticated'] === true) {
            return true;
        }

        return $this->extractPositiveInt($context['user_id'] ?? null) > 0;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function hasExplicitPrivateCapability(array $context): bool
    {
        if (!empty($context['can_record']) || !empty($context['canRecord']) || !empty($context['has_private_access'])) {
            return true;
        }

        $capabilities = is_array($context['capabilities'] ?? null) ? $context['capabilities'] : [];
        if (!empty($capabilities['canRecord']) || !empty($capabilities['can_record'])) {
            return true;
        }

        /** @var list<mixed> $permissions */
        $permissions = is_array($context['user_permissions'] ?? null) ? $context['user_permissions'] : [];
        return in_array('view_private_content', $permissions, true);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
     */
    private function isUserAssignedToEntity(array $context, array $entity): bool
    {
        $userId = $this->extractPositiveInt($context['user_id'] ?? null);
        $clientId = $this->extractPositiveInt($context['client_id'] ?? $userId);
        $isCustomerPlane = ($context['actor_plane'] ?? '') === 'customer'
            || ($context['identity_space'] ?? '') === 'customer'
            || !empty($context['is_customer']);

        if ($userId > 0 && !$isCustomerPlane && $this->matchesOperatorOwner($userId, $entity)) {
            return true;
        }

        $entityClientId = $this->extractPositiveInt($entity['client_id'] ?? $entity['customer_id'] ?? null);
        $entityCompanyId = $this->extractPositiveInt($entity['company_id'] ?? null);
        $ctxCompanyId = $this->extractPositiveInt($context['company_id'] ?? null);

        return ($clientId > 0 && $entityClientId === $clientId)
            || ($entityCompanyId > 0 && $ctxCompanyId === $entityCompanyId);
    }

    /** @param array<string, mixed> $entity */
    private function matchesOperatorOwner(int $userId, array $entity): bool
    {
        $ownerId = $this->extractPositiveInt($entity['owner'] ?? null);
        $entityUserId = $this->extractPositiveInt($entity['user_id'] ?? null);

        return $ownerId === $userId
            || $entityUserId === $userId
            || $this->isInCoOwners($userId, $entity['co_owners'] ?? null);
    }

    private function isInCoOwners(int $userId, mixed $coOwnersRaw): bool
    {
        if (is_string($coOwnersRaw) && $coOwnersRaw !== '') {
            return $this->isUserIdInCsvCoOwners($userId, $coOwnersRaw);
        }

        if (!is_array($coOwnersRaw)) {
            return false;
        }

        return array_any(
            $coOwnersRaw,
            fn(mixed $item): bool => $this->extractPositiveInt($item) === $userId
        );
    }

    private function isUserIdInCsvCoOwners(int $userId, string $coOwnersRaw): bool
    {
        $trimmed = trim($coOwnersRaw, "[] \t\n\r\0\x0B");
        if ($trimmed === '') {
            return false;
        }

        foreach (explode(',', $trimmed) as $part) {
            $clean = trim($part, "\"' ");
            if ($clean !== '' && ctype_digit($clean) && (int) $clean === $userId) {
                return true;
            }
        }

        return false;
    }

    private function extractPositiveInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $parsed = (int) $trimmed;
                return $parsed > 0 ? $parsed : 0;
            }
        }

        return 0;
    }
}
