<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Sync\Infrastructure\Repository\SqlSyncOwnershipLookupRepository;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Builds deduplicated `shared_with` (`UIType 7009`) person entries from configured source vectors
 * (`source_owner_user`, `source_co_owner_users`, `source_customer_payload`, `related_contacts_all`,
 * `related_primary_contact`, `related_company_email`, `passthrough_shared_with`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncSharedWithBuilder
{
    public function __construct(private SqlSyncOwnershipLookupRepository $lookup)
    {
    }

    /**
     * @param array<string, mixed>      $sourceRecord
     * @param array<string, int|null>   $targetEntityContext
     * @param array<string, mixed>|null $existingTargetRecord
     * @param array<string, mixed>      $sharedCfg
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public function buildEntries(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        array $sourceRecord,
        array $targetEntityContext,
        ?array $existingTargetRecord,
        array $sharedCfg,
    ): array {
        if (array_key_exists('enabled', $sharedCfg) && empty($sharedCfg['enabled'])) {
            return [];
        }
        $collected = [];
        if (($sharedCfg['merge_mode'] ?? 'append_unique') === 'append_unique' && $existingTargetRecord !== null) {
            $collected = SharedEmailsTransformer::normalizeEntries($existingTargetRecord['shared_with'] ?? null);
        }

        $sources = is_array($sharedCfg['sources'] ?? null) ? $sharedCfg['sources'] : [];
        foreach ($sources as $srcType) {
            foreach ($this->collectFromSource(
                (string) $srcType,
                $sourceTier,
                $targetTier,
                $sourceModule,
                $sourceRecord,
                $targetEntityContext
            ) as $item) {
                $collected[] = $item;
            }
        }

        return SharedEmailsTransformer::normalizeEntries($collected);
    }

    /**
     * @param array<string, mixed>    $sourceRecord
     * @param array<string, int|null> $targetEntityContext
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectFromSource(
        string $srcType,
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        array $sourceRecord,
        array $targetEntityContext,
    ): array {
        return match ($srcType) {
            'source_owner_user'       => $this->collectSourceOwnerPerson($sourceTier, $sourceRecord),
            'source_co_owner_users'   => $this->collectSourceCoOwnerPersons($sourceTier, $sourceRecord),
            'source_customer_payload' => $this->collectCustomerPayloadPersons($sourceTier, $sourceRecord),
            'related_contacts_all'    => $this->collectAllRelatedContacts(
                $sourceTier, $targetTier, $sourceModule, $sourceRecord, $targetEntityContext
            ),
            'related_primary_contact' => $this->collectPrimaryContact(
                $sourceTier, $targetTier, $sourceRecord, $targetEntityContext
            ),
            'related_company_email'   => $this->collectCompanyEmail(
                $sourceTier, $targetTier, $sourceRecord, $targetEntityContext
            ),
            'passthrough_shared_with' => SharedEmailsTransformer::normalizeEntries(
                $sourceRecord['shared_with'] ?? null
            ),
            default                   => [],
        };
    }

    /**
     * @param array<string, mixed> $sourceRecord
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectSourceOwnerPerson(string $sourceTier, array $sourceRecord): array
    {
        $uid = (int) ($sourceRecord['user_id'] ?? $sourceRecord['owner'] ?? $sourceRecord['created_by'] ?? 0);
        $person = $uid > 0 ? $this->lookup->findTierUserPerson($sourceTier, $uid) : null;

        return $person !== null ? [$person] : [];
    }

    /**
     * @param array<string, mixed> $sourceRecord
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectSourceCoOwnerPersons(string $sourceTier, array $sourceRecord): array
    {
        $out = [];
        foreach (JsonArrayHelper::toIntList($sourceRecord['co_owners'] ?? []) as $uid) {
            $person = $this->lookup->findTierUserPerson($sourceTier, $uid);
            if ($person !== null) {
                $out[] = $person;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectCustomerPayloadPersons(string $sourceTier, array $r): array
    {
        $out = [];
        $cntId = (int) ($r['contact_id'] ?? 0);
        if ($cntId > 0) {
            $out = array_merge($out, $this->lookup->fetchContactPersons($sourceTier, $cntId));
        }
        $email = strtolower(trim((string) (
            $r['customer_email'] ?? $r['requester_email'] ?? $r['sender_email'] ?? $r['email'] ?? ''
        )));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $out[] = [
                'first_name' => trim((string) ($r['customer_first_name'] ?? $r['first_name'] ?? '')),
                'last_name'  => trim((string) ($r['customer_last_name'] ?? $r['last_name'] ?? '')),
                'email'      => $email,
            ];
        }
        foreach (['billing_address', 'shipping_address'] as $addrKey) {
            $addr = is_string($r[$addrKey] ?? null) ? json_decode($r[$addrKey], true) : ($r[$addrKey] ?? null);
            if (is_array($addr) && !empty($addr['email'])) {
                $out[] = [
                    'first_name' => trim((string) ($addr['first_name'] ?? $addr['name'] ?? '')),
                    'last_name'  => trim((string) ($addr['last_name'] ?? '')),
                    'email'      => strtolower(trim((string) $addr['email'])),
                ];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>    $sourceRecord
     * @param array<string, int|null> $targetEntityContext
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectAllRelatedContacts(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        array $sourceRecord,
        array $targetEntityContext,
    ): array {
        $out = $this->collectPrimaryContact($sourceTier, $targetTier, $sourceRecord, $targetEntityContext);
        if (strtolower($sourceTier) === 'workspace' && $sourceModule === 'tickets' && !empty($sourceRecord['id'])) {
            $out = array_merge($out, $this->lookup->fetchCrmTicketLinkedContacts((int) $sourceRecord['id']));
        }

        return $out;
    }

    /**
     * @param array<string, mixed>    $sourceRecord
     * @param array<string, int|null> $targetEntityContext
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectPrimaryContact(
        string $sourceTier,
        string $targetTier,
        array $sourceRecord,
        array $targetEntityContext,
    ): array {
        $srcCntId = (int) ($sourceRecord['contact_id'] ?? $sourceRecord['account_id'] ?? 0);
        if ($srcCntId > 0) {
            $found = $this->lookup->fetchContactPersons($sourceTier, $srcCntId);
            if ($found !== []) {
                return $found;
            }
        }
        $tgtCntId = (int) ($targetEntityContext['contact_id'] ?? $targetEntityContext['account_id'] ?? 0);

        return $tgtCntId > 0 ? $this->lookup->fetchContactPersons($targetTier, $tgtCntId) : [];
    }

    /**
     * @param array<string, mixed>    $sourceRecord
     * @param array<string, int|null> $targetEntityContext
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    private function collectCompanyEmail(
        string $sourceTier,
        string $targetTier,
        array $sourceRecord,
        array $targetEntityContext,
    ): array {
        $srcCmp = (int) ($sourceRecord['company_id'] ?? 0);
        $person = $srcCmp > 0 ? $this->lookup->fetchCompanyPerson($sourceTier, $srcCmp) : null;
        if ($person === null && !empty($targetEntityContext['company_id'])) {
            $person = $this->lookup->fetchCompanyPerson($targetTier, (int) $targetEntityContext['company_id']);
        }

        return $person !== null ? [$person] : [];
    }
}
