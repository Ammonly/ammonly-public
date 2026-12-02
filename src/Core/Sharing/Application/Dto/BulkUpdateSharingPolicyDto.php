<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for bulk-toggling an ownership column across modules in `/system/sharing`.
 *
 * @package App\Core\Sharing\Application\Dto
 */
final class BulkUpdateSharingPolicyDto
{
    #[Required]
    #[Callback([UpdateSharingPolicyDto::class, 'validateTier'])]
    public string $tier = 'panel';

    #[Required]
    #[In(['owner', 'co_owners', 'shared_with'])]
    public string $field = 'owner';

    public bool|int|string $enabled = true;

    /** @var list<string> */
    public array $modules = [];

    public function isEnabled(): bool
    {
        return $this->enabled === true || $this->enabled === 1 || $this->enabled === '1' || $this->enabled === 'true';
    }
}
