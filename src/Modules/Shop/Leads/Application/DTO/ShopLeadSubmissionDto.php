<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for Storefront B2B Lead & Partner Modal submissions
 * (`POST /shop/lead-inquiry/submit` & `POST /api/v1/shop/lead-inquiry/submit`).
 *
 * Supports both snake_case HTML form fields (`company_name`, `privacy_accepted`) and
 * camelCase REST JSON keys (`companyName`, `privacyAccepted`) via `RequestValidationService`.
 *
 * @package App\Modules\Shop\Leads\Application\DTO
 */
final class ShopLeadSubmissionDto
{
    #[Required]
    #[Length(min: 2, max: 191)]
    public string $companyName = '';

    #[Required]
    #[Length(min: 2, max: 191)]
    public string $fullName = '';

    #[Required]
    #[Length(min: 5, max: 64)]
    #[Regex(pattern: '/^[0-9+\-\s().]{5,64}$/')]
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
        $clean = preg_replace('/[^a-z0-9_-]/', '_', strtolower(trim($this->formKey))) ?? '';
        $trimmed = trim($clean, '_-');

        return $trimmed !== '' ? substr($trimmed, 0, 64) : 'partner_application';
    }

    public function normalizedLeadType(): string
    {
        return strtolower(trim($this->leadType)) === 'company' ? 'company' : 'partner';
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
