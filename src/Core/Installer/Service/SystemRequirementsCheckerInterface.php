<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for checking system and host environment requirements prior to installation.
 *
 * @package App\Core\Installer\Service
 */
interface SystemRequirementsCheckerInterface
{
    /**
     * Evaluates environment requirements.
     *
     * @return array{
     *     passed: bool,
     *     php_version: string,
     *     extensions: list<string>,
     *     writable_dirs: list<string>,
     *     checks: array<string, array{status: bool, current: string, required: string}>
     * }
     */
    public function check(): array;
}
