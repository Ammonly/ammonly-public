<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailCalendarInviteRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of WebmailCalendarInviteRepositoryInterface
 * scoped strictly to the active tier prefix without cross-tier table probing.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Repository
 */
final readonly class SqlWebmailCalendarInviteRepository implements WebmailCalendarInviteRepositoryInterface
{
    private AppTier $activeTier;
    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private PDO $pdo,
        ?AppTier $activeTier = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolveTier();
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * {@inheritdoc}
     */
    public function lookupCalendarEvent(int $recordId, ?PermissionContext $context = null): ?array
    {
        if (
            $recordId <= 0
            || $this->permissionGuard === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canView($context, 'calendar', 'calendar')
        ) {
            return null;
        }

        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->activeTier->moduleTable('calendar'));
        $result = null;

        try {
            $sql = "SELECT `id`, `c_uid`, `sequence`, `subject`, `start_date`, `end_date`, `is_all_day`, "
                . "`location`, `meeting_url`, `status`, `description`, `owner`, `created_by`, "
                . "`attendees`, `special_access` "
                . "FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && $this->isEventRowReadable($row, $context)) {
                $result = $row;
            }
        } catch (Exception $e) {
            error_log('[SqlWebmailCalendarInviteRepository] lookupCalendarEvent notice: ' . $e->getMessage());
        }

        return $result;
    }

    /** @param array<string, mixed> $row */
    private function isEventRowReadable(array $row, ?PermissionContext $context): bool
    {
        if (
            $this->permissionGuard === null
            || $context === null
            || !$context->isAuthenticated()
            || (isset($row['special_access']) && (int) $row['special_access'] !== 1)
        ) {
            return false;
        }

        return $this->permissionGuard->canRecord($context, $row + ['module_name' => 'calendar'], 'read');
    }

    /**
     * {@inheritdoc}
     */
    public function resolveEventOrganizer(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $userTable = $this->activeTier->usersTable();

        try {
            $sql = "SELECT `first_name`, `last_name`, `email` FROM `{$userTable}` WHERE `id` = :id LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));

                return [
                    'name'  => $name !== '' ? $name : (string) ($row['email'] ?? 'Organizer'),
                    'email' => (string) ($row['email'] ?? ''),
                ];
            }
        } catch (Exception $e) {
            error_log('[SqlWebmailCalendarInviteRepository] resolveEventOrganizer notice: ' . $e->getMessage());
        }

        return null;
    }
}
