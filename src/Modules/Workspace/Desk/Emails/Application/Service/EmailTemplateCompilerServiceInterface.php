<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for Compiling Modular Email Blocks into Client-Safe Responsive HTML.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
interface EmailTemplateCompilerServiceInterface
{
    /**
     * Compiles raw blocks data into email-safe responsive HTML markup.
     *
     * @param array<string, mixed>|string $blocksData Serialized block JSON or array.
     * @param string|null                 $cssStyles  Optional custom CSS stylesheet.
     * @return string Standalone responsive HTML document with inlined CSS.
     */
    public function compileBlocks(array|string $blocksData, ?string $cssStyles = null): string;

    /**
     * Returns all available email block definitions from domain registry.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAvailableBlocks(): array;
}

