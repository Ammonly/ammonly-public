<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Uuid;

/**
 * Validated System-Plane request DTO for `POST /api/v1/system/vault/verify-grant` on a `Persistent` tier.
 *
 * Verifies a dedicated share grant (`grant_selector` + `token_verifier` + optional Panel-decrypted
 * or envelope-protected password) against `{prefix}core_ephemeral_share_grants` (`PASSWORD_ARGON2ID`).
 *
 * @package App\Core\Sync\Vault\Application\DTO
 */
final readonly class SystemVaultVerifyGrantDto
{
    public const string SELECTOR_PATTERN = '/^[A-Za-z0-9_-]{8,32}$/';

    public function __construct(
        #[Required(message: 'lease_uuid is required.')]
        #[Uuid(message: 'lease_uuid must be a valid RFC 4122 UUID.')]
        public string $leaseUuid = '',
        #[Required(message: 'grant_selector is required.')]
        #[Regex(self::SELECTOR_PATTERN, message: 'grant_selector format is invalid.')]
        public string $grantSelector = '',
        #[Required(message: 'token_verifier is required.')]
        #[Length(min: 16, max: 128)]
        public string $tokenVerifier = '',
        #[Length(max: 4096, skipOnEmpty: true)]
        public ?string $passwordEnvelope = null,
        #[Length(max: 256, skipOnEmpty: true)]
        public ?string $plainPassword = null,
    ) {
    }
}
