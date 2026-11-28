<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for layout blocks supporting configurable layout variants, caching, and display conditions.
 * Inspired by modern extension architecture patterns (Joomla 5+ Module Dispatcher & Layout System).
 *
 * @package App\Core\Layout\Domain\Contract
 */
interface ConfigurableBlockInterface extends BlockInterface
{
    /**
     * Returns list of supported layout variants (e.g. ['default', 'compact', 'card', 'metric']).
     *
     * @return list<string>
     */
    public function getLayoutVariants(): array;

    /**
     * Returns caching policy configuration.
     * Mode can be 'none', 'shared', 'role', or 'user'.
     *
     * @return array{mode: string, ttl: int, tags: list<string>}
     */
    public function getCachePolicy(): array;

    /**
     * Returns declarative display conditions for the block.
     * Supports required permissions, allowed/excluded modules, and roles.
     *
     * @return array{
     *     permissions?: list<string>,
     *     modules?: list<string>,
     *     excluded_modules?: list<string>,
     *     roles?: list<string>
     * }
     */
    public function getDisplayConditions(): array;

    /**
     * Returns default options and parameters for the block.
     *
     * @return array<string, mixed>
     */
    public function getDefaultOptions(): array;
}
