<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use PDO;

/**
 * Contract for pluggable domain post-persist action handlers executed when no `#65 Workflow` overrides them.
 */
interface PostPersistActionHandlerInterface
{
    public function supportsAction(string $actionType): bool;

    /**
     * @param array{data: array<string, mixed>, snapshot: ?array<string, mixed>, actor_user_id: ?int} $eventPayload
     */
    public function handle(
        string $actionType,
        PDO $pdo,
        string $tablePrefix,
        ModuleMetadata $module,
        int $recordId,
        array $eventPayload,
    ): void;
}
