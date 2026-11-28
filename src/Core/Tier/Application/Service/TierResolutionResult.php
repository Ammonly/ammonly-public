<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Value Object representing the outcome of tier resolution for an incoming request.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class TierResolutionResult
{
    /**
     * TierResolutionResult constructor.
     */
    public function __construct(
        public bool $success,
        public ?AppTier $tier = null,
        public string $normalizedPath = '',
        public ?string $status = null,
        public ?string $reason = null
    ) {
    }

    public static function ok(AppTier $tier, string $normalizedPath): self
    {
        return new self(
            success: true,
            tier: $tier,
            normalizedPath: $normalizedPath,
            status: 'OK'
        );
    }

    public static function error(string $status, string $reason): self
    {
        return new self(
            success: false,
            status: $status,
            reason: $reason
        );
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function isError(): bool
    {
        return !$this->success;
    }
}
