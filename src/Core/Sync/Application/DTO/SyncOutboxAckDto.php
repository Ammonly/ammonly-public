<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;

/**
 * Validated request payload for `POST /api/v1/system/sync/ack`.
 *
 * @package App\Core\Sync\Application\DTO
 */
final readonly class SyncOutboxAckDto
{
    /**
     * @param array<int, mixed>        $ackedUuids
     * @param array<int|string, mixed> $failed
     */
    public function __construct(
        #[Count(max: 200, greaterThanMaxMessage: 'acked_uuids exceeds maximum batch size.')]
        public array $ackedUuids = [],
        #[Count(max: 200, greaterThanMaxMessage: 'failed map exceeds maximum batch size.')]
        public array $failed = [],
    ) {
    }

    /** @return list<string>|null Returns null when any non-empty item is not a valid UUID. */
    public function validatedAckedUuids(): ?array
    {
        $valid = [];
        foreach ($this->ackedUuids as $item) {
            if (!is_string($item) || !SyncHubPayloadDto::isValidUuid($item)) {
                return null;
            }
            $valid[] = trim($item);
        }

        return $valid;
    }

    /** @return array<string, string>|null Returns null when any key is not a valid UUID or value is not scalar. */
    public function validatedFailedMap(): ?array
    {
        $valid = [];
        foreach ($this->failed as $uuid => $err) {
            if (!is_string($uuid) || !SyncHubPayloadDto::isValidUuid($uuid) || !is_scalar($err)) {
                return null;
            }
            $valid[trim($uuid)] = (string) $err;
        }

        return $valid;
    }
}
