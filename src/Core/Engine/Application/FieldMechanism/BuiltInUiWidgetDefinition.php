<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\FieldUiWidgetDefinitionInterface;

/**
 * Immutable Axis-2 visual UI/UX widget definition bound to compatible `UITypes`.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class BuiltInUiWidgetDefinition implements FieldUiWidgetDefinitionInterface
{
    /**
     * @param list<string> $compatibleUiTypes
     */
    public function __construct(
        private string $name,
        private string $label,
        private array $compatibleUiTypes,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }

    /** @return list<string> */
    public function compatibleUiTypes(): array
    {
        return $this->compatibleUiTypes;
    }
}
