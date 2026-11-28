<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated request DTO for `POST /api/v1/ai/proposals/{token}/confirm`.
 *
 * @package App\Core\Assistant\Application\DTO
 */
final readonly class AiProposalDecisionDto
{
    /**
     * @param array<int, mixed> $selectedFollowUps
     */
    public function __construct(
        public array $selectedFollowUps = [],
        public bool $secondStepConfirmed = false,
    ) {
    }

    /**
     * @return list<string>
     */
    public function normalizedFollowUps(): array
    {
        $codes = [];
        foreach ($this->selectedFollowUps as $item) {
            if (is_string($item) && preg_match('/^[a-z0-9_]{2,64}$/', $item) === 1) {
                $codes[] = $item;
            }
        }

        return array_values(array_unique($codes));
    }
}
