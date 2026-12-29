<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailCredentialAadBinderService;
use PDO;

/**
 * Binds mail credential AES-256-GCM AAD envelopes on CRUD save via `RecordLifecycleHookInterface`.
 */
final readonly class MailCredentialAadLifecycleHook implements RecordLifecycleHookInterface
{
    public function __construct(private ?PDO $pdo)
    {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return ($phase === 'after_create' || $phase === 'after_update')
            && in_array($moduleName, ['mail_servers', 'mail_smtp', 'user_mailboxes'], true);
    }

    /** @return array<string, mixed> */
    public function handle(RecordLifecycleHookContext $hookContext): array
    {
        MailCredentialAadBinderService::rebindCrudRecordIfNeeded(
            $this->pdo,
            $hookContext->module->tableName,
            $hookContext->recordId,
            $hookContext->payload
        );

        return $hookContext->payload;
    }
}
