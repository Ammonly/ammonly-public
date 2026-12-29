<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\ModuleBuilder\Domain\Repository\PhysicalTableRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * SQL implementation of PhysicalTableRepositoryInterface using SqlTableSchemaHelper for column introspection.
 */
final readonly class SqlPhysicalTableRepository implements PhysicalTableRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
        private ?MultiDbRouter $router = null,
    ) {
    }

    public function isSqliteDriver(string $tableName): bool
    {
        $pdo = $this->resolveDdlConnectionForTable($tableName);

        return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public function quoteStringLiteral(string $tableName, string $value): string
    {
        $pdo = $this->resolveDdlConnectionForTable($tableName);
        $quoted = $pdo->quote($value);

        return $quoted !== false ? $quoted : ("'" . str_replace("'", "''", $value) . "'");
    }

    public function executeDdl(string $tableName, string $ddl): void
    {
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);
    }

    public function dropTableAndCompanions(string $tableName, array $companions): void
    {
        $pdo = $this->resolveDdlConnectionForTable($tableName);
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            foreach ($companions as $comp) {
                $pdo->exec(sprintf('DROP TABLE IF EXISTS "%s"', $comp));
            }
            $pdo->exec(sprintf('DROP TABLE IF EXISTS "%s"', $tableName));
            SqlTableSchemaHelper::resetCache();

            return;
        }

        $dropTargets = array_map(
            static fn(string $t): string => SqlIdentifierValidator::quote($t),
            [...$companions, $tableName]
        );
        $pdo->exec('DROP TABLE IF EXISTS ' . implode(', ', $dropTargets));
        SqlTableSchemaHelper::resetCache();
    }

    public function getExistingColumnNames(string $tableName): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }
        $pdo = $this->resolveDdlConnectionForTable($tableName);
        SqlTableSchemaHelper::resetMemoryState();
        $columns = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);

        return array_map(static fn(string $col): string => strtolower($col), array_keys($columns));
    }

    private function resolveConnectionForTable(string $tableName): PDO
    {
        $tblPrefix = TierRegistry::extractTablePrefix(strtolower($tableName));
        if ($this->router !== null && $tblPrefix !== null) {
            $tier = AppTier::tryFromPrefix($tblPrefix);
            if ($tier !== null) {
                return $this->router->getConnectionForTier($tier);
            }
        }

        return $this->pdo;
    }

    private function resolveDdlConnectionForTable(string $tableName): PDO
    {
        $base = $this->resolveConnectionForTable($tableName);

        return FallbackPdoResolver::resolveSchemaAdminConnection($base) ?? $base;
    }
}
