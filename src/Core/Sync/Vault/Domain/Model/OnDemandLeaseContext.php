<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable security context authorizing a time-bounded read lease on an `On-Demand` tier.
 *
 * Supports both authenticated tier user sessions (`OnDemandPrincipalType::AuthenticatedSession`)
 * and statelessly signed / password-unlocked share grants (`OnDemandPrincipalType::DedicatedLink`).
 *
 * @package App\Core\Sync\Vault\Domain\Model
 */
final readonly class OnDemandLeaseContext
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    /**
     * @param list<string> $allowedActions
     */
    public function __construct(
        public AppTier $tier,
        public OnDemandPrincipalType $principalType,
        public string $leaseUuid,
        public string $status,
        public string $expiresAt,
        public ?int $actorId = null,
        public ?string $actorEmail = null,
        public ?string $sessionIdHash = null,
        public ?int $authLogId = null,
        public ?string $grantSelector = null,
        public ?string $grantKind = null,
        public array $allowedActions = ['view'],
        public ?string $denialReason = null,
    ) {
    }

    public function isExpired(?string $nowMicro = null): bool
    {
        $reference = $nowMicro ?? gmdate(self::TS_MICRO);

        return $this->expiresAt <= $reference || in_array($this->status, ['expired', 'evicted'], true);
    }

    public function isReady(?string $nowMicro = null): bool
    {
        return $this->status === 'ready' && !$this->isExpired($nowMicro);
    }

    public function isPending(?string $nowMicro = null): bool
    {
        return $this->status === 'pending' && !$this->isExpired($nowMicro);
    }

    public function isDenied(): bool
    {
        return $this->status === 'denied';
    }

    public function allowsAction(string $action): bool
    {
        $normalized = strtolower(trim($action));

        return $normalized !== ''
            && (in_array('*', $this->allowedActions, true) || in_array($normalized, $this->allowedActions, true));
    }
}
