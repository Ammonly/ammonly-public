<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Requirement Check Result DTO.
 *
 * Encapsulates the live runtime evaluation outcome for a SystemRequirement benchmark.
 *
 * @package App\Modules\Panel\Server\About\Domain\Model
 */
final readonly class RequirementCheckResult
{
    /**
     * RequirementCheckResult constructor.
     *
     * @param SystemRequirement $requirement   Associated benchmark requirement.
     * @param string            $actualValue   Live evaluated runtime value.
     * @param string            $status        Evaluation status: 'pass', 'warning', 'fail'.
     * @param string            $statusMessage Status summary message.
     */
    public function __construct(
        public SystemRequirement $requirement,
        public string            $actualValue,
        public string            $status,
        public string            $statusMessage = ''
    ) {
    }

    /**
     * Serializes result to array for JSON responses.
     *
     * @return array<string, mixed> Serialized array.
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->requirement->id,
            'category'          => $this->requirement->category,
            'key'               => $this->requirement->requirementKey,
            'label'             => $this->requirement->label,
            'recommended_value' => $this->requirement->recommendedValue,
            'minimum_value'     => $this->requirement->minimumValue,
            'severity'          => $this->requirement->severity,
            'description'       => $this->requirement->description,
            'impact_on_failure' => $this->requirement->impactOnFailure,
            'actual_value'      => $this->actualValue,
            'status'            => $this->status,
            'status_message'    => $this->statusMessage,
            'is_passed'         => $this->status === 'pass',
        ];
    }
}
