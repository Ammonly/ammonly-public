<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\DeclarativeFieldPayloadResult;
use App\Core\Engine\Application\Service\DeclarativeFieldPayloadNormalizer;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Forms\Domain\Service\CampaignPublicNameListParser;
use App\Modules\Cms\Start\Forms\Domain\Service\NewsletterPluginFieldSpecParser;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for Storefront Newsletter subscription (`POST /shop/newsletter/subscribe`).
 *
 * @package App\Modules\Cms\Start\Forms\Application\DTO
 */
final class CmsNewsletterSubscribeDto
{
    #[Required(message: 'Please provide an email address.')]
    #[Email(message: 'Please provide a valid email address.')]
    #[Length(max: 191, greaterThanMaxMessage: 'Email address is too long.')]
    public string $email = '';

    #[Length(max: 64, skipOnEmpty: true, greaterThanMaxMessage: 'First name is too long.')]
    public string $firstName = '';

    #[Length(max: 64, skipOnEmpty: true, greaterThanMaxMessage: 'Last name is too long.')]
    public ?string $lastName = null;

    /** @var list<string> */
    public array $campaigns = [];

    /** @var list<string> */
    public array $categories = [];

    /** @var array<string, string> */
    public array $contactPayload = [];

    #[Length(max: 64, skipOnEmpty: true)]
    public string $source = 'shop_plugin';

    #[Length(max: 12, skipOnEmpty: true)]
    public string $languageCode = '';

    public string $powPayload = '';
    #[Data('website_url')]
    public string $honeypot = '';

    /**
     * @param array<int, mixed>|string|null $categories
     */
    public function __construct(
        string $email = '',
        string $firstName = '',
        ?string $lastName = null,
        array|string|null $categories = null,
        string $source = 'shop_plugin',
        string $powPayload = '',
        #[Data('website_url')]
        string $honeypot = '',
    ) {
        $this->email = strtolower(trim($email));
        $this->firstName = trim($firstName);
        $this->lastName = self::normalizeNullable($lastName);
        $parsedCampaigns = CampaignPublicNameListParser::parse($categories);
        $this->campaigns = $parsedCampaigns;
        $this->categories = $parsedCampaigns;
        $this->source = self::sanitizeSource($source);
        $this->powPayload = trim($powPayload);
        $this->honeypot = trim($honeypot);
    }

    /** @param array<string, mixed> $contactPayload */
    public function withContactPayload(array $contactPayload): self
    {
        $this->contactPayload = self::sanitizeContactPayloadMap($contactPayload);

        return $this;
    }

