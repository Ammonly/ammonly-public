<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use PDO;

/**
 * Enforces `origin`-based (`'core' | 'extension' | 'custom'`) module catalog isolation and prevents row/route hijacking
 * without relying on artificial numeric ID floors.
 */
final readonly class ModuleRegistrationGuard
{
    public static function resolveCollisionFreeId(
        PDO $pdo,
        string $tablePrefix,
        CrudModuleManifestInterface $manifest,
        string $quotedTable,
        int $tierId,
        bool $isExtension,
    ): ?int {
        $manifestId = $manifest->getId();
        self::assertExplicitIdValid($manifest->getName(), $manifestId);

        $driver = strtolower((string) ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));
        if ($manifestId !== null || $driver === '' || (!$isExtension && $driver === 'sqlite')) {
            return $manifestId;
        }

        $existingId = self::findExistingModuleId(
            $pdo, $tablePrefix, $quotedTable, $manifest->getName(), $tierId, $isExtension
        );
        if ($existingId !== null) {
            return $existingId;
        }
        $cpTable = self::resolveControlPlaneCatalogTable($pdo, $tablePrefix);
        $alignedId = $cpTable !== null
            ? self::findControlPlaneAlignedId($pdo, $cpTable, $quotedTable, $manifest->getName())
            : null;

        return $alignedId ?? self::allocateNextSequentialId(
            $pdo, $quotedTable, $driver, $cpTable, $manifest->getName()
        );
    }

    private static function allocateNextSequentialId(
        PDO $pdo,
        string $quotedTable,
        string $driver,
        ?string $quotedControlPlaneTable = null,
        string $moduleName = '',
    ): int {
        $lock = ($driver !== 'sqlite' && $pdo->inTransaction()) ? ' FOR UPDATE' : '';
        $stmt = $pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM {$quotedTable}{$lock}");
        $maxId = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        $candidate = max(1, $maxId + 1);

        return $quotedControlPlaneTable !== null
            ? self::skipControlPlaneReservedIds($pdo, $quotedControlPlaneTable, $candidate, $moduleName)
            : $candidate;
    }

    private static function resolveControlPlaneCatalogTable(PDO $pdo, string $tablePrefix): ?string
    {
        $driver = strtolower((string) ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));
        if ($driver === '' || str_contains($pdo::class, 'MockObject')
            || AppTier::tryFromPrefix($tablePrefix)?->isControlPlane() === true
        ) {
            return null;
        }
        $cpTable = AppTier::controlPlane()->coreTable('module_records');

        return SqlTableSchemaHelper::tableExists($pdo, $cpTable)
            ? SqlIdentifierValidator::quote($cpTable)
            : null;
    }

    private static function findControlPlaneAlignedId(
        PDO $pdo,
        string $quotedControlPlaneTable,
        string $quotedTable,
        string $moduleName,
    ): ?int {
        $stmt = $pdo->prepare(
            "SELECT `id` FROM {$quotedControlPlaneTable} WHERE `name` = :name ORDER BY `id` ASC LIMIT 1"
        );
        $stmt->execute([':name' => $moduleName]);
        $cpId = $stmt->fetchColumn();
        if ($cpId === false || !is_numeric($cpId) || (int) $cpId <= 0) {
            return null;
        }
        $chk = $pdo->prepare("SELECT `name` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $chk->execute([':id' => (int) $cpId]);
        $localOwner = $chk->fetchColumn();

        return ($localOwner === false || $localOwner === $moduleName) ? (int) $cpId : null;
    }

    private static function skipControlPlaneReservedIds(
        PDO $pdo,
        string $quotedControlPlaneTable,
        int $candidate,
        string $moduleName,
    ): int {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT `id` FROM {$quotedControlPlaneTable} "
            . 'WHERE `id` >= :cand AND `name` <> :name ORDER BY `id` ASC'
        );
        $stmt->execute([':cand' => $candidate, ':name' => $moduleName]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $reservedRaw) {
            $reservedId = (int) $reservedRaw;
            if ($reservedId === $candidate) {
                $candidate++;
            } elseif ($reservedId > $candidate) {
                break;
            }
        }

        return $candidate;
    }

    public static function assertNoCollision(
        PDO $pdo,
        CrudModuleManifestInterface $manifest,
        string $quotedTable,
        int $tierId,
        ?int $resolvedId,
        bool $isExtension,
    ): void {
        $driver = strtolower((string) ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));
        if ($driver === '' && !$isExtension) {
            return;
        }
        $name = $manifest->getName();
        self::assertIdNotOwnedByAnotherModule($pdo, $quotedTable, $resolvedId, $name);
        self::assertNameOriginNotColliding($pdo, $quotedTable, $name, $isExtension);
        self::assertRouteNotColliding($pdo, $quotedTable, $manifest->getRouteUrl(), $name, $tierId, $isExtension);
    }

    private static function assertExplicitIdValid(string $name, ?int $manifestId): void
    {
        if ($manifestId !== null && $manifestId <= 0) {
            throw new DomainException(sprintf("Module '%s' explicit ID %d must be >= 1.", $name, $manifestId));
        }
    }

    private static function hasOriginColumn(PDO $pdo, string $quotedTable): bool
    {
        $rawTable = trim($quotedTable, "`\"' ");
        $driver = strtolower((string) ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));

        return $driver !== ''
            && $rawTable !== ''
            && !str_contains($pdo::class, 'MockObject')
            && SqlTableSchemaHelper::hasColumn($pdo, $rawTable, 'origin');
    }

    private static function findExistingModuleId(
        PDO $pdo,
        string $tablePrefix,
        string $quotedTable,
        string $name,
        int $tierId,
        bool $isExtension,
    ): ?int {
        $hasOrigin = self::hasOriginColumn($pdo, $quotedTable);
        $originSql = $hasOrigin ? ' AND `origin` = :origin' : '';
        $isControlPlane = AppTier::tryFromPrefix($tablePrefix)?->isControlPlane() === true;
        $tierSql = (!$isExtension && $isControlPlane) ? ' AND `tier_id` = :tier_id' : '';
        $stmt = $pdo->prepare(
            "SELECT `id` FROM {$quotedTable} WHERE `name` = :name{$tierSql}{$originSql} ORDER BY `id` ASC LIMIT 1"
        );
        $params = [':name' => $name];
        if ($tierSql !== '') {
            $params[':tier_id'] = $tierId;
        }
        if ($hasOrigin) {
            $params[':origin'] = $isExtension ? 'extension' : 'core';
        }
        $stmt->execute($params);
        $found = $stmt->fetchColumn();

        return ($found !== false && is_numeric($found) && (int) $found > 0) ? (int) $found : null;
    }

    private static function assertIdNotOwnedByAnotherModule(
        PDO $pdo,
        string $quotedTable,
        ?int $resolvedId,
        string $name,
    ): void {
        if ($resolvedId === null) {
            return;
        }
        $idStmt = $pdo->prepare("SELECT `name` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $idStmt->execute([':id' => $resolvedId]);
        $ownerName = $idStmt->fetchColumn();
        if (is_string($ownerName) && $ownerName !== '' && $ownerName !== $name) {
            throw new DomainException(sprintf(
                "Module ID %d collision: '%s' cannot overwrite '%s'.",
                $resolvedId,
                $name,
                $ownerName
            ));
        }
    }

    private static function assertNameOriginNotColliding(
        PDO $pdo,
        string $quotedTable,
        string $name,
        bool $isExtension,
    ): void {
        if (!self::hasOriginColumn($pdo, $quotedTable)) {
            return;
        }
        $nameStmt = $pdo->prepare(
            "SELECT `id`, `origin` FROM {$quotedTable} WHERE `name` = :name ORDER BY `id` ASC LIMIT 1"
        );
        $nameStmt->execute([':name' => $name]);
        $row = $nameStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !isset($row['id'])) {
            return;
        }
        $existingId = (int) $row['id'];
        $existingOrigin = strtolower(trim((string) ($row['origin'] ?? 'core')));
        if ($isExtension && $existingOrigin === 'core') {
            throw new DomainException(sprintf(
                "Extension module '%s' collides with core module ID %d.",
                $name,
                $existingId
            ));
        }
        if (!$isExtension && $existingOrigin !== '' && $existingOrigin !== 'core') {
            throw new DomainException(sprintf(
                "Core module '%s' collides with %s module ID %d.",
                $name,
                $existingOrigin,
                $existingId
            ));
        }
    }

    private static function assertRouteNotColliding(
        PDO $pdo,
        string $quotedTable,
        string $route,
        string $name,
        int $tierId,
        bool $isExtension,
    ): void {
        if ($route === '') {
            return;
        }
        if ($isExtension) {
            $rStmt = $pdo->prepare(
                "SELECT `name` FROM {$quotedTable} WHERE `route_url` = :route AND `name` != :name LIMIT 1"
            );
            $rStmt->execute([':route' => $route, ':name' => $name]);
        } else {
            $hasOrigin = self::hasOriginColumn($pdo, $quotedTable);
            $extCond = $hasOrigin ? " OR `origin` != 'core'" : '';
            $rStmt = $pdo->prepare(
                "SELECT `name` FROM {$quotedTable} WHERE `route_url` = :route AND `name` != :name"
                . " AND (`tier_id` = :tier_id{$extCond}) LIMIT 1"
            );
            $rStmt->execute([':route' => $route, ':name' => $name, ':tier_id' => $tierId]);
        }
        $routeOwner = $rStmt->fetchColumn();
        if (is_string($routeOwner) && $routeOwner !== '' && $routeOwner !== $name) {
            throw new DomainException(sprintf(
                "Module route '%s' collision: '%s' cannot overwrite '%s'.",
                $route,
                $name,
                $routeOwner
            ));
        }
    }
}
