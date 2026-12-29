<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavCalendarSyncService;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavContactSyncService;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Client\CurlDavClient;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\ICalendarConverter;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\VCardConverter;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Exception;

/**
 * Abstract Base Class for DAV Scheduled Tasks.
 *
 * Provides shared dependency resolution, PDO connection handling,
 * and service initialization for CalDAV and CardDAV synchronization tasks.
 *
 * @package App\Modules\Workspace\Desk\Dav\Application\Task
 */
abstract readonly class AbstractDavTask implements CronTaskInterface
{
    protected string $tablePrefix;

    /**
     * AbstractDavTask constructor.
     *
     * @param PDO|null $pdo Optional PDO database connection.
     * @param DavCalendarSyncService|null $calendarSync Calendar sync service.
     * @param DavContactSyncService|null $contactSync Contact sync service.
     * @param DavAccountResolver|null $accountResolver Account resolver service.
     * @param string|null $tablePrefix Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        protected ?PDO $pdo = null,
        protected ?DavCalendarSyncService $calendarSync = null,
        protected ?DavContactSyncService $contactSync = null,
        protected ?DavAccountResolver $accountResolver = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves PDO connection instance.
     *
     * @return PDO Active PDO connection.
     */
    protected function resolvePdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        try {
            $config = InstallerConfigLoader::load();
            $dbParams = $config['db'] ?? [];
            $router = new MultiDbRouter(['default' => $dbParams]);

            return $router->getConnection('default');
        } catch (Exception $e) {
            error_log('[AbstractDavTask] Database connection failed: ' . $e->getMessage());
            throw new \UnexpectedValueException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Resolves initialized DavCalendarSyncService instance.
     *
     * @param PDO $pdo Active PDO connection.
     * @return DavCalendarSyncService
     */
    protected function resolveCalendarSync(PDO $pdo): DavCalendarSyncService
    {
        return $this->calendarSync ?? new DavCalendarSyncService(
            $pdo,
            new CurlDavClient(),
            new ICalendarConverter(),
            $this->tablePrefix
        );
    }

    /**
     * Resolves initialized DavContactSyncService instance.
     *
     * @param PDO $pdo Active PDO connection.
     * @return DavContactSyncService
     */
    protected function resolveContactSync(PDO $pdo): DavContactSyncService
    {
        return $this->contactSync ?? new DavContactSyncService(
            $pdo,
            new CurlDavClient(),
            new VCardConverter(),
            $this->tablePrefix
        );
    }

    /**
     * Resolves initialized DavAccountResolver instance.
     *
     * @param PDO $pdo Active PDO connection.
     * @return DavAccountResolver
     */
    protected function resolveAccountResolver(PDO $pdo): DavAccountResolver
    {
        return $this->accountResolver ?? new DavAccountResolver($pdo, $this->tablePrefix);
    }
}
