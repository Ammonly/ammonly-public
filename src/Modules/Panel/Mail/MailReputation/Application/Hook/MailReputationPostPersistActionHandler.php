<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Contract\PostPersistActionHandlerInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Modules\Panel\Mail\MailReputation\Application\Service\MailReputationLifecycleHandler;
use PDO;

/**
 * Handles mail reputation post-persist synchronization outside Core Engine.
 */
final readonly class MailReputationPostPersistActionHandler implements PostPersistActionHandlerInterface
{
    public const string ACTION_TYPE = 'sync_mail_reputation_override';

    public function supportsAction(string $actionType): bool
    {
        return $actionType === self::ACTION_TYPE;
    }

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
    ): void {
        MailReputationLifecycleHandler::handlePostPersist(
            $pdo,
            $tablePrefix,
            $recordId,
            $eventPayload['data'],
            $eventPayload['snapshot'],
            $eventPayload['actor_user_id']
        );
    }
}
