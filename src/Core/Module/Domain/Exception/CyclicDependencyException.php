<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Exception thrown when a circular dependency is detected among modules.
 */
final class CyclicDependencyException extends ModuleDependencyException
{
    /**
     * @param list<string> $cyclePath Ordered list of module names forming the cycle.
     */
    public function __construct(
        private readonly array $cyclePath,
        string $message = ''
    ) {
        $msg = $message !== ''
            ? $message
            : sprintf('Cyclic dependency detected in module DAG: %s', implode(' -> ', $this->cyclePath));
        parent::__construct($msg);
    }

    /**
     * @return list<string>
     */
    public function getCyclePath(): array
    {
        return $this->cyclePath;
    }
}
