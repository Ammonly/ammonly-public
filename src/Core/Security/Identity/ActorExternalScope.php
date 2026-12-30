<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Identity;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable resolved external/self-service & B2B scope for an actor on any architectural tier (`t1_..tN_`).
 */
final readonly class ActorExternalScope
{
    /**
     * @param list<int> $verifiedCompanyIds
     */
    public function __construct(
        public int $userId,
        public AppTier $tier,
        public string $email = '',
        public bool $emailVerified = false,
        public array $verifiedCompanyIds = [],
        public ?int $primaryCompanyId = null,
        public bool $isB2bApprover = false,
        public bool $isInternalOperator = false,
    ) {
    }

    public static function guest(AppTier $tier): self
    {
        return new self(0, $tier);
    }

    public function isAuthenticated(): bool
    {
        return $this->userId > 0;
    }

    public function isVerifiedB2b(): bool
    {
        return $this->emailVerified && $this->verifiedCompanyIds !== [];
    }

    /**
     * Exports normalized visitor security flags consumed by `TierVisibilityAccessPolicy` and Twig templates.
     *
     * @return array<string, mixed>
     */
    public function toVisitorContextArray(): array
    {
        $verifiedB2b = $this->isVerifiedB2b();

        return [
            'is_authenticated'    => $this->isAuthenticated(),
            'user_id'             => $this->userId > 0 ? $this->userId : null,
            'email'               => $this->email,
            'email_verified'      => $this->emailVerified,
            'company_id'          => $this->primaryCompanyId,
            'company_ids'         => $this->verifiedCompanyIds,
            'is_verified_b2b'     => $verifiedB2b,
            'is_b2b'              => $verifiedB2b,
            'is_b2b_approver'     => $this->isB2bApprover,
            'actor_plane'         => $this->isInternalOperator ? 'operator' : 'customer',
        ];
    }
}
