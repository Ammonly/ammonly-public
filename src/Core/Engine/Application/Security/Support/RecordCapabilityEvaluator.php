<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Tier\Application\Policy\TierAccessPolicy;

/**
 * Evaluates record-level authorization across ownership, co-ownership, `shared_with` emails,
 * sharing rules, and public module levels while honoring `SharingFieldPolicy`.
 *
 * @package App\Core\Engine\Application\Security\Support
 */
final readonly class RecordCapabilityEvaluator
{
    public function __construct(
        private ?AccessRepositoryInterface $accessRepo = null,
        private ?SharingFieldPolicyService $sharingPolicyService = null,
    ) {
    }

    /**
     * Evaluates whether an authenticated actor can execute `$operation` on `$data`.
     *
     * @param array<string, mixed>           $data
     * @param Closure(string, ?string): bool $canView
     * @param Closure(string, ?string): bool $canAction
     */
    public function evaluateRecordAccess(
        PermissionContext $context,
        array $data,
        string $operation,
        Closure $canView,
        Closure $canAction
    ): bool {
        $module = (string) ($data['module_name'] ?? $data['module'] ?? '');
        $specialAccess = $data['special_access'] ?? $data['record_status'] ?? null;
        if (
            !$context->isAuthenticated()
            || !$this->passesRecordPrechecks($context, $data, $module, $specialAccess, $operation, $canView, $canAction)
        ) {
            return false;
        }

        if (!self::hasOwnerScopeFields($data)) {
            return false;
        }

        return $this->isRecordOwner($context, $data)
            || $this->evaluateSharedOwnerAccess($context, $data, $module, $operation)
            || $this->isPublicModuleRecordPermitted(
                $module,
                $operation,
                $specialAccess,
                $canAction,
                $context->actorAccessId
            );
    }

    /**
     * Checks whether an actor holds direct ownership, namespaced co-ownership, or shared email access.
     *
     * @param array<int|string, mixed>|string|null $coOwners
     * @param array<int|string, mixed>|string|null $sharedWith
     */
    public function hasDirectOwnership(
        PermissionContext $context,
        string $module,
        ?int $ownerId,
        string $ownerType,
        array|string|null $coOwners = [],
        array|string|null $sharedWith = null
    ): bool {
        return $this->isRecordOwner($context, [
            'module_name' => $module,
            'owner_id'    => $ownerId,
            'owner_type'  => $ownerType,
            'co_owners'   => $coOwners,
            'shared_with' => $sharedWith,
        ]);
    }

    /**
     * Splits raw co-owner payloads into disjoint user and structure integer ID lists.
     *
     * @return array{users: list<int>, structures: list<int>}
     */
    public static function extractCoOwnerNamespaces(mixed $raw): array
    {
        $items = self::normalizeRawCoOwnerItems($raw);
        $users = [];
        $structures = [];
        foreach ($items as $item) {
            self::classifyCoOwnerItem($item, $users, $structures);
        }

        return [
            'users'      => array_values(array_unique($users)),
            'structures' => array_values(array_unique($structures)),
        ];
    }

    /** @return list<mixed> */
    private static function normalizeRawCoOwnerItems(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }
        if (is_int($raw)) {
            return [$raw];
        }

        return is_string($raw) ? self::parseCoOwnerString(trim($raw)) : [];
    }

    /** @return list<mixed> */
    private static function parseCoOwnerString(string $trimmed): array
    {
        if ($trimmed === '') {
            return [];
        }
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        return array_values(
            array_filter(array_map('trim', explode(',', $trimmed)), static fn(string $v): bool => $v !== '')
        );
    }

    /**
     * @param list<int> $users
     * @param list<int> $structures
     */
    private static function classifyCoOwnerItem(mixed $item, array &$users, array &$structures): void
    {
        if (is_array($item)) {
            $type = strtolower(trim((string) ($item['type'] ?? $item['owner_type'] ?? 'user')));
            $id = (int) ($item['id'] ?? $item['structure_id'] ?? $item['user_id'] ?? 0);
            if ($id > 0 && $type === 'structure') {
                $structures[] = $id;
            } elseif ($id > 0 && ($type === 'user' || $type === '')) {
                $users[] = $id;
            }
        } elseif (is_int($item) && $item > 0) {
            $users[] = $item;
        } elseif (is_string($item)) {
            $token = strtolower(trim($item));
            if (preg_match('/^(?:struct_|structure:)([1-9]\d*)$/D', $token, $m) === 1) {
                $structures[] = (int) $m[1];
            } elseif (preg_match('/^(?:user[_:])?([1-9]\d*)$/D', $token, $m) === 1) {
                $users[] = (int) $m[1];
            }
        }
    }

    /**
     * Checks whether the actor matches an enabled ownership vector (`owner`, `co_owners`, or `shared_with`).
     */
    public function isRecordOwner(PermissionContext $context, object|array $record): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        /** @var array<string, mixed> $data */
        $data = is_object($record) ? (array) $record : $record;
        if ($this->hasZeroedForeignSurrogates($context, $data)) {
            return false;
        }
        $module = (string) ($data['module_name'] ?? $data['module'] ?? '');
        $policy = $this->resolvePolicy($context, $module);
        $ownerRaw = $data['owner_id'] ?? $data['owner'] ?? null;
        $ownerId = $ownerRaw !== null ? (int) $ownerRaw : null;

        return ($policy->enableOwner && $this->matchesDirectOrStructureOwner($context, $data, $ownerId))
            || ($policy->enableCoOwners && $this->matchesCoOwner($context, $data))
            || ($policy->enableSharedWith && $this->matchesSharedEmail($context, $data));
    }

    /** @param array<string, mixed> $data */
    private function hasZeroedForeignSurrogates(PermissionContext $context, array $data): bool
    {
        if ($context->isSuperuser) {
            return false;
        }
        if ($context->actorProfileId === 0 || $context->actorAccessId === 0) {
            return true;
        }

        return isset($data['record_tier_id']) && (int) $data['record_tier_id'] !== $context->actorTierId;
    }

    private function resolvePolicy(PermissionContext $context, string $module): SharingFieldPolicy
    {
        if ($module === '' || $this->sharingPolicyService === null) {
            return SharingFieldPolicy::allEnabled($context->actorTierId, $module);
        }

        return $this->sharingPolicyService->getEffectivePolicy($context->actorTierId, $module);
    }

    /**
     * @param array<string, mixed>           $data
     * @param Closure(string, ?string): bool $canView
     * @param Closure(string, ?string): bool $canAction
     */
    private function passesRecordPrechecks(
        PermissionContext $context,
        array $data,
        string $module,
        mixed $specialAccess,
        string $operation,
        Closure $canView,
        Closure $canAction
    ): bool {
        if (!$this->isTenantCompanyPermitted($context, $data, $module, $canView)) {
            return false;
        }
        $status = $specialAccess !== null ? (int) $specialAccess : 1;
        $isRead = $operation === 'read' || $operation === 'view';
        $tombstoneOrHiddenBlocked = ($status === 0 && (!$isRead || !$canView('hidden_record', $module ?: null)))
            || (($status === 2 || $status === 3) && !$isRead);
        if ($tombstoneOrHiddenBlocked) {
            return false;
        }

        return ($context->actorProfileId === null || $module === '' || $canAction($operation, $module))
            && !$this->isModuleActionRestricted($context, $module, $operation);
    }

    /** @param array<string, mixed> $data */
    public static function hasOwnerScopeFields(array $data): bool
    {
        return array_key_exists('owner', $data)
            || array_key_exists('owner_id', $data)
            || array_key_exists('user_id', $data)
            || array_key_exists('created_by', $data)
            || array_key_exists('co_owners', $data)
            || array_key_exists('shared_with', $data);
    }

    private function isModuleActionRestricted(PermissionContext $context, string $module, string $operation): bool
    {
        return $module !== ''
            && $this->accessRepo !== null
            && $this->accessRepo->hasModuleActionPermission(
                $module,
                $context->actorUserId,
                $context->actorStructureIds,
                $operation,
                $context->actorAccessId
            ) === false;
    }

    /**
     * @param array<string, mixed>           $data
     * @param Closure(string, ?string): bool $canView
     */
    private function isTenantCompanyPermitted(
        PermissionContext $context,
        array $data,
        string $module,
        Closure $canView
    ): bool {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $context->isSuperuser
            || $canView('all_companies', $module !== '' ? $module : 'helpdesk')
        ) {
            return true;
        }

        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }

        return CompanyIsolationKeyPolicy::recordBelongsToCompany($module, $data, $context->actorCompanyId);
    }

    /** @param array<string, mixed> $data */
    private function matchesDirectOrStructureOwner(PermissionContext $context, array $data, ?int $ownerId): bool
    {
        $ownerType = strtolower(trim((string) ($data['owner_type'] ?? 'user')));
        if ($ownerType === '') {
            $ownerType = 'user';
        }
        if ($ownerType === 'structure') {
            return $ownerId !== null && $ownerId > 0 && in_array($ownerId, $context->actorStructureIds, true);
        }
        if ($ownerId !== null && $ownerId > 0) {
            return $ownerId === $context->actorUserId;
        }
        $fallbackId = (int) ($data['user_id'] ?? 0);
        if ($fallbackId <= 0) {
            $fallbackId = (int) ($data['created_by'] ?? 0);
        }

        return $fallbackId > 0 && $fallbackId === $context->actorUserId;
    }

    /** @param array<string, mixed> $data */
    private function matchesCoOwner(PermissionContext $context, array $data): bool
    {
        $parsed = self::extractCoOwnerNamespaces($data['co_owners'] ?? []);
        if (in_array($context->actorUserId, $parsed['users'], true)) {
            return true;
        }

        return $context->actorStructureIds !== []
            && array_intersect($context->actorStructureIds, $parsed['structures']) !== [];
    }

    /** @param array<string, mixed> $data */
    private function matchesSharedEmail(PermissionContext $context, array $data): bool
    {
        if ($context->actorEmail === null || trim($context->actorEmail) === '' || !isset($data['shared_with'])) {
            return false;
        }

        return in_array(
            strtolower(trim($context->actorEmail)),
            SharedEmailsTransformer::extractEmails($data['shared_with']),
            true
        );
    }

    /** @param array<string, mixed> $data */
    private function evaluateSharedOwnerAccess(
        PermissionContext $context,
        array $data,
        string $module,
        string $operation
    ): bool {
        if ($module === '' || $this->accessRepo === null || $this->hasZeroedForeignSurrogates($context, $data)) {
            return false;
        }

        $ownerRaw = $data['owner_id'] ?? $data['owner'] ?? null;
        $ownerId = $ownerRaw !== null ? (int) $ownerRaw : 0;
        if ($ownerId <= 0) {
            return false;
        }
        $ownerType = (string) ($data['owner_type'] ?? 'user');
        $requiredAction = match ($operation) {
            'delete'       => 'delete',
            'read', 'view' => 'read',
            default        => 'edit',
        };

        return $this->accessRepo->hasSharedOwnerAccess(
            $module,
            $context->actorUserId,
            $ownerType,
            $ownerId,
            $requiredAction
        );
    }

    /** @param Closure(string, ?string): bool $canAction */
    private function isPublicModuleRecordPermitted(
        string $module,
        string $operation,
        mixed $specialAccess,
        Closure $canAction,
        ?int $actorAccessId = null
    ): bool {
        if ($module === '' || $this->accessRepo === null || !$canAction($operation, $module)) {
            return false;
        }
        $status = $specialAccess !== null ? (int) $specialAccess : 1;
        if ($status === 2 || $status === 3) {
            return ($operation === 'read' || $operation === 'view') && $canAction('view_archived', $module);
        }
        $level = $actorAccessId !== null
            ? $this->accessRepo->getModuleLevel($module, $actorAccessId)
            : $this->accessRepo->getModuleLevel($module);

        return match ($operation) {
            'read', 'view'   => $level->allowsPublicRead(),
            'edit', 'update' => $level->allowsPublicEdit(),
            'delete'         => $level->allowsPublicDelete(),
            default          => false,
        };
    }
}
