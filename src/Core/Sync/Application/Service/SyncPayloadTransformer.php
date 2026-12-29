<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Policy\SyncReplicationFieldAllowlist;
use App\Core\Sync\Domain\Repository\SyncActorRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\SyncFieldValueTransformer;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;

/**
 * Synchronization Payload Transformer.
 *
 * Translates data contracts, relational foreign keys, and polymorphic references across tiers
 * while stripping secrets and refusing raw untranslated foreign keys.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncPayloadTransformer
{
    private const array RELATIONAL_FIELDS = [
        'company_id'  => 'companies',
        'ticket_id'   => 'tickets',
        'contract_id' => 'contracts',
        'contact_id'  => 'contacts',
        'project_id'  => 'projects',
        'partner_id'  => 'partners',
        'parent_id'   => 'tickets',
    ];

    private const array POLYMORPHIC_FIELDS = ['related_party_ref', 'process_ref', 'subprocess_ref'];

    private SyncFieldValueTransformer $valueTransformer;

    public function __construct(
        private SyncIdentityMapRepositoryInterface $identityMap,
        private ?SyncActorRepositoryInterface $actorRepo = null,
        private ?SyncOwnershipResolverService $ownershipResolver = null,
        ?SyncFieldValueTransformer $valueTransformer = null,
    ) {
        $this->valueTransformer = $valueTransformer ?? new SyncFieldValueTransformer();
    }

    /**
     * Transforms source record payload into target tier contract according to profile mapping.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function transform(
        string      $sourceModule,
        string      $targetModule,
        string      $sourceTier,
        string      $targetTier,
        array       $payload,
        SyncProfile $profile
    ): array {
        $moduleConfig = $profile->getModuleConfig($sourceModule);
        $fieldMappings = $moduleConfig['fields'] ?? [];
        $isReverse = strtolower($sourceTier) === strtolower($profile->targetTier)
            && strtolower($sourceTier) !== strtolower($profile->sourceTier);

        $transformed = $this->mapFields($sourceModule, $payload, $fieldMappings, $isReverse);
        SyncReplicationFieldAllowlist::enforcePostMappingGuards($transformed, $sourceTier, $targetTier);

        $this->translateRelationalKeys($transformed, $sourceTier, $targetTier, $sourceModule, $targetModule);
        $this->resolveExternalTierAuthor($transformed, $payload, $sourceTier);
        $this->applyDeclarativeOwnership(
            $transformed,
            $payload,
            $sourceTier,
            $targetTier,
            $sourceModule,
            $targetModule
        );
        $this->sanitizeTargetPortalFields($transformed, $targetTier, $targetModule);
        if (array_key_exists('is_sync_enabled', $payload)) {
            $transformed['is_sync_enabled'] = 1;
        }

        return $transformed;
    }

    /**
     * Applies value transformation rules (picklist_map, static, boolean conversion).
     */
    public function applyTransformation(mixed $value, string $transType, mixed $transRule): mixed
    {
        return $this->valueTransformer->applyTransformation($value, $transType, $transRule);
    }

    /**
     * Computes JSON field diff between old and new state.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $current
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function computeDiff(array $original, array $current): array
    {
        return $this->valueTransformer->computeDiff($original, $current);
    }

    /**
     * Maps fields using explicit configuration or the module's strict safe allowlist.
     *
     * @param array<string, mixed>             $payload
     * @param array<int, array<string, mixed>> $fieldMappings
     * @return array<string, mixed>
     */
    private function mapFields(
        string $sourceModule,
        array $payload,
        array $fieldMappings,
        bool $isReverse,
    ): array {
        if (empty($fieldMappings)) {
            return SyncReplicationFieldAllowlist::filterUnmappedPayload($sourceModule, $payload);
        }

        $transformed = [];
        foreach ($fieldMappings as $mapping) {
            if ($this->isMappingApplicable($mapping, $isReverse)) {
                $this->applyFieldMapping($transformed, $payload, $mapping, $isReverse);
            }
        }

        return $transformed;
    }

    /** @param array<string, mixed> $mapping */
    private function isMappingApplicable(array $mapping, bool $isReverse): bool
    {
        if (array_key_exists('is_enabled', $mapping) && (int) $mapping['is_enabled'] === 0) {
            return false;
        }

        return !(
            $isReverse
            && array_key_exists('is_bidirectional', $mapping)
            && (int) $mapping['is_bidirectional'] === 0
        );
    }

    /**
     * @param array<string, mixed> $transformed
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $mapping
     */
    private function applyFieldMapping(array &$transformed, array $payload, array $mapping, bool $isReverse): void
    {
        $srcField = (string) ($mapping[$isReverse ? 'target_field' : 'source_field'] ?? '');
        $dstField = (string) ($mapping[$isReverse ? 'source_field' : 'target_field'] ?? '');
        if ($srcField === '' || $dstField === '' || !array_key_exists($srcField, $payload)) {
            return;
        }

        $rawVal = $payload[$srcField];
        $transType = (string) ($mapping['transformation_type'] ?? 'direct');
        $transRule = $mapping['transformation_rule'] ?? null;
        if ($isReverse && $transType === 'picklist_map') {
            $transRule = $this->valueTransformer->invertPicklistRule($transRule);
        }
        $transformed[$dstField] = $this->valueTransformer->applyTransformation($rawVal, $transType, $transRule);
    }

    /**
     * Translates relational ID fields and polymorphic string references via identity map.
     *
     * @param array<string, mixed> $payload
     */
    private function translateRelationalKeys(
        array &$payload,
        string $sourceTier,
        string $targetTier,
        string $sourceModule = 'tickets',
        string $targetModule = 'tickets'
    ): void {
        $this->translateRelationalIds($payload, $sourceTier, $targetTier, $sourceModule, $targetModule);
        $this->translatePolymorphicRefs($payload, $sourceTier, $targetTier);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function translateRelationalIds(
        array &$payload,
        string $sourceTier,
        string $targetTier,
        string $sourceModule = 'tickets',
        string $targetModule = 'tickets'
    ): void {
        foreach (self::RELATIONAL_FIELDS as $field => $defaultModule) {
            $srcId = $this->extractPositiveId($payload[$field] ?? null);
            if ($srcId <= 0) {
                continue;
            }

            [$srcMod, $dstMod] = $field === 'parent_id'
                ? [$sourceModule, $targetModule]
                : [$defaultModule, $defaultModule];
            $targetId = $this->identityMap->resolveTargetId($sourceTier, $srcMod, $srcId, $targetTier, $dstMod);
            if ($targetId !== null) {
                $payload[$field] = $targetId;
                continue;
            }

            if ($field === 'company_id' && self::isExternalTier($targetTier) && $targetModule !== 'companies') {
                throw new DomainException(
                    'Missing external target tier company_id identity mapping; refusing raw surrogate FK.'
                );
            }

            unset($payload[$field]);
        }
    }

    private function extractPositiveId(mixed $raw): int
    {
        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 0;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function translatePolymorphicRefs(array &$payload, string $sourceTier, string $targetTier): void
    {
        foreach (self::POLYMORPHIC_FIELDS as $polyField) {
            $refVal = $payload[$polyField] ?? null;
            if (!is_string($refVal) || !str_contains($refVal, ':')) {
                continue;
            }
            [$polyModule, $polyId] = explode(':', $refVal, 2);
            if (!is_numeric($polyId) || (int) $polyId <= 0) {
                unset($payload[$polyField]);
                continue;
            }
            $targetPolyId = $this->identityMap->resolveTargetId(
                $sourceTier,
                $polyModule,
                (int) $polyId,
                $targetTier,
                $polyModule
            );
            if ($targetPolyId !== null) {
                $payload[$polyField] = "{$polyModule}:{$targetPolyId}";
            } else {
                unset($payload[$polyField]);
            }
        }
    }

    /**
     * @param array<string, mixed> $transformed
     * @param array<string, mixed> $payload
     */
    private function resolveExternalTierAuthor(array &$transformed, array $payload, string $sourceTier): void
    {
        if ($this->actorRepo === null || !self::isExternalTier($sourceTier)) {
            return;
        }

        $creatorId = (int) ($payload['created_by'] ?? ($payload['owner'] ?? 0));
        if ($creatorId <= 0) {
            return;
        }

        $slug = AppTier::tryFromProfile($sourceTier)->value ?? strtolower(trim($sourceTier));
        $actor = $this->actorRepo->findByEntity($slug, $slug . '_user', $creatorId);
        if ($actor !== null && !empty($actor['related_contact_id'])) {
            $transformed['contact_id'] = (int) $actor['related_contact_id'];
        }
    }

    /**
     * @param array<string, mixed> $transformed
     */
    private function sanitizeTargetPortalFields(array &$transformed, string $targetTier, string $targetModule): void
    {
        if (!self::isExternalTier($targetTier)) {
            return;
        }

        unset(
            $transformed['is_private'],
            $transformed['internal_note'],
            $transformed['internal_cost'],
            $transformed['cost']
        );

        if ($targetModule === 'comments') {
            $transformed['is_internal'] = 0;
        }
    }

    /**
     * @param array<string, mixed> $transformed
     * @param array<string, mixed> $payload
     */
    private function applyDeclarativeOwnership(
        array &$transformed,
        array $payload,
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $targetModule,
    ): void {
        if ($this->ownershipResolver === null) {
            return;
        }
        $ctx = [
            'company_id' => isset($transformed['company_id']) ? (int) $transformed['company_id'] : null,
            'contact_id' => isset($transformed['contact_id']) ? (int) $transformed['contact_id'] : null,
            'partner_id' => isset($transformed['partner_id']) ? (int) $transformed['partner_id'] : null,
        ];
        $resolved = $this->ownershipResolver->resolveTargetOwnership(
            $sourceTier,
            $targetTier,
            $sourceModule,
            $targetModule,
            $payload,
            $ctx
        );
        $transformed['owner'] = $resolved['owner'];
        if ($resolved['co_owners'] !== []) {
            $transformed['co_owners'] = $resolved['co_owners'];
        }
        if ($resolved['shared_with'] !== []) {
            $transformed['shared_with'] = $resolved['shared_with'];
        }
    }

    /** Detects external/guest-facing tiers declaratively (CMS, guest plane, or company-isolated tenants). */
    private static function isExternalTier(string $tier): bool
    {
        $resolved = AppTier::tryFromProfile($tier);

        return $resolved !== null && (
            $resolved->hasCapability('cms')
            || $resolved->descriptor()->exposesGuestPlane()
            || $resolved->hasCapability('company_isolation')
        );
    }
}