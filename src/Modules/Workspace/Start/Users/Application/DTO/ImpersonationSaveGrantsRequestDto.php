<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for saving user impersonation grants.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class ImpersonationSaveGrantsRequestDto
{
    /**
     * @param list<int|string> $targetUserIds
     */
    public function __construct(
        #[MapField('user_id', 'userId')]
        #[Integer(
            min: 1,
            max: 2147483647,
            lessThanMinMessage: 'Valid operator user ID is required.'
        )]
        public int $userId = 0,
        #[MapField('target_user_ids', 'targetUserIds')]
        #[Count(max: 500)]
        #[Each([new Integer(min: 1, max: 2147483647)])]
        public array $targetUserIds = [],
        #[Length(max: 32)]
        #[Callback(callback: [TierInputValidator::class, 'validateImpersonationContext'])]
        public string $tier = '',
        #[Length(max: 32)]
        #[Callback(callback: [TierInputValidator::class, 'validateImpersonationContext'])]
        public string $context = '',
    ) {
    }

    /**
     * Returns normalized positive integer target user IDs.
     *
     * @return list<int>
     */
    public function getTargetIds(): array
    {
        return array_values(array_map('intval', $this->targetUserIds));
    }
}
