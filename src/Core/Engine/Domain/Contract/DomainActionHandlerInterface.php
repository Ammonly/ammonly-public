<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for metadata-driven single-record and bulk actions registered in `core_action_records`.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface DomainActionHandlerInterface
{
    /**
     * Checks whether this handler executes the given module + action combination.
     */
    public function supports(string $moduleName, string $actionName, string $targetType = 'single'): bool;

    /**
     * Executes the authorized domain action and returns a structured result dictionary.
     *
     * @param list<int>            $recordIds
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function execute(
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $payload,
        PermissionContext $context,
    ): array;
}
