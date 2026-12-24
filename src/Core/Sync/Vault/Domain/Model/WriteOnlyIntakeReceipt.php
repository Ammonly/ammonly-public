<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable internal receipt returned by `WriteOnlyIntakeRepositoryInterface::insertIntakeRecord()`.
 *
 * `toPublicAcknowledgement()` deliberately omits `recordId`, `eventUuid`, and all submitted PII
 * so public/guest HTTP endpoints on `On-Demand` tiers return constant anti-enumeration confirmations.
 *
 * @package App\Core\Sync\Vault\Domain\Model
 */
final readonly class WriteOnlyIntakeReceipt
{
    public function __construct(
        public int $recordId,
        public string $eventUuid,
        public string $moduleName,
    ) {
    }

    /**
     * @return array{accepted: true, status: string}
     */
    public static function publicAcknowledgement(): array
    {
        return [
            'accepted' => true,
            'status'   => 'accepted',
        ];
    }

    /**
     * @return array{accepted: true, status: string}
     */
    public function toPublicAcknowledgement(): array
    {
        return self::publicAcknowledgement();
    }
}
