<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlSyncOwnershipLookupRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Evaluates declarative per-module, per-direction cross-tier ownership & `shared_with` policies
 * stored in `#1061 Sync Profiles` (`p_core_sync_profile_modules.ownership_policy_json`) while
 * honoring `#245 Sharing` (`SharingFieldPolicyService`) and provisioning `virtual` users when configured.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncOwnershipResolverService
{
    private SqlSyncOwnershipLookupRepository $lookup;
    private SyncSharedWithBuilder $sharedWithBuilder;
    private ?VirtualTierUserProvisioner $virtualProvisioner;
    private ?SharingFieldPolicyService $sharingPolicy;

    public function __construct(
        ?PDO $pdo = null,
        ?SqlSyncOwnershipLookupRepository $lookup = null,
        ?VirtualTierUserProvisioner $virtualProvisioner = null,
        ?SharingFieldPolicyService $sharingPolicy = null,
        ?SyncSharedWithBuilder $sharedWithBuilder = null,
    ) {
        $this->lookup = $lookup ?? new SqlSyncOwnershipLookupRepository($pdo);
        $this->sharedWithBuilder = $sharedWithBuilder ?? new SyncSharedWithBuilder($this->lookup);
        $effectivePdo = $pdo ?? $this->lookup->getPdo();
        $this->virtualProvisioner = $virtualProvisioner
            ?? ($effectivePdo !== null ? new VirtualTierUserProvisioner($effectivePdo) : null);
        $this->sharingPolicy = $sharingPolicy ?? SharingFieldPolicyService::fromPdo($effectivePdo);
    }

    /**
     * Resolves canonical target `owner`, `co_owners`, and `shared_with` values for a synchronized record.
     *
     * @param array<string, mixed>    $sourceRecord
     * @param array<string, int|null> $targetEntityContext
     * @param mixed                   ...$extra Optional existing target record & override policy.
     * @return array{
     *     owner: int,
     *     co_owners: list<int>,
     *     shared_with: list<array{first_name: string, last_name: string, email: string}>,
     *     shared_with_json: string|null,
     *     matched_owner_strategy: string
     * }
     */
    public function resolveTargetOwnership(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $targetModule,
        array $sourceRecord,
        array $targetEntityContext = [],
        mixed ...$extra,
    ): array {
        /** @var array<string, mixed>|null $existingTargetRecord */
        $existingTargetRecord = array_key_exists(0, $extra) ? $extra[0] : ($extra['existingTargetRecord'] ?? null);
        /** @var array<string, mixed>|null $overridePolicy */
        $overridePolicy = array_key_exists(1, $extra) ? $extra[1] : ($extra['overridePolicy'] ?? null);

        $dirPolicy = $overridePolicy ?? $this->loadDirectionPolicy(
            $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        $tierObj = AppTier::tryFromProfile(strtolower(trim($targetTier))) ?? AppTier::from('workspace');
        $fieldGov = $this->sharingPolicy?->getEffectivePolicy($tierObj->tierId(), $targetModule);
        $sharedCfg = is_array($dirPolicy['shared_with'] ?? null) ? $dirPolicy['shared_with'] : [];
        $ownerCfg = is_array($dirPolicy['owner'] ?? null) ? $dirPolicy['owner'] : [];
        $coCfg = is_array($dirPolicy['co_owners'] ?? null) ? $dirPolicy['co_owners'] : [];

        $sharedEntries = ($fieldGov === null || $fieldGov->enableSharedWith)
            ? $this->sharedWithBuilder->buildEntries(
                $sourceTier,
                $targetTier,
                $sourceModule,
                $sourceRecord,
                $targetEntityContext,
                $existingTargetRecord,
                $sharedCfg
            )
            : [];

        [$ownerId, $matchedStrategy] = $this->resolveOwnerId(
            $targetTier,
            $targetEntityContext,
            $sharedEntries,
            $existingTargetRecord,
            $ownerCfg
        );

        $coOwnerIds = ($fieldGov === null || $fieldGov->enableCoOwners)
            ? $this->resolveCoOwnerIds($targetTier, $targetEntityContext, $sharedEntries, $coCfg)
            : [];

        $sharedJson = $sharedEntries !== [] ? (new SharedEmailsTransformer())->toDatabase($sharedEntries) : null;

        return [
            'owner'                  => $ownerId,
            'co_owners'              => $coOwnerIds,
            'shared_with'            => $sharedEntries,
            'shared_with_json'       => is_string($sharedJson) ? $sharedJson : null,
            'matched_owner_strategy' => $matchedStrategy,
        ];
    }

    /**
     * @param list<array{first_name: string, last_name: string, email: string}> $entries
     */
    public function persistTargetSharedEmails(
        string $targetTier,
        string $targetModule,
        int $targetRecordId,
        array $entries,
    ): void {
        $this->lookup->syncSharedEmailsIndex($targetTier, $targetModule, $targetRecordId, $entries);
    }

    /** @return array<string, mixed> */
    public function loadDirectionPolicy(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $targetModule,
    ): array {
        $raw = SqlDeclarativeSyncProfileReader::getOwnershipPolicy(
            $sourceTier, $targetTier, $sourceModule, $targetModule, $this->lookup->getPdo()
        );
        $defaults = self::defaultDirectionPolicy($sourceTier, $targetTier);
        if ($raw === []) {
            return $defaults;
        }

        $dirKey = $this->resolveDirectionKey($raw, $sourceTier, $targetTier);
        $scoped = isset($raw[$dirKey]) && is_array($raw[$dirKey]) ? $raw[$dirKey] : $raw;

        return [
            'shared_with' => array_replace($defaults['shared_with'], (array) ($scoped['shared_with'] ?? [])),
            'owner'       => array_replace($defaults['owner'], (array) ($scoped['owner'] ?? [])),
            'co_owners'   => array_replace($defaults['co_owners'], (array) ($scoped['co_owners'] ?? [])),
        ];
    }

    /**
     * @return array{shared_with: array<string, mixed>, owner: array<string, mixed>, co_owners: array<string, mixed>}
     */
    public static function defaultDirectionPolicy(string $sourceTier, string $targetTier): array
    {
        $tgt = strtolower(trim($targetTier !== '' ? $targetTier : $sourceTier));
        if ($tgt === 'workspace') {
            return [
                'shared_with' => [
                    'enabled'    => true,
                    'sources'    => [
                        'source_owner_user', 'source_co_owner_users',
                        'source_customer_payload', 'passthrough_shared_with',
                    ],
                    'merge_mode' => 'append_unique',
                ],
                'owner' => [
                    'strategy_chain'           => ['inherit_related_entity_owner', 'fixed_target_user'],
                    'entity_priority'          => ['company', 'contact', 'partner', 'supplier'],
                    'auto_provision_virtual'   => false,
                    'fallback_user_id'         => 0,
                    'preserve_owner_on_update' => true,
                ],
                'co_owners' => ['strategy' => 'inherit_related_entity_co_owners', 'fixed_user_ids' => []],
            ];
        }

        $tgtObj = AppTier::tryFromProfile($tgt);
        $autoVirtual = $tgtObj !== null && (
            $tgtObj->hasCapability('cms')
            || $tgtObj->descriptor()->exposesGuestPlane()
            || $tgtObj->hasCapability('company_isolation')
        );

        return [
            'shared_with' => [
                'enabled'    => true,
                'sources'    => [
                    'related_contacts_all', 'related_primary_contact',
                    'source_owner_user', 'passthrough_shared_with',
                ],
                'merge_mode' => 'append_unique',
            ],
            'owner' => [
                'strategy_chain'           => ['match_target_user_by_email', 'fixed_target_user'],
                'entity_priority'          => ['contact', 'company'],
                'auto_provision_virtual'   => $autoVirtual,
                'fallback_user_id'         => 0,
                'preserve_owner_on_update' => true,
            ],
            'co_owners' => ['strategy' => 'none', 'fixed_user_ids' => []],
        ];
    }

    /**
     * @param array<string, int|null>                                            $targetEntityContext
     * @param list<array{first_name: string, last_name: string, email: string}>  $sharedEntries
     * @param array<string, mixed>|null                                          $existingTarget
     * @param array<string, mixed>                                               $ownerCfg
     * @return array{0: int, 1: string}
     */
    private function resolveOwnerId(
        string $targetTier,
        array $targetEntityContext,
        array $sharedEntries,
        ?array $existingTarget,
        array $ownerCfg,
    ): array {
        $preserve = (bool) ($ownerCfg['preserve_owner_on_update'] ?? true);
        if ($preserve && $existingTarget !== null && (int) ($existingTarget['owner'] ?? 0) > 0) {
            return [(int) $existingTarget['owner'], 'preserved_existing_owner'];
        }

        $chain = is_array($ownerCfg['strategy_chain'] ?? null)
            ? $ownerCfg['strategy_chain']
            : ['fixed_target_user'];
        $priority = is_array($ownerCfg['entity_priority'] ?? null)
            ? $ownerCfg['entity_priority']
            : ['company', 'contact', 'partner', 'supplier'];
        $autoVirtual = (bool) ($ownerCfg['auto_provision_virtual'] ?? false);
        $fallbackCfg = (int) ($ownerCfg['fallback_user_id'] ?? 0);

        foreach ($chain as $strategy) {
            $resolved = match ((string) $strategy) {
                'inherit_related_entity_owner' => $this->matchInheritedEntityOwner(
                    $targetTier, $targetEntityContext, $priority
                ),
                'match_target_user_by_email'   => $this->matchOrProvisionTargetUserByEmail(
                    $targetTier, $sharedEntries, $targetEntityContext, $autoVirtual
                ),
                'fixed_target_user'            => $this->lookup->resolveFallbackUserId($targetTier, $fallbackCfg),
                default                        => null,
            };
            if ($resolved !== null && $resolved > 0) {
                return [$resolved, (string) $strategy];
            }
        }

        return [$this->lookup->resolveFallbackUserId($targetTier, $fallbackCfg), 'fixed_target_user'];
    }

    /**
     * @param array<string, int|null> $ctx
     * @param list<mixed>             $priority
     */
    private function matchInheritedEntityOwner(string $targetTier, array $ctx, array $priority): ?int
    {
        $keyMap = [
            'company'  => (int) ($ctx['company_id'] ?? 0),
            'contact'  => (int) ($ctx['contact_id'] ?? $ctx['account_id'] ?? 0),
            'partner'  => (int) ($ctx['partner_id'] ?? 0),
            'supplier' => (int) ($ctx['supplier_id'] ?? 0),
        ];
        foreach ($priority as $kind) {
            $kindStr = (string) $kind;
            $entityId = $keyMap[$kindStr] ?? 0;
            if ($entityId > 0) {
                $rel = $this->lookup->findRelatedEntityOwnership($targetTier, $kindStr, $entityId);
                if ($rel['owner'] !== null && $rel['owner'] > 0) {
                    return $rel['owner'];
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{first_name: string, last_name: string, email: string}> $sharedEntries
     * @param array<string, int|null>                                           $ctx
     */
    private function matchOrProvisionTargetUserByEmail(
        string $targetTier,
        array $sharedEntries,
        array $ctx,
        bool $autoProvisionVirtual,
    ): ?int {
        foreach ($sharedEntries as $person) {
            $found = $this->lookup->findTierUserIdByEmail($targetTier, $person['email']);
            if ($found !== null) {
                return $found;
            }
        }
        if ($autoProvisionVirtual && $this->virtualProvisioner !== null && isset($sharedEntries[0])) {
            $primary = $sharedEntries[0];

            return $this->virtualProvisioner->resolveOrCreateVirtualUser(
                tier: $targetTier,
                email: $primary['email'],
                attributes: [
                    'first_name' => $primary['first_name'],
                    'last_name'  => $primary['last_name'],
                    'company_id' => $ctx['company_id'] ?? null,
                    'contact_id' => $ctx['contact_id'] ?? null,
                ],
                isolateExistingActive: false,
            );
        }

        return null;
    }

    /**
     * @param array<string, int|null>                                           $ctx
     * @param list<array{first_name: string, last_name: string, email: string}> $sharedEntries
     * @param array<string, mixed>                                              $coCfg
     * @return list<int>
     */
    private function resolveCoOwnerIds(string $targetTier, array $ctx, array $sharedEntries, array $coCfg): array
    {
        $strategy = (string) ($coCfg['strategy'] ?? 'none');
        if ($strategy === 'fixed_target_users') {
            return JsonArrayHelper::toIntList($coCfg['fixed_user_ids'] ?? []);
        }

        $ids = [];
        if ($strategy === 'inherit_related_entity_co_owners') {
            foreach (['company' => $ctx['company_id'] ?? 0, 'contact' => $ctx['contact_id'] ?? 0] as $k => $id) {
                if ((int) $id > 0) {
                    $ids = array_merge(
                        $ids,
                        $this->lookup->findRelatedEntityOwnership($targetTier, $k, (int) $id)['co_owners']
                    );
                }
            }
        } elseif ($strategy === 'match_shared_emails_to_target_users') {
            foreach ($sharedEntries as $p) {
                $uid = $this->lookup->findTierUserIdByEmail($targetTier, $p['email']);
                if ($uid !== null) {
                    $ids[] = $uid;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $raw */
    private function resolveDirectionKey(array $raw, string $sourceTier, string $targetTier): string
    {
        $explicitKey = strtolower(trim($sourceTier)) . '_to_' . strtolower(trim($targetTier));
        if (isset($raw[$explicitKey]) && is_array($raw[$explicitKey])) {
            return $explicitKey;
        }

        return strtolower(trim($sourceTier)) === 'workspace' ? 'source_to_target' : 'target_to_source';
    }
}
