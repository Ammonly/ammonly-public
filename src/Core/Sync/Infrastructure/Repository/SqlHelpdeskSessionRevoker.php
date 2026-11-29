<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Sync\Domain\Service\HelpdeskSessionRevokerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-isolated SQL session revoker restricted strictly to Tier 2 Helpdesk (`h_mod_user_sessions`).
 *
 * Never touches Panel (`p_`), CRM (`c_`), or Shop (`s_`) session tables.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlHelpdeskSessionRevoker implements HelpdeskSessionRevokerInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function revokeHelpdeskUserSessions(int $helpdeskUserId): int
    {
        if ($helpdeskUserId <= 0) {
            return 0;
        }

        $table = AppTier::from('helpdesk')->sessionsTable();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return 0;
        }

        return SessionLifecycleArchiver::archiveUserSessions(
            $this->pdo,
            $table,
            $helpdeskUserId,
            'admin_revoked'
        );
    }
}
