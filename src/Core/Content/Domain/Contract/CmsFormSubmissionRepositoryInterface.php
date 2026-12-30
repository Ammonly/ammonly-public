<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;

/**
 * Tier-local persistence and zero-PII conversion statistics contract for CMS Interactive Forms (`cms_form`).
 *
 * @package App\Core\Content\Domain\Contract
 */
interface CmsFormSubmissionRepositoryInterface
{
    /**
     * Increments the daily zero-PII view counter for `$formKey`.
     */
    public function recordFormView(string $formKey, ?int $pageId = null, ?string $statDate = null): void;

    /**
     * Increments daily rejection counters (`rejected_spam` or `rejected_validation`) and optionally
     * writes a PII-redacted diagnostic event row on persistent tiers.
     */
    public function recordRejectedAttempt(
        string $formKey,
        string $formType,
        ?int $pageId,
        string $rejectionStatus,
        string $errorReason,
        string $ipAddress,
        string $locale,
    ): void;

    /**
     * Persists a validated submission inside `{prefix}mod_form_submissions_records` (using `Write-Only`
     * + `{prefix}core_sync_outbox` on `On-Demand` tiers) and increments daily `accepted_count`.
     *
     * @param array<string, mixed> $record
     */
    public function persistAcceptedSubmission(array $record): WriteOnlyIntakeReceipt;

    /**
     * Checks whether `$emailDomain` is blocked as disposable/malicious in `{prefix}mod_mail_reputation_records`
     * or matches the baseline disposable email sinkhole list.
     */
    public function isEmailDomainBlocked(string $emailDomain): bool;

    /**
     * Aggregates zero-PII conversion statistics for `$formKey` across an optional `[fromDate, toDate]` window.
     *
     * @return array{
     *     form_key: string,
     *     views: int,
     *     accepted: int,
     *     confirmed: int,
     *     materialized: int,
     *     rejected_spam: int,
     *     rejected_validation: int,
     *     conversion_rate: float
     * }
     */
    public function fetchFormStatistics(
        string $formKey,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array;
}
