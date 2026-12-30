<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Multi-tier audience visibility access policy (`guest`, `guest_only`, `public`, `authenticated`, `b2b_only`,
 * `private`) compliant with Centralized Capability-Based Authorization (CBAC) and Fail-Close Security Invariant.
 *
 * Works identically across any architectural tier (`workspace` intranet, `cms` storefront, `t4_+` portals)
 * and supports multi-company B2B scopes (`company_ids` list as well as scalar `company_id`).
 */
final readonly class TierVisibilityAccessPolicy
{
    public const string ACCESS_GUEST = 'guest';
    public const string ACCESS_GUEST_ONLY = 'guest_only';
    public const string ACCESS_PUBLIC = 'public';
    public const string ACCESS_AUTHENTICATED = 'authenticated';
    public const string ACCESS_B2B_ONLY = 'b2b_only';
    public const string ACCESS_PRIVATE = 'private';

    /**
     * @param string|array<mixed>  $viewAccess
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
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

    /** @param array<string, mixed> $context */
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

    /** @param array<string, mixed> $context */
    private function evaluateB2bAccess(array $context): bool
    {
        if (!$this->evaluatePublicAccess($context)) {
            return false;
        }
        if (array_key_exists('is_verified_b2b', $context)) {
            return $context['is_verified_b2b'] === true;
        }

        return !empty($context['is_b2b']);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $entity
     */
    private function evaluatePrivateAccess(array $context, array $entity): bool
    {
        if (!$this->evaluatePublicAccess($context)) {
            return false;
        }

        return $this->hasExplicitPrivateCapability($context) || $this->isUserAssignedToEntity($context, $entity);
    }

    /** @param array<string, mixed> $context */
    private function isAuthenticated(array $context): bool
    {
        return (($context['is_authenticated'] ?? false) === true)
            || $this->extractPositiveInt($context['user_id'] ?? null) > 0;
    }

    /** @param array<string, mixed> $context */
    private function hasExplicitPrivateCapability(array $context): bool
    {
        $capabilities = is_array($context['capabilities'] ?? null) ? $context['capabilities'] : [];
        /** @var list<mixed> $permissions */
        $permissions = is_array($context['user_permissions'] ?? null) ? $context['user_permissions'] : [];

        return !empty($context['can_record'])
            || !empty($context['canRecord'])
            || !empty($context['has_private_access'])
            || !empty($capabilities['canRecord'])
            || !empty($capabilities['can_record'])
            || in_array('view_private_content', $permissions, true);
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
        if ($clientId > 0 && $entityClientId === $clientId) {
            return true;
        }

        $entityCompanyId = $this->extractPositiveInt($entity['company_id'] ?? null);

        return $entityCompanyId > 0 && in_array($entityCompanyId, $this->extractContextCompanyIds($context), true);
    }

    /**
     * @param array<string, mixed> $context
     * @return list<int>
     */
    private function extractContextCompanyIds(array $context): array
    {
        $ids = [];
        $scalar = $this->extractPositiveInt($context['company_id'] ?? null);
        if ($scalar > 0) {
            $ids[] = $scalar;
        }
        $list = is_array($context['company_ids'] ?? null) ? $context['company_ids'] : [];
        foreach ($list as $item) {
            $cid = $this->extractPositiveInt($item);
            if ($cid > 0 && !in_array($cid, $ids, true)) {
                $ids[] = $cid;
            }
        }

        return $ids;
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

        return array_any($coOwnersRaw, fn(mixed $item): bool => $this->extractPositiveInt($item) === $userId);
    }

    private function isUserIdInCsvCoOwners(int $userId, string $coOwnersRaw): bool
    {
        $trimmed = trim($coOwnersRaw, "[] \t\n\r\0\x0B");
        foreach ($trimmed !== '' ? explode(',', $trimmed) : [] as $part) {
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
                return max(0, (int) $trimmed);
            }
        }

        return 0;
    }
}
