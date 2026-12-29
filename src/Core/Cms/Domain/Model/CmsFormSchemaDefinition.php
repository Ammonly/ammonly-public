<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\PageNodeInterface;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Security\Http\SafeRedirectPathNormalizer;

/**
 * Immutable Value Object representing the complete declarative schema of a `cms_form` page.
 */
final readonly class CmsFormSchemaDefinition
{
    public const array ALLOWED_FORM_TYPES = ['lead', 'contact', 'ticket', 'inquiry', 'newsletter', 'custom'];
    public const array DEFAULT_ALLOWED_URL_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    ];
    private const string DEFAULT_SUBMIT_LABEL = 'Send Inquiry';
    private const string DEFAULT_THANK_YOU = 'Thank you! Your submission has been received.';
    private const string DEFAULT_INACTIVE = 'This form is currently closed and not accepting new submissions.';

    public string $formKey;
    public string $formType;
    public ?string $redirectUrl;
    public int $rateLimitPerWindow;

    /**
     * @param list<CmsFormFieldDefinition> $fields @param list<CmsFormConsentClause> $consents
     * @param array<string, string> $submitButtonLabels @param array<string, string> $thankYouMessages
     * @param array<string, string> $inactiveMessages @param array<string, string> $fixedContext
     * @param list<string> $allowedUrlParams
     */
    public function __construct(
        string $formKey,
        string $formType = 'lead',
        public bool $isActive = true,
        public array $fields = [],
        public array $consents = [],
        public array $submitButtonLabels = [],
        public array $thankYouMessages = [],
        public array $inactiveMessages = [],
        ?string $redirectUrl = null,
        public ?string $campaignPublicName = null,
        public array $fixedContext = [],
        public array $allowedUrlParams = self::DEFAULT_ALLOWED_URL_PARAMS,
        public bool $requirePow = false,
        public bool $blockDisposableEmails = true,
        int $rateLimitPerWindow = 15,
    ) {
        $this->formKey = self::normalizeFormKey($formKey);
        $normType = strtolower(trim($formType));
        $this->formType = in_array($normType, self::ALLOWED_FORM_TYPES, true) ? $normType : 'custom';
        $this->redirectUrl = ($redirectUrl !== null && SafeRedirectPathNormalizer::isSafe($redirectUrl))
            ? trim($redirectUrl)
            : null;
        $this->rateLimitPerWindow = max(1, min(100, $rateLimitPerWindow));
    }

    public static function fromPageNode(?PageNodeInterface $page, string $fallbackKey = 'cms_form'): self
    {
        if ($page === null) {
            return self::defaultSchema($fallbackKey);
        }
        $slugKey = $page->pageSlug() !== '' ? $page->pageSlug() : $fallbackKey;
        $rawJson = $page->toAccessRow()['form_schema_json'] ?? null;

        return self::fromJsonOrArray(is_string($rawJson) ? $rawJson : null, $slugKey);
    }

    /**
     * @param array<string, mixed>|string|null $raw
     */
    public static function fromJsonOrArray(array|string|null $raw, string $fallbackKey = 'cms_form'): self
    {
        $decoded = null;
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            return self::defaultSchema($fallbackKey);
        }

        $fields = self::parseFields($decoded['fields'] ?? null);
        $consents = self::parseConsents($decoded['consents'] ?? null);
        $formKey = trim((string) ($decoded['form_key'] ?? ''));
        $campaign = isset($decoded['campaign_public_name']) ? trim((string) $decoded['campaign_public_name']) : '';

        return new self(
            formKey: $formKey !== '' ? $formKey : $fallbackKey,
            formType: (string) ($decoded['form_type'] ?? 'lead'),
            isActive: !array_key_exists('is_active', $decoded) || self::toBool($decoded['is_active']),
            fields: $fields !== [] ? $fields : self::defaultFields(),
            consents: $consents !== [] ? $consents : self::defaultConsents(),
            submitButtonLabels: self::parseTextMap(
                $decoded['submit_button_labels'] ?? null,
                self::DEFAULT_SUBMIT_LABEL
            ),
            thankYouMessages: self::parseTextMap($decoded['thank_you_messages'] ?? null, self::DEFAULT_THANK_YOU),
            inactiveMessages: self::parseTextMap($decoded['inactive_messages'] ?? null, self::DEFAULT_INACTIVE),
            redirectUrl: is_string($decoded['redirect_url'] ?? null) ? $decoded['redirect_url'] : null,
            campaignPublicName: $campaign !== '' ? mb_substr($campaign, 0, 191, 'UTF-8') : null,
            fixedContext: self::parseFixedContext($decoded['fixed_context'] ?? null),
            allowedUrlParams: self::parseAllowedUrlParams($decoded['allowed_url_params'] ?? null),
            requirePow: self::toBool($decoded['require_pow'] ?? false),
            blockDisposableEmails: !array_key_exists('block_disposable_emails', $decoded)
                || self::toBool($decoded['block_disposable_emails']),
            rateLimitPerWindow: (int) ($decoded['rate_limit_per_window'] ?? 15),
        );
    }

    public static function defaultSchema(string $formKey = 'contact_form'): self
    {
        return new self(
            formKey: $formKey,
            formType: 'lead',
            isActive: true,
            fields: self::defaultFields(),
            consents: self::defaultConsents(),
            submitButtonLabels: ['en' => self::DEFAULT_SUBMIT_LABEL],
            thankYouMessages: ['en' => self::DEFAULT_THANK_YOU],
            inactiveMessages: ['en' => self::DEFAULT_INACTIVE],
        );
    }

    public static function b2bLeadPreset(
        string $formKey,
        string $leadType = 'partner',
        string $campaignPublicName = '',
        bool $showMessage = true,
        bool $showNewsletter = false,
    ): self {
        [$str, $ph, $em, $ta] = [
            UiTypeId::StringInput->value, UiTypeId::PhoneInput->value,
            UiTypeId::EmailInput->value, UiTypeId::TextArea->value,
        ];
        $fields = [
            new CmsFormFieldDefinition('company_name', $str, ['en' => 'Company Name'], [], true),
            new CmsFormFieldDefinition('full_name', $str, ['en' => 'Full Name'], [], true),
            new CmsFormFieldDefinition('phone', $ph, ['en' => 'Phone'], [], true, 64, [], null, 6),
            new CmsFormFieldDefinition('email', $em, ['en' => 'Email'], [], true, 191, [], null, 6),
        ];
        if ($showMessage) {
            $fields[] = new CmsFormFieldDefinition('message', $ta, ['en' => 'Short Notes'], [], false, 4000);
        }
        $consents = self::defaultConsents();
        $cleanCamp = trim($campaignPublicName);
        if ($showNewsletter && $cleanCamp !== '') {
            $consents[] = new CmsFormConsentClause(
                clauseKey: 'newsletter_opt_in',
                wordings: ['en' => 'Also send me product briefings and partner updates (optional).'],
                required: false,
                requireDoubleOptIn: true,
                campaignPublicName: $cleanCamp,
            );
        }

        return new self(
            formKey: $formKey,
            formType: 'lead',
            fields: $fields,
            consents: $consents,
            campaignPublicName: $cleanCamp !== '' ? $cleanCamp : null,
            fixedContext: ['lead_type' => strtolower(trim($leadType)) === 'company' ? 'company' : 'partner'],
        );
    }

    public function submitLabelForLocale(string $locale): string
    { return self::pickLocalized($this->submitButtonLabels, $locale, self::DEFAULT_SUBMIT_LABEL); }

    public function thankYouMessageForLocale(string $locale): string
    { return self::pickLocalized($this->thankYouMessages, $locale, self::DEFAULT_THANK_YOU); }

    public function inactiveMessageForLocale(string $locale): string
    { return self::pickLocalized($this->inactiveMessages, $locale, self::DEFAULT_INACTIVE); }

    /** @return array<string, array<string, mixed>> */
    public function buildEngineFieldSpecs(string $locale = 'en'): array
    {
        $specs = [];
        foreach ($this->fields as $field) {
            $specs[$field->fieldKey] = $field->toEngineFieldSpec($locale);
        }

        return $specs;
    }

    /**
     * Public browser-safe representation omitting server-only `fixed_context` routing secrets.
     *
     * @return array<string, mixed>
     */
    public function toPublicRenderArray(string $locale = 'en'): array
    {
        return [
            'form_key'           => $this->formKey,
            'form_type'          => $this->formType,
            'is_active'          => $this->isActive,
            'submit_label'       => $this->submitLabelForLocale($locale),
            'allowed_url_params' => $this->allowedUrlParams,
            'require_pow'        => $this->requirePow,
            'fields'             => array_map(static fn(CmsFormFieldDefinition $f): array => [
                'field_key'     => $f->fieldKey,
                'uitype_id'     => $f->uitypeId,
                'input_type'    => $f->htmlInputType(),
                'label'         => $f->labelForLocale($locale),
                'placeholder'   => $f->placeholderForLocale($locale),
                'required'      => $f->required,
                'max_length'    => $f->maxLength,
                'options'       => $f->localizedOptions($locale),
                'width_columns' => $f->widthColumns,
                'autocomplete'  => $f->autocomplete,
            ], $this->fields),
            'consents'           => array_map(static fn(CmsFormConsentClause $c): array => [
                'clause_key' => $c->clauseKey,
                'wording'    => $c->wordingForLocale($locale),
                'version'    => $c->versionForLocale($locale),
                'required'   => $c->required,
            ], $this->consents),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'form_key'                => $this->formKey,
            'form_type'               => $this->formType,
            'is_active'               => $this->isActive,
            'campaign_public_name'    => $this->campaignPublicName,
            'redirect_url'            => $this->redirectUrl,
            'require_pow'             => $this->requirePow,
            'block_disposable_emails' => $this->blockDisposableEmails,
            'rate_limit_per_window'   => $this->rateLimitPerWindow,
            'submit_button_labels'    => $this->submitButtonLabels,
            'thank_you_messages'      => $this->thankYouMessages,
            'inactive_messages'       => $this->inactiveMessages,
            'fixed_context'           => $this->fixedContext,
            'allowed_url_params'      => $this->allowedUrlParams,
            'fields'                  => array_map(
                static fn(CmsFormFieldDefinition $f): array => $f->toArray(),
                $this->fields
            ),
            'consents'                => array_map(
                static fn(CmsFormConsentClause $c): array => $c->toArray(),
                $this->consents
            ),
        ];
    }

    public static function normalizeFormKey(string $raw): string
    {
        $clean = trim(preg_replace('/[^\w\-]/', '_', strtolower(trim($raw))) ?? '', '_-');

        return $clean !== '' ? substr($clean, 0, 96) : 'cms_form';
    }

    /** @return list<CmsFormFieldDefinition> */
    private static function defaultFields(): array
    {
        [$str, $em, $ph, $ta] = [
            UiTypeId::StringInput->value, UiTypeId::EmailInput->value,
            UiTypeId::PhoneInput->value, UiTypeId::TextArea->value,
        ];

        return [
            new CmsFormFieldDefinition('full_name', $str, ['en' => 'Full Name'], [], true),
            new CmsFormFieldDefinition('email', $em, ['en' => 'Email'], [], true, 191, [], null, 6),
            new CmsFormFieldDefinition('phone', $ph, ['en' => 'Phone'], [], false, 64, [], null, 6),
            new CmsFormFieldDefinition('message', $ta, ['en' => 'Message'], [], true, 4000),
        ];
    }

    /** @return list<CmsFormConsentClause> */
    private static function defaultConsents(): array
    {
        $wording = 'I acknowledge the Privacy Policy and consent to processing my data to handle this request.';

        return [new CmsFormConsentClause('privacy_accepted', ['en' => $wording], true)];
    }

    /** @return list<CmsFormFieldDefinition> */
    private static function parseFields(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        [$seen, $out] = [[], []];
        foreach ($raw as $entry) {
            $def = is_array($entry) ? CmsFormFieldDefinition::fromArray($entry) : null;
            if ($def !== null && !isset($seen[$def->fieldKey])) {
                $seen[$def->fieldKey] = true;
                $out[] = $def;
            }
        }

        return array_slice($out, 0, 40);
    }

    /** @return list<CmsFormConsentClause> */
    private static function parseConsents(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        [$seen, $out] = [[], []];
        foreach ($raw as $entry) {
            $clause = is_array($entry) ? CmsFormConsentClause::fromArray($entry) : null;
            if ($clause !== null && !isset($seen[$clause->clauseKey])) {
                $seen[$clause->clauseKey] = true;
                $out[] = $clause;
            }
        }

        return array_slice($out, 0, 12);
    }

    /** @return array<string, string> */
    private static function parseTextMap(mixed $raw, string $defaultEn): array
    {
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $lang => $val) {
                $code = strtolower(substr(trim((string) $lang), 0, 5));
                $txt = is_scalar($val) ? mb_substr(trim(strip_tags((string) $val)), 0, 400, 'UTF-8') : '';
                if ($code !== '' && $txt !== '') {
                    $out[$code] = $txt;
                }
            }
        }

        return $out !== [] ? $out : ['en' => $defaultEn];
    }

    /** @return array<string, string> */
    private static function parseFixedContext(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            $key = trim(preg_replace('/[^\w]/', '_', strtolower(trim((string) $k))) ?? '', '_');
            $val = is_scalar($v) ? mb_substr(trim(strip_tags((string) $v)), 0, 191, 'UTF-8') : '';
            if ($key !== '' && $val !== '' && count($out) < 20) {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function parseAllowedUrlParams(mixed $raw): array
    {
        if (!is_array($raw)) {
            return self::DEFAULT_ALLOWED_URL_PARAMS;
        }
        $out = [];
        foreach ($raw as $item) {
            $key = trim(preg_replace('/[^\w\-]/', '', strtolower(trim((string) $item))) ?? '');
            if ($key !== '' && !in_array($key, $out, true) && count($out) < 16) {
                $out[] = substr($key, 0, 48);
            }
        }

        return $out;
    }

    /** @param array<string, string> $map */
    private static function pickLocalized(array $map, string $locale, string $fallback): string
    {
        $lang = strtolower(substr(trim($locale), 0, 2));

        return $map[$lang] ?? $map['en'] ?? (reset($map) ?: $fallback);
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
    }
}
