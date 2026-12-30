<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Uuid;

/**
 * Validated System-Plane request DTO for `POST /api/v1/system/vault/query` on a `Persistent` tier.
 *
 * Scopes data extraction strictly to a single authenticated customer principal (`actorEmail`)
 * requested by the Control Plane (`panel`) on behalf of an active `On-Demand` hydration lease.
 *
 * @package App\Core\Sync\Vault\Application\DTO
 */
final readonly class SystemVaultQueryDto
{
    /**
     * @param list<string> $modules
     */
    public function __construct(
        #[Required(message: 'lease_uuid is required.')]
        #[Uuid(message: 'lease_uuid must be a valid RFC 4122 UUID.')]
        public string $leaseUuid = '',
        #[Required(message: 'actor_email is required.')]
        #[Length(min: 3, max: 191)]
        #[Email(message: 'actor_email must be a valid email address.')]
        public string $actorEmail = '',
        #[Integer(min: 1, lessThanMinMessage: 'source_actor_id must be a positive integer.')]
        public int $sourceActorId = 1,
        #[Integer(min: 1, max: 50, greaterThanMaxMessage: 'per_module_limit cannot exceed 50.')]
        public int $perModuleLimit = 25,
        #[Count(max: 20, greaterThanMaxMessage: 'modules list cannot exceed 20 entries.')]
        public array $modules = [],
        #[Integer(min: 0, max: 10000, greaterThanMaxMessage: 'offset cannot exceed 10000.')]
        public int $offset = 0,
    ) {
    }
}
