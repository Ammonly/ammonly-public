<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for updating a single module sharing field toggle in `/system/sharing`.
 *
 * @package App\Core\Sharing\Application\Dto
 */
final class UpdateSharingPolicyDto
{
    #[Required]
    #[Callback([self::class, 'validateTier'])]
    public string $tier = 'panel';

    public static function validateTier(mixed $value): Result
    {
        $result = new Result();
        $ids = [1, ...array_values(TierRegistry::workloadPrefixIdMap())];
        $allowed = [...TierRegistry::names(), ...array_map('strval', $ids)];
        if (!is_string($value) || !in_array(trim($value), $allowed, true)) {
            $result->addError('Invalid target tier.');
        }

        return $result;
    }

    #[Required]
    #[Regex('/^[a-z0-9_]{1,64}$/')]
    public string $module_name = '';

    #[Required]
    #[In(['owner', 'co_owners', 'shared_with'])]
    public string $field = 'owner';

    public bool|int|string $enabled = true;

    public int $module_id = 0;

    public function isEnabled(): bool
    {
        return $this->enabled === true || $this->enabled === 1 || $this->enabled === '1' || $this->enabled === 'true';
    }
}
