<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain payload builder for bidirectional Shop (`s_mod_newsletter_subscriptions`)
 * and CRM (`c_mod_newsletter_records`) synchronization.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class NewsletterCrossTierPayloadBuilder
{
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private NewsletterCategoryMergeEngine $mergeEngine = new NewsletterCategoryMergeEngine()
    ) {
    }

    /**
     * Builds the CRM `c_mod_newsletter_records` upsert payload and merged CRDT state from a Shop subscription.
     *
     * @param array<string, mixed>      $shopRow
     * @param array<string, mixed>|null $existingCrm
     * @param array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null $partnerMatch
     * @return array{
     *     payload: array<string, mixed>,
     *     merged_states: array<string, array{status: string, updated_at: string, source: string}>,
     *     merged_active: list<string>,
     *     status: string
     * }
     */
    public function buildCrmPayloadFromShop(
        string $email,
        array $shopRow,
        ?array $existingCrm,
        ?array $partnerMatch = null
    ): array {
        $shopStates = $this->extractEffectiveStates($shopRow, 'status');
        $crmStates = $existingCrm !== null ? $this->extractEffectiveStates($existingCrm, 'newsletter_status') : [];
        $mergedStates = $this->mergeEngine->mergeStates($crmStates, $shopStates);
        $mergedActive = $this->mergeEngine->extractActiveCategories($mergedStates);

        $pending = $this->decodeList($shopRow['pending_categories'] ?? '[]');
        $fallbackStatus = $existingCrm !== null
            ? (string) ($existingCrm['newsletter_status'] ?? '')
            : (string) ($shopRow['status'] ?? '');
        $resolvedStatus = $this->mergeEngine->resolveOverallStatus(
            $mergedActive,
            $mergedStates,
            $fallbackStatus,
            $pending !== []
        );

        $payload = [
            'email'                => $email,
            'first_name'           => $this->pickNonEmpty(
                $shopRow['first_name'] ?? '',
                $existingCrm['first_name'] ?? ''
            ),
            'last_name'            => $this->pickNullable(
                $shopRow['last_name'] ?? null,
                $existingCrm['last_name'] ?? null
            ),
            'categories'           => json_encode($mergedActive, JSON_UNESCAPED_UNICODE) ?: '[]',
            'newsletter_status'    => $resolvedStatus,
            'source'               => (string) ($existingCrm['source'] ?? $shopRow['source'] ?? 'shop_footer'),
            'language_code'        => (string) ($shopRow['language_code'] ?? $existingCrm['language_code'] ?? 'en'),
            'consent_version'      => $shopRow['consent_version'] ?? $existingCrm['consent_version'] ?? null,
            'category_states_json' => $this->mergeEngine->encodeStates($mergedStates),
            'subscribed_at'        => $existingCrm['subscribed_at'] ?? $shopRow['subscribed_at'] ?? null,
            'confirmed_at'         => $shopRow['confirmed_at'] ?? $existingCrm['confirmed_at'] ?? null,
            'unsubscribed_at'      => $resolvedStatus === NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED
                ? ($shopRow['unsubscribed_at'] ?? $existingCrm['unsubscribed_at'] ?? gmdate(self::TS_FORMAT))
                : null,
            'special_access'       => 1,
        ];

        $this->applyPartnerMatch($payload, $existingCrm, $partnerMatch);

        return [
            'payload'       => $payload,
            'merged_states' => $mergedStates,
            'merged_active' => $mergedActive,
            'status'        => $resolvedStatus,
        ];
    }

    /**
     * Builds the Shop `s_mod_newsletter_subscriptions` upsert payload from a CRM newsletter record or deletion.
     *
     * @param array<string, mixed>|null $crmRow
     * @param array<string, mixed>|null $shopRow
     * @return array{
     *     email: string,
     *     payload: array<string, mixed>,
     *     merged_active: list<string>,
     *     status: string
     * }
     */
    public function buildShopPayloadFromCrm(?array $crmRow, ?array $shopRow, bool $forceOptOut): array
    {
        $email = strtolower(trim((string) ($crmRow['email'] ?? $shopRow['email'] ?? '')));
        $now = gmdate(self::TS_FORMAT);
        $shopStates = $shopRow !== null ? $this->extractEffectiveStates($shopRow, 'status') : [];
        $crmStates = (!$forceOptOut && $crmRow !== null)
            ? $this->extractEffectiveStates($crmRow, 'newsletter_status')
            : $this->mergeEngine->markAllUnsubscribed(
                $shopStates,
                $this->decodeList($shopRow['categories'] ?? '[]'),
                $now,
                'crm_sync'
            );

        $mergedStates = $forceOptOut ? $crmStates : $this->mergeEngine->mergeStates($shopStates, $crmStates);
        $mergedActive = $forceOptOut ? [] : $this->mergeEngine->extractActiveCategories($mergedStates);
        $crmStatus = (string) ($crmRow['newsletter_status'] ?? '');
        $clearPending = $forceOptOut
            || $crmStatus === NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED
            || $crmStatus === NewsletterCategoryMergeEngine::STATUS_BOUNCED;
        $pending = $clearPending ? [] : $this->decodeList($shopRow['pending_categories'] ?? '[]');
        $status = $forceOptOut
            ? NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED
            : $this->mergeEngine->resolveOverallStatus($mergedActive, $mergedStates, $crmStatus, $pending !== []);

        $payload = [
            'email'                => $email,
            'first_name'           => $this->pickNonEmpty($crmRow['first_name'] ?? '', $shopRow['first_name'] ?? ''),
            'last_name'            => $this->pickNullable($crmRow['last_name'] ?? null, $shopRow['last_name'] ?? null),
            'categories'           => json_encode($mergedActive, JSON_UNESCAPED_UNICODE) ?: '[]',
            'pending_categories'   => json_encode($pending, JSON_UNESCAPED_UNICODE) ?: '[]',
            'category_states_json' => $this->mergeEngine->encodeStates($mergedStates),
            'status'               => $status,
            'source'               => (string) ($shopRow['source'] ?? $crmRow['source'] ?? 'crm_sync'),
            'language_code'        => (string) ($crmRow['language_code'] ?? $shopRow['language_code'] ?? 'en'),
            'consent_version'      => $shopRow['consent_version'] ?? $crmRow['consent_version'] ?? null,
            'subscribed_at'        => $shopRow['subscribed_at'] ?? $crmRow['subscribed_at'] ?? $now,
            'confirmed_at'         => $mergedActive !== []
                ? ($shopRow['confirmed_at'] ?? $crmRow['confirmed_at'] ?? $now)
                : ($shopRow['confirmed_at'] ?? null),
            'unsubscribed_at'      => $status === NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED
                ? ($crmRow['unsubscribed_at'] ?? $shopRow['unsubscribed_at'] ?? $now)
                : null,
            'special_access'       => 1,
            'updated_at'           => $now,
        ];

        return [
            'email'         => $email,
            'payload'       => $payload,
            'merged_active' => $mergedActive,
            'status'        => $status,
        ];
    }

    /**
     * @param array<string, mixed>                                                     $shopRow
     * @param array<string, array{status: string, updated_at: string, source: string}> $mergedStates
     * @param list<string>                                                             $mergedActive
     * @return array<string, mixed>|null
     */
    public function buildBackpropagatedShopDelta(array $shopRow, array $mergedStates, array $mergedActive): ?array
    {
        $encodedMerged = $this->mergeEngine->encodeStates($mergedStates);
        $currentEncoded = $this->mergeEngine->encodeStates(
            $this->mergeEngine->parseCategoryStates($shopRow['category_states_json'] ?? null)
        );
        if ($encodedMerged === $currentEncoded) {
            return null;
        }

        $pending = $this->decodeList($shopRow['pending_categories'] ?? '[]');
        $newShopStatus = $this->mergeEngine->resolveOverallStatus(
            $mergedActive,
            $mergedStates,
            (string) ($shopRow['status'] ?? ''),
            $pending !== []
        );

        return [
            'categories'           => json_encode($mergedActive, JSON_UNESCAPED_UNICODE) ?: '[]',
            'category_states_json' => $encodedMerged,
            'status'               => $newShopStatus,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, array{status: string, updated_at: string, source: string}>
     */
    public function extractEffectiveStates(array $row, string $statusColumn): array
    {
        $states = $this->mergeEngine->parseCategoryStates($row['category_states_json'] ?? null);
        $active = $this->decodeList($row['categories'] ?? '[]');
        $status = (string) ($row[$statusColumn] ?? '');
        $ts = (string) ($row['updated_at'] ?? gmdate(self::TS_FORMAT));
        $source = (string) ($row['source'] ?? 'sync');

        if ($states === [] && $active !== []) {
            return $this->mergeEngine->applyExplicitSelection([], $active, $ts, $source, false);
        }
        if ($status === NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED && $active === [] && $states !== []) {
            return $this->mergeEngine->markAllUnsubscribed($states, [], $ts, $source);
        }

        return $states;
    }

    /**
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $existingCrm
     * @param array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null $match
     */
    private function applyPartnerMatch(array &$payload, ?array $existingCrm, ?array $match): void
    {
        if ($match === null) {
            return;
        }
        if (empty($existingCrm['contact_id']) && $match['contact_id'] !== null) {
            $payload['contact_id'] = $match['contact_id'];
        }
        if (empty($existingCrm['related_party_ref']) && $match['related_party_ref'] !== null) {
            $payload['related_party_ref'] = $match['related_party_ref'];
            $payload['company_id'] = $match['company_id'];
            $payload['partner_id'] = $match['partner_id'];
        }
        if ($payload['first_name'] === '' && $match['first_name'] !== '') {
            $payload['first_name'] = $match['first_name'];
        }
        if ($payload['last_name'] === null && $match['last_name'] !== '') {
            $payload['last_name'] = $match['last_name'];
        }
    }

    /** @return list<string> */
    private function decodeList(mixed $raw): array
    {
        $arr = [];
        if (is_array($raw)) {
            $arr = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $arr = is_array($decoded) ? $decoded : [];
        }

        return $this->mergeEngine->sanitizeCategoryList(array_values($arr));
    }

    private function pickNonEmpty(mixed $primary, mixed $fallback): string
    {
        $p = trim((string) $primary);

        return $p !== '' ? $p : trim((string) $fallback);
    }

    private function pickNullable(mixed $primary, mixed $fallback): ?string
    {
        $val = $this->pickNonEmpty($primary, $fallback);

        return $val !== '' ? $val : null;
    }
}