    public function withLanguage(string $languageCode): self
    {
        $this->languageCode = self::sanitizeLanguage($languageCode);

        return $this;
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'email' => $this->email = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'first_name', 'firstName' => $this->firstName = is_scalar($value) ? trim((string) $value) : '',
            'last_name', 'lastName' => $this->lastName = is_scalar($value)
                ? self::normalizeNullable((string) $value)
                : null,
            'campaigns', 'campaign_names', 'campaign_public_name', 'categories', 'category', 'category_code' =>
                $this->appendCampaigns($value),
            'contact_payload', 'contactPayload' =>
                $this->contactPayload = array_merge(
                    $this->contactPayload,
                    self::sanitizeContactPayloadMap(is_array($value) ? $value : [])
                ),
            'phone', 'secondary_phone', 'c_o', 'job_title', 'address_city', 'address_country' =>
                $this->setSingleContactField($name, $value),
            'source' => $this->source = is_scalar($value)
                ? self::sanitizeSource((string) $value)
                : 'shop_plugin',
            'language_code', 'languageCode', 'locale' => $this->languageCode = is_scalar($value)
                ? self::sanitizeLanguage((string) $value)
                : '',
            'pow_payload', 'powPayload' => $this->powPayload = is_scalar($value) ? trim((string) $value) : '',
            'website_url', 'honeypot' => $this->honeypot = is_scalar($value) ? trim((string) $value) : '',
            default => null,
        };
    }

    /**
     * Returns deduplicated, validated public campaign names even if Yii3 Hydrator populated `$campaigns`
     * or `$categories` directly.
     *
     * @return list<string>
     */
    public function sanitizedCampaigns(): array
    {
        $merged = CampaignPublicNameListParser::parse(array_merge($this->campaigns, $this->categories));
        $this->campaigns = $merged;
        $this->categories = $merged;

        return $merged;
    }

    /**
     * @return list<string>
     */
    public function sanitizedCategories(): array
    {
        return $this->sanitizedCampaigns();
    }

    /**
     * @return array<string, string>
     */
    public function sanitizedContactPayload(): array
    {
        $this->contactPayload = self::sanitizeContactPayloadMap($this->contactPayload);

        return $this->contactPayload;
    }

    /**
     * Normalizes and validates `first_name` (`1001`), `last_name` (`1001`), and `email` (`1003`)
     * against Shop-tier `cms_newsletter` metadata via the central `DeclarativeFieldPayloadNormalizer`.
     */
    public function validateViaFieldEngine(
        ?DeclarativeFieldPayloadNormalizer $normalizer = null,
    ): DeclarativeFieldPayloadResult {
        $engine = $normalizer
            ?? new DeclarativeFieldPayloadNormalizer(null, CmsTierContext::prefix(), null, null, true);
        $specs = NewsletterPluginFieldSpecParser::buildEngineFieldSpecs(['first_name', 'last_name', 'email']);
        $res = $engine->normalizeAndValidate('cms_forms', [
            'first_name' => $this->firstName,
            'last_name'  => $this->lastName ?? '',
            'email'      => $this->email,
        ], $specs);
        if ($res->isValid) {
            $this->firstName = trim((string) ($res->data['first_name'] ?? $this->firstName));
            $this->lastName = self::normalizeNullable((string) ($res->data['last_name'] ?? ($this->lastName ?? '')));
            $this->email = strtolower(trim((string) ($res->data['email'] ?? $this->email)));
        }

        return $res;
    }

    private function appendCampaigns(mixed $value): void
    {
        $parsed = CampaignPublicNameListParser::parse($value);
        if ($parsed !== []) {
            $merged = CampaignPublicNameListParser::parse(array_merge($this->campaigns, $this->categories, $parsed));
            $this->campaigns = $merged;
            $this->categories = $merged;
        }
    }

    private function setSingleContactField(string $fieldKey, mixed $value): void
    {
        if (!is_scalar($value)) {
            return;
        }
        $clean = self::sanitizeContactPayloadMap([$fieldKey => $value]);
        if ($clean !== []) {
            $this->contactPayload = array_merge($this->contactPayload, $clean);
        }
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<string, string>
     */
    private static function sanitizeContactPayloadMap(array $raw): array
    {
        $candidates = self::extractRawContactCandidates($raw);
        if ($candidates === []) {
            return [];
        }

        $specs = NewsletterPluginFieldSpecParser::buildEngineFieldSpecs(array_keys($candidates));
        $normalized = (new DeclarativeFieldPayloadNormalizer(null, CmsTierContext::prefix()))
            ->normalizeAndValidate('cms_contacts', $candidates, $specs);

        $out = [];
        foreach ($candidates as $k => $fallback) {
            $val = isset($normalized->errors[$k]) ? null : ($normalized->data[$k] ?? $fallback);
            if (is_scalar($val) && trim((string) $val) !== '') {
                $out[$k] = trim((string) $val);
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<string, string>
     */
    private static function extractRawContactCandidates(array $raw): array
    {
        $allowed = NewsletterPluginFieldSpecParser::ALLOWED_CONTACT_FIELDS;
        $candidates = [];
        foreach ($raw as $key => $val) {
            $normKey = is_string($key) ? strtolower(trim($key)) : '';
            if (
                !is_scalar($val)
                || in_array($normKey, ['', 'first_name', 'last_name', 'email'], true)
                || !isset($allowed[$normKey])
            ) {
                continue;
            }
            $cleanVal = preg_replace('/[\x00-\x1F\x7F]/u', '', trim((string) $val)) ?? '';
            if ($cleanVal !== '') {
                $candidates[$normKey] = mb_substr($cleanVal, 0, $allowed[$normKey]['max_length'], 'UTF-8');
            }
        }

        return $candidates;
    }

    private static function normalizeNullable(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function sanitizeSource(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return preg_match('/^[a-z0-9_\-]{1,64}$/', $clean) === 1 ? $clean : 'shop_plugin';
    }

    private static function sanitizeLanguage(string $raw): string
    {
        $clean = strtolower(substr(trim($raw), 0, 2));

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : '';
    }
}
