<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\SsoProviders\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for creating or updating an SSO Identity Provider in Panel.
 */
final class SsoProviderUpsertRequestDto
{
    private const string HTTPS_URL_PATTERN = '/^(?:|https:\/\/[^\s]+)$/';
    private const string HTTPS_URL_MSG = 'URL must use https:// scheme.';
    #[Callback(callback: [TierInputValidator::class, 'validateTierId'])]
    public int $tierId = 1;

    #[Required(message: 'Provider slug is required.')]
    #[Regex(pattern: '/^[a-z0-9][a-z0-9\-_]{1,62}$/', message: 'Slug must be lowercase alphanumeric/dashes.')]
    public string $slug = '';

    #[Required(message: 'Protocol is required.')]
    #[In(['oidc', 'saml2'], strict: true, message: 'Protocol must be oidc or saml2.')]
    public string $protocol = 'oidc';

    #[Required(message: 'Display name is required.')]
    #[Length(min: 2, max: 120)]
    public string $displayName = '';

    #[Length(max: 64)]
    public string $iconClass = 'bi bi-shield-lock';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $issuerUrl = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $discoveryUrl = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $authorizationEndpoint = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $tokenEndpoint = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $userinfoEndpoint = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $endSessionEndpoint = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $jwksUri = '';

    #[Length(max: 255)]
    public string $clientId = '';

    #[Length(max: 2048)]
    public string $clientSecret = '';

    #[Length(max: 512)]
    public string $samlEntityId = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $samlSsoUrl = '';

    #[Length(max: 512)]
    #[Regex(pattern: self::HTTPS_URL_PATTERN, message: self::HTTPS_URL_MSG)]
    public string $samlSloUrl = '';

    #[Length(max: 16384)]
    public string $samlX509Cert = '';

    #[Length(max: 512)]
    public string $spEntityId = '';

    #[Length(max: 16384)]
    public string $spX509Cert = '';

    #[Length(max: 16384)]
    public string $spSigningKey = '';

    /** @var list<string> */
    #[Count(max: 50)]
    public array $scopes = ['openid', 'profile', 'email'];

    /** @var array<string, string> */
    #[Count(max: 50)]
    public array $attributeMapping = [];

    /** @var array<string, array{profile_id?: int, access_id?: int, structure_id?: int}> */
    #[Count(max: 50)]
    public array $groupProfileMapping = [];

    /** @var list<string> */
    #[Count(max: 50)]
    public array $allowedDomains = [];

    public bool $jitEnabled = false;

    #[In(['verified_email', 'require_stepup', 'disabled'], strict: true)]
    public string $linkPolicy = 'verified_email';

    #[In(['trust_idp', 'adaptive', 'require_local'], strict: true)]
    public string $mfaPolicy = 'adaptive';

    public ?int $defaultProfileId = null;
    public ?int $defaultAccessId = null;
    public ?int $defaultStructureId = null;
    public int $sortOrder = 10;

    #[In([0, 1, 2, 3], strict: false)]
    public int $specialAccess = 1;

    #[Length(max: 256)]
    public string $currentPassword = '';

    #[Length(max: 32)]
    public string $mfaCode = '';
}
