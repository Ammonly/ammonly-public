<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for Step 1 remote HTTPS hotfix inspection (`POST /api/v1/system/updates/hotfixes/inspect-url`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dto
 */
final readonly class InspectRemoteHotfixUrlRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 10, max: 2000)]
        #[Regex(
            '#\Ahttps://[^/@\s]+(?:/|\z)#i',
            message: 'Hotfix package URL must be a valid credential-free https:// link.'
        )]
        public string $url = '',
        #[Trim]
        #[Callback([TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public ?string $targetTier = null,
        #[Trim]
        #[Regex(
            '/\A[a-fA-F\d]{64}\z/',
            skipOnEmpty: true,
            message: 'Expected SHA-256 checksum must be a 64-character hexadecimal string.'
        )]
        public ?string $expectedSha256 = null,
    ) {
    }
}
