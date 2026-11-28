<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\DataExchange\Infrastructure\Repository\SqlImportJobRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * Application factory resolving ImportJobRepositoryInterface instances outside Presentation controllers.
 */
final readonly class ImportJobRepositoryFactory
{
    public static function resolve(
        object $repositoryOrConnection,
        ?string $tablePrefix = null
    ): ImportJobRepositoryInterface {
        if ($repositoryOrConnection instanceof ImportJobRepositoryInterface) {
            return $repositoryOrConnection;
        }
        if ($repositoryOrConnection instanceof PDO) {
            $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
            return new SqlImportJobRepository($repositoryOrConnection, $prefix);
        }

        throw new InvalidArgumentException('Expected ImportJobRepositoryInterface or PDO connection.');
    }
}
