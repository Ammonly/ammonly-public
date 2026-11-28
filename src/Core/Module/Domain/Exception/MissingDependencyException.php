<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Exception thrown when a module requires a dependency that is not available or not installed.
 */
final class MissingDependencyException extends ModuleDependencyException
{
    public function __construct(
        private readonly string $moduleName,
        private readonly string $missingDependency,
        string $message = ''
    ) {
        $msg = $message !== ''
            ? $message
            : sprintf(
                "Module '%s' requires missing or uninstalled dependency '%s'.",
                $this->moduleName,
                $this->missingDependency
            );
        parent::__construct($msg);
    }

    public function getModuleName(): string
    {
        return $this->moduleName;
    }

    public function getMissingDependency(): string
    {
        return $this->missingDependency;
    }
}
