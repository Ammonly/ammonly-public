<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for upserting synchronization actors.
 *
 * @package App\Core\Sync\Domain\DTO
 */
final readonly class SyncActorPayloadDto
{
    public function __construct(
        public string $tier,
        public string $entityType,
        public int $entityId,
        public string $fullName,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $email = null,
        public ?string $avatarUrl = null,
        public ?int $relatedContactId = null,
        public ?int $relatedCompanyId = null
    ) {
    }
}
