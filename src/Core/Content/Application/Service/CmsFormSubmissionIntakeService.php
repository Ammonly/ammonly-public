<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\DTO\CmsFormSubmitRequestDto;
use App\Core\Content\Domain\Contract\CmsFormSubmissionRepositoryInterface;
use App\Core\Content\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Engine\Application\Service\DeclarativeFieldPayloadNormalizer;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Closure;

/**
 * Canonical Tier-Local CMS Interactive Form Intake, Telemetry & Validation Engine (`cms_form`).
 *
 * Enforces deactivation checks, honeypot decoys, Proof-of-Work anti-bot challenges, `UIType` validation,
 * disposable domain blocking, frozen GDPR consent wording snapshots + IP/UA capture, and zero-PII form stats.
 */
final readonly class CmsFormSubmissionIntakeService
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string STATUS_REJECTED_SPAM = 'rejected_spam';
    private const string STATUS_REJECTED_VALIDATION = 'rejected_validation';

    private DeclarativeFieldPayloadNormalizer $fieldNormalizer;

    /** @param ?Closure(array<string, mixed>, array<string, mixed>): void $doubleOptInCallback */
    public function __construct(
        private CmsFormSubmissionRepositoryInterface $repository,
        ?DeclarativeFieldPayloadNormalizer $fieldNormalizer = null,
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforceGlobalPow = false,
        private ?Closure $doubleOptInCallback = null,
        ?AppTier $tier = null,
    ) {
        $effTier = $tier ?? self::resolveDefaultCmsTier();
        $this->fieldNormalizer = $fieldNormalizer
            ?? new DeclarativeFieldPayloadNormalizer(null, $effTier->prefix(), null, null, true);
    }

    public function recordFormView(string $formKey, ?int $pageId = null, ?string $statDate = null): void
    { $this->repository->recordFormView($formKey, $pageId, $statDate); }

    /** @return array<string, mixed> */
    public function fetchFormStatistics(string $formKey, ?string $fromDate = null, ?string $toDate = null): array
    { return $this->repository->fetchFormStatistics($formKey, $fromDate, $toDate); }

    /** @param array<string, mixed> $meta @return array<string, mixed> */
    public function submit(CmsFormSchemaDefinition $schema, CmsFormSubmitRequestDto $dto, array $meta = []): array
    {
        $ctx = $this->normalizeMetaContext($dto, $meta);
        $earlyOutcome = $this->evaluateInactiveOrHoneypot($schema, $dto, $ctx)
            ?? $this->evaluateSpamAndFieldGuards($schema, $dto, $ctx);
        if ($earlyOutcome !== null) {
            return $earlyOutcome;
        }
        $validated = $this->extractValidatedPayloadAndConsents($schema, $dto, $ctx['locale']);
        if ($validated['consent_errors'] !== []) {
            $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_VALIDATION, 'validation_failed');
            return self::failureOutcome(
                422, 'Required consent acknowledgement is missing.', $validated['consent_errors']
            );
        }

        return $this->persistAndTriggerOptionalDoi($schema, $dto, $validated, $ctx);
    }

    /** @param array<string, mixed> $meta @return array<string, mixed> */
    private function normalizeMetaContext(CmsFormSubmitRequestDto $dto, array $meta): array
    {
        $rawLocale = (string) ($meta['locale'] ?? ($dto->languageCode ?: 'en'));
        $ua = isset($meta['user_agent']) && is_string($meta['user_agent']) && trim($meta['user_agent']) !== ''
            ? mb_substr(trim($meta['user_agent']), 0, 512, 'UTF-8')
            : null;

        return [
            'locale'      => strtolower(substr(trim($rawLocale), 0, 5)) ?: 'en',
            'page_id'     => isset($meta['page_id']) && (int) $meta['page_id'] > 0 ? (int) $meta['page_id'] : null,
            'ip'          => trim((string) ($meta['client_ip'] ?? '')),
            'page_active' => !array_key_exists('page_active', $meta) || (bool) $meta['page_active'],
            'user_agent'  => $ua,
            'actor_id'    => isset($meta['actor_user_id']) && (int) $meta['actor_user_id'] > 0
                ? (int) $meta['actor_user_id']
                : 1,
            'source'      => trim((string) ($meta['source'] ?? 'cms_form')) ?: 'cms_form',
        ];
    }

    /** @param array{locale: string, page_id: ?int, ip: string, page_active: bool} $ctx @return ?array<string, mixed> */
    private function evaluateInactiveOrHoneypot(
        CmsFormSchemaDefinition $schema, CmsFormSubmitRequestDto $dto, array $ctx,
    ): ?array {
        if (!$ctx['page_active'] || !$schema->isActive) {
            $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_VALIDATION, 'form_inactive');
            $msg = $schema->inactiveMessageForLocale($ctx['locale']);

            return self::failureOutcome(410, $msg, ['_form' => $msg]);
        }
        if (trim($dto->websiteUrl) === '') {
            return null;
        }
        $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_SPAM, 'spam_honeypot');

        return [
            'accepted' => true, 'http_status' => 201, 'decoy' => true, 'submission_id' => 0, 'event_uuid' => '',
            'message' => $schema->thankYouMessageForLocale($ctx['locale']),
            'redirect_url' => $schema->redirectUrl, 'errors' => [],
        ];
    }

    /** @param array{locale: string, page_id: ?int, ip: string} $ctx @return ?array<string, mixed> */
    private function evaluateSpamAndFieldGuards(
        CmsFormSchemaDefinition $schema, CmsFormSubmitRequestDto $dto, array $ctx,
    ): ?array {
        if (!$this->isPowValid($schema, $dto)) {
            $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_SPAM, 'spam_pow_failed');
            $powMsg = 'Anti-bot challenge verification failed.';

            return self::failureOutcome(422, $powMsg, ['pow_payload' => $powMsg]);
        }

        return $this->evaluateFieldAndDomainRules($schema, $dto, $ctx);
    }

    /** @param array{locale: string, page_id: ?int, ip: string} $ctx @return ?array<string, mixed> */
    private function evaluateFieldAndDomainRules(
        CmsFormSchemaDefinition $schema, CmsFormSubmitRequestDto $dto, array $ctx,
    ): ?array {
        $engineSpecs = $schema->buildEngineFieldSpecs($ctx['locale']);
        $fieldResult = $this->fieldNormalizer->normalizeAndValidate('cms_forms', $dto->fields, $engineSpecs);
        $optionErrors = $this->validateAllowedSelectOptions($schema, $fieldResult->data);
        $mergedErrors = array_merge($fieldResult->errors, $optionErrors);
        if ($mergedErrors !== []) {
            $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_VALIDATION, 'validation_failed');

            return self::failureOutcome(422, 'Please check the highlighted form fields.', $mergedErrors);
        }
        if ($this->isSubmittedEmailBlocked($schema, $fieldResult->data)) {
            $this->recordRejection($schema, $ctx, self::STATUS_REJECTED_SPAM, 'disposable_email_domain');

            return self::failureOutcome(422, 'Disposable or blocked email domains are not accepted.', [
                'email' => 'Please provide a valid business or personal email address.',
            ]);
        }

        return null;
    }

    private function recordRejection(
        CmsFormSchemaDefinition $schema, array $ctx, string $status, string $reason
    ): void {
        $this->repository->recordRejectedAttempt(
            $schema->formKey, $schema->formType, $ctx['page_id'], $status, $reason, $ctx['ip'], $ctx['locale']
        );
    }

    private function isPowValid(CmsFormSchemaDefinition $schema, CmsFormSubmitRequestDto $dto): bool
    {
        $mustVerify = $schema->requirePow || $this->enforceGlobalPow;
        if ($this->powChallengeService === null || (!$mustVerify && $dto->powPayload === '')) {
            return true;
        }

        return $dto->powPayload !== '' && $this->powChallengeService->verifySolution($dto->powPayload);
    }

    /** @param array<string, mixed> $normalizedData */
    private function isSubmittedEmailBlocked(CmsFormSchemaDefinition $schema, array $normalizedData): bool
    {
        $email = $schema->blockDisposableEmails && isset($normalizedData['email'])
            ? strtolower(trim((string) $normalizedData['email']))
            : '';
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }

        return $this->repository->isEmailDomainBlocked(substr($email, (int) strrpos($email, '@') + 1));
    }

    /**
     * @param array<string, mixed> $normalizedData
     * @return array<string, string>
     */
    private function validateAllowedSelectOptions(CmsFormSchemaDefinition $schema, array $normalizedData): array
    {
        $errors = [];
        foreach ($schema->fields as $field) {
            $val = $normalizedData[$field->fieldKey] ?? null;
            $isSelect = in_array(
                $field->uitypeId,
                [UiTypeId::SingleSelect->value, UiTypeId::MultiSelect->value],
                true
            ) && $field->options !== [];
            if (!$isSelect || $val === null || $val === '') {
                continue;
            }
            $allowed = $field->allowedOptionValues();
            foreach (is_array($val) ? array_map('strval', $val) : [(string) $val] as $cand) {
                if ($cand !== '' && !in_array($cand, $allowed, true)) {
                    $errors[$field->fieldKey] = sprintf('Invalid option selected for "%s".', $field->fieldKey);
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractValidatedPayloadAndConsents(
        CmsFormSchemaDefinition $schema,
        CmsFormSubmitRequestDto $dto,
        string $locale,
    ): array {
        $engineSpecs = $schema->buildEngineFieldSpecs($locale);
        $normalized = $this->fieldNormalizer->normalizeAndValidate('cms_forms', $dto->fields, $engineSpecs)->data;
        $nowUtc = gmdate(self::TS_MICRO);
        [$frozenConsents, $consentErrors, $doiClauses, $versions] = [[], [], [], []];
        foreach ($schema->consents as $clause) {
            $granted = in_array($dto->consents[$clause->clauseKey] ?? false, [true, 1, '1', 'true', 'yes', 'on'], true);
            if ($clause->required && !$granted) {
                $errKey = 'consents.' . $clause->clauseKey;
                $consentErrors[$errKey] = sprintf('Consent "%s" is required.', $clause->clauseKey);
            }
            $frozen = $clause->freezeDecision($granted, $locale, $nowUtc);
            $frozenConsents[] = $frozen;
            if ($granted) {
                $versions[] = $frozen['version'];
                if ($clause->requireDoubleOptIn) {
                    $doiClauses[] = $frozen;
                }
            }
        }

        return [
            'fields' => $normalized, 'consents' => $frozenConsents,
            'version' => substr($versions[0] ?? '2026.1', 0, 64),
            'doi_clauses' => $doiClauses, 'consent_errors' => $consentErrors,
        ];
    }

    /**
     * @param array<string, mixed> $validated
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function persistAndTriggerOptionalDoi(
        CmsFormSchemaDefinition $schema,
        CmsFormSubmitRequestDto $dto,
        array $validated,
        array $ctx,
    ): array {
        $fields = $validated['fields'];
        [$firstName, $lastName] = self::resolveFirstAndLastName($fields);
        $email = self::nonEmptyTrim($fields['email'] ?? null, true);
        $doiClauses = $validated['doi_clauses'];
        $status = ($schema->formType === 'newsletter' && $doiClauses !== []) ? 'subscribed' : 'accepted';

        $safeSource = SafeRedirectPathNormalizer::isSafe($dto->sourceUrl) ? trim($dto->sourceUrl) : null;

        $record = [
            'form_key'             => $schema->formKey,
            'form_type'            => $schema->formType,
            'page_id'              => $ctx['page_id'],
            'campaign_public_name' => $schema->campaignPublicName,
            'company_name'         => self::nonEmptyTrim($fields['company_name'] ?? null),
            'first_name'           => $firstName,
            'last_name'            => $lastName !== '' ? $lastName : null,
            'email'                => $email,
            'phone'                => self::nonEmptyTrim($fields['phone'] ?? null),
            'submission_status'    => $status,
            'requested_action'     => $schema->formType === 'newsletter' ? 'subscribe' : 'submit',
            'occurred_at'          => gmdate(self::TS_MICRO),
            'ip_address'           => $ctx['ip'] !== '' ? substr((string) $ctx['ip'], 0, 45) : null,
            'user_agent'           => $ctx['user_agent'],
            'source'               => $ctx['source'],
            'source_url'           => $safeSource,
            'language_code'        => $ctx['locale'],
            'consent_version'      => $validated['version'],
            'consents_json'        => $validated['consents'],
            'payload_json'         => $fields,
            'context_json'         => $this->assembleServerContext($schema, $dto->utm),
            'created_by'           => $ctx['actor_id'],
            'owner'                => $ctx['actor_id'],
        ];

        $receipt = $this->repository->persistAcceptedSubmission($record);
        if ($doiClauses !== [] && $email !== null && $this->doubleOptInCallback !== null) {
            ($this->doubleOptInCallback)($record + ['event_uuid' => $receipt->eventUuid], $doiClauses);
        }

        return [
            'accepted' => true, 'http_status' => 201, 'decoy' => false,
            'submission_id' => $receipt->recordId, 'event_uuid' => $receipt->eventUuid,
            'message' => $schema->thankYouMessageForLocale((string) $ctx['locale']),
            'redirect_url' => $schema->redirectUrl, 'errors' => [],
        ];
    }

    private static function nonEmptyTrim(mixed $val, bool $lowercase = false): ?string
    {
        $clean = is_scalar($val) ? trim((string) $val) : '';
        if ($clean === '') {
            return null;
        }
        return $lowercase ? mb_strtolower($clean, 'UTF-8') : $clean;
    }

    /** @param array<string, mixed> $rawUtm @return array<string, string> */
    private function assembleServerContext(CmsFormSchemaDefinition $schema, array $rawUtm): array
    {
        $urlCaptured = [];
        foreach ($schema->allowedUrlParams as $paramKey) {
            if (isset($rawUtm[$paramKey]) && is_scalar($rawUtm[$paramKey])) {
                $val = mb_substr(trim(strip_tags((string) $rawUtm[$paramKey])), 0, 191, 'UTF-8');
                if ($val !== '') {
                    $urlCaptured[$paramKey] = $val;
                }
            }
        }

        return array_merge($urlCaptured, $schema->fixedContext);
    }

    /** @param array<string, mixed> $fields @return array{0: string, 1: string} */
    public static function resolveFirstAndLastName(array $fields): array
    {
        $fn = trim((string) ($fields['first_name'] ?? ''));
        $ln = trim((string) ($fields['last_name'] ?? ''));
        if ($fn !== '' || $ln !== '') {
            return [mb_substr($fn, 0, 64, 'UTF-8'), mb_substr($ln, 0, 64, 'UTF-8')];
        }
        $rawFull = (string) ($fields['full_name'] ?? ($fields['name'] ?? ''));
        $full = trim((string) preg_replace('/\s+/', ' ', $rawFull));
        if ($full === '') {
            return ['', ''];
        }
        $parts = explode(' ', $full, 2);
        $second = isset($parts[1]) ? mb_substr(trim($parts[1]), 0, 64, 'UTF-8') : '';

        return [mb_substr($parts[0], 0, 64, 'UTF-8'), $second];
    }

    private static function resolveDefaultCmsTier(): AppTier
    {
        foreach (TierRegistry::all() as $desc) {
            if ($desc->hasCapability('cms')) {
                return AppTier::from($desc->name);
            }
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    /** @param array<string, string> $errors @return array<string, mixed> */
    private static function failureOutcome(int $httpStatus, string $message, array $errors): array
    {
        return [
            'accepted' => false, 'http_status' => $httpStatus, 'decoy' => false,
            'submission_id' => 0, 'event_uuid' => '', 'message' => $message,
            'redirect_url' => null, 'errors' => $errors,
        ];
    }
}
