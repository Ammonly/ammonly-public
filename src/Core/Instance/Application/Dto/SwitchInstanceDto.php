<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for switching the active remote instance context.
 *
 * Accepts `instance_id = 0` to switch back to the local Panel admin console or a positive integer
 * identifying an active remote SaaS instance. Rejects non-integer, negative, boolean, float, and array payloads.
 *
 * @package App\Core\Instance\Application\Dto
 */
final readonly class SwitchInstanceDto
{
    /**
     * @param int|float|bool|string|array<mixed>|null $instanceId Target instance ID (0 = local Panel).
     */
    public function __construct(
        #[Required(message: 'instance_id is required.')]
        #[Integer(
            min: 0,
            max: 2147483647,
            notNumberMessage: 'instance_id must be a non-negative integer.',
            lessThanMinMessage: 'instance_id must be greater than or equal to 0.',
        )]
        public int|float|bool|string|array|null $instanceId = null,
    ) {
    }

    /**
     * Returns the validated non-negative integer instance ID.
     */
    public function resolvedInstanceId(): int
    {
        return (is_int($this->instanceId) || is_string($this->instanceId))
            ? (int) $this->instanceId
            : 0;
    }
}
