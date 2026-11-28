<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/integrations/{id}/ai-user`.
 *
 * @package App\Core\Assistant\Application\DTO
 */
final readonly class AiUserProvisionDto
{
    public function __construct(
        #[Required]
        #[Length(min: 2, max: 44)]
        public string $username = '',
        #[Length(max: 100, skipOnEmpty: true)]
        public string $firstName = 'AI',
        #[Length(max: 100, skipOnEmpty: true)]
        public string $lastName = 'Copilot',
        #[Required]
        #[Number(min: 1)]
        public int $profileId = 1,
        public ?int $accessId = 1,
        public ?int $structureId = null,
        public ?int $companyId = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public string $visibilityScope = 'follow_acl',
        public bool $enableChatOnProfile = true,
    ) {
    }
}
