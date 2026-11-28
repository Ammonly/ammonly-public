<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Interface for Theme UI Components and Layout Blocks.
 *
 * Any block class assigned to a layout position must implement this interface.
 *
 * @package App\Core\Layout\Domain\Contract
 */
interface BlockInterface
{
    /**
     * Renders the block content and returns generated HTML.
     *
     * @param array<string, mixed> $options Optional block configuration options.
     * @return string Rendered block HTML string.
     */
    public function render(array $options = []): string;
}
