<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\DTO\CmsFormSubmitRequestDto;
use App\Core\Cms\Domain\Model\CmsFormSchemaDefinition;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for Storefront B2B Lead & Partner Modal submissions
 * (`POST /shop/lead-inquiry/submit` & `POST /api/v1/cms/lead-inquiry/submit`),
 * bridged directly onto the unified `CmsFormSubmissionIntakeService` (`#146 cms_forms`).
 *
 * @package App\Modules\Cms\Start\Forms\Application\DTO
 */
final class CmsB2bLeadModalSubmitDto
{
    #[Required]
    #[Length(min: 2, max: 191)]
    public string $companyName = '';

    #[Required]
    #[Length(min: 2, max: 191)]
    public string $fullName = '';

    #[Required]
    #[Length(min: 5, max: 64)]
    public string $phone = '';

    #[Required]
    #[Email]
    #[Length(max: 191)]
    public string $email = '';

    #[Length(max: 4000, skipOnEmpty: true)]
    public string $message = '';

    #[Length(max: 64, skipOnEmpty: true)]
    public string $formKey = 'partner_application';

    #[In(['partner', 'company', 'PARTNER', 'COMPANY'], skipOnEmpty: true)]
    public string $leadType = 'partner';

    #[Length(max: 191, skipOnEmpty: true)]
    public string $campaignPublicName = '';

    #[Length(max: 12, skipOnEmpty: true)]
    public string $languageCode = '';

    #[Length(max: 500, skipOnEmpty: true)]
    public string $sourceUrl = '';

    public string|bool|int|null $privacyAccepted = false;

    public string|bool|int|null $newsletterOptIn = false;

    #[Length(max: 255, skipOnEmpty: true)]
    public string $websiteUrl = '';

    #[Length(max: 2048, skipOnEmpty: true)]
    public string $powPayload = '';

    public function __construct(
        string $companyName = '',
        string $fullName = '',
        string $phone = '',
        string $email = '',
        string $message = '',
        string|bool|int|null $privacyAccepted = false,
        string|bool|int|null $newsletterOptIn = false,
    ) {
        $this->companyName = $companyName;
        $this->fullName = $fullName;
        $this->phone = $phone;
        $this->email = $email;
        $this->message = $message;
        $this->privacyAccepted = self::parseBool($privacyAccepted);
        $this->newsletterOptIn = self::parseBool($newsletterOptIn);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $dto = new self(
            companyName: (string) ($data['companyName'] ?? $data['company_name'] ?? ''),
            fullName: (string) ($data['fullName'] ?? $data['full_name'] ?? ''),
            phone: (string) ($data['phone'] ?? ''),
            email: (string) ($data['email'] ?? ''),
            message: (string) ($data['message'] ?? ''),
            privacyAccepted: $data['privacyAccepted'] ?? $data['privacy_accepted'] ?? false,
            newsletterOptIn: $data['newsletterOptIn'] ?? $data['newsletter_opt_in'] ?? false,
        );
        $dto->formKey = (string) ($data['formKey'] ?? $data['form_key'] ?? 'partner_application');
        $dto->leadType = (string) ($data['leadType'] ?? $data['lead_type'] ?? 'partner');
        $dto->campaignPublicName = (string) ($data['campaignPublicName'] ?? $data['campaign_public_name'] ?? '');
        $dto->languageCode = (string) ($data['languageCode'] ?? $data['language_code'] ?? '');
        $dto->sourceUrl = (string) ($data['sourceUrl'] ?? $data['source_url'] ?? '');
        $dto->websiteUrl = (string) ($data['websiteUrl'] ?? $data['website_url'] ?? '');
        $dto->powPayload = (string) ($data['powPayload'] ?? $data['pow_payload'] ?? '');

        return $dto;
    }

    public function isPrivacyAccepted(): bool
    {
        return self::parseBool($this->privacyAccepted);
    }

    public function isNewsletterOptedIn(): bool
    {
        return self::parseBool($this->newsletterOptIn);
    }

    public function normalizedFormKey(): string
    {
        return CmsFormSchemaDefinition::normalizeFormKey($this->formKey ?: 'partner_application');
    }

    public function normalizedLeadType(): string
    {
        return strtolower(trim($this->leadType)) === 'company' ? 'company' : 'partner';
    }

    /**
     * Converts this modal payload into a declarative `b2bLeadPreset` schema and `CmsFormSubmitRequestDto`.
     *
     * @return array{0: CmsFormSchemaDefinition, 1: CmsFormSubmitRequestDto}
     */
    public function toCmsFormSchemaAndSubmitDto(): array
    {
        $campaign = trim($this->campaignPublicName);
        $showNwl = $this->isNewsletterOptedIn() && $campaign !== '';
        $schema = CmsFormSchemaDefinition::b2bLeadPreset(
            $this->normalizedFormKey(),
            $this->normalizedLeadType(),
            $campaign,
            true,
            $showNwl
        );
        $consents = ['privacy_accepted' => $this->isPrivacyAccepted()];
        if ($showNwl) {
            $consents['newsletter_opt_in'] = true;
        }
        $submitDto = new CmsFormSubmitRequestDto(
            fields: [
                'company_name' => $this->companyName,
                'full_name'    => $this->fullName,
                'phone'        => $this->phone,
                'email'        => $this->email,
                'message'      => $this->message,
            ],
            consents: $consents,
            sourceUrl: $this->sourceUrl,
            languageCode: $this->languageCode,
            websiteUrl: $this->websiteUrl,
            powPayload: $this->powPayload,
        );

        return [$schema, $submitDto];
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
