<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use PDO;

/**
 * Enforces core (`< 10,000`) vs extension (`>= 10,000`) module ID isolation and prevents row/route hijacking.
 */
final readonly class ModuleRegistrationGuard
{
    public const int EXTENSION_ID_FLOOR = 10_000;
    private const int CORE_DYNAMIC_ID_FLOOR = 2_109;

    public static function resolveCollisionFreeId(
        PDO $pdo,
        string $tablePrefix,
        CrudModuleManifestInterface $manifest,
        string $quotedTable,
        int $tierId,
        bool $isExtension,
    ): ?int {
        $manifestId = $manifest->getId();
        self::assertExplicitIdNamespace($manifest->getName(), $manifestId, $isExtension);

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

        return self::allocateNextNamespaceId(
            $pdo, $tablePrefix, $manifest->getName(), $quotedTable, $driver, $isExtension
        );
    }

    private static function allocateNextNamespaceId(
        PDO $pdo,
        string $tablePrefix,
        string $moduleName,
        string $quotedTable,
        string $driver,
        bool $isExtension,
    ): int {
        $lock = ($driver !== 'sqlite' && $pdo->inTransaction()) ? ' FOR UPDATE' : '';
        if ($isExtension) {
            $stmt = $pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM {$quotedTable}{$lock}");
            $maxId = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

            return max($maxId, self::EXTENSION_ID_FLOOR - 1) + 1;
        }

        $ceil = self::EXTENSION_ID_FLOOR;
        $stmt = $pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM {$quotedTable} WHERE `id` < {$ceil}{$lock}");
        $maxCoreId = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        $nextCoreId = max($maxCoreId, self::CORE_DYNAMIC_ID_FLOOR) + 1;
        if ($nextCoreId >= self::EXTENSION_ID_FLOOR) {
            throw new DomainException(sprintf(
                "Core module '%s' exhausted core ID range (< %d) in '%s'.",
                $moduleName,
                self::EXTENSION_ID_FLOOR,
                $tablePrefix
            ));
        }

        return $nextCoreId;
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
        self::assertNameNamespaceNotColliding($pdo, $quotedTable, $name, $isExtension);
        self::assertRouteNotColliding($pdo, $quotedTable, $manifest->getRouteUrl(), $name, $tierId, $isExtension);
    }

    private static function assertExplicitIdNamespace(string $name, ?int $manifestId, bool $isExtension): void
    {
        if ($manifestId === null) {
            return;
        }
        if ($isExtension && $manifestId < self::EXTENSION_ID_FLOOR) {
            throw new DomainException(sprintf(
                "Extension module '%s' ID %d must be >= %d.",
                $name,
                $manifestId,
                self::EXTENSION_ID_FLOOR
            ));
        }
        if (!$isExtension && $manifestId >= self::EXTENSION_ID_FLOOR) {
            throw new DomainException(sprintf(
                "Core module '%s' ID %d must be < %d.",
                $name,
                $manifestId,
                self::EXTENSION_ID_FLOOR
            ));
        }
    }

    private static function findExistingModuleId(
        PDO $pdo,
        string $tablePrefix,
        string $quotedTable,
        string $name,
        int $tierId,
        bool $isExtension,
    ): ?int {
        if ($isExtension) {
            $stmt = $pdo->prepare(
                "SELECT `id` FROM {$quotedTable} WHERE `name` = :name AND `id` >= :floor ORDER BY `id` ASC LIMIT 1"
            );
            $stmt->execute([':name' => $name, ':floor' => self::EXTENSION_ID_FLOOR]);
        } elseif ($tablePrefix === AppTier::panel()->prefix()) {
            $stmt = $pdo->prepare(
                "SELECT `id` FROM {$quotedTable} WHERE `name` = :name AND `tier_id` = :tier_id"
                . ' AND `id` < :floor ORDER BY `id` ASC LIMIT 1'
            );
            $stmt->execute([':name' => $name, ':tier_id' => $tierId, ':floor' => self::EXTENSION_ID_FLOOR]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT `id` FROM {$quotedTable} WHERE `name` = :name AND `id` < :floor ORDER BY `id` ASC LIMIT 1"
            );
            $stmt->execute([':name' => $name, ':floor' => self::EXTENSION_ID_FLOOR]);
        }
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

    private static function assertNameNamespaceNotColliding(
        PDO $pdo,
        string $quotedTable,
        string $name,
        bool $isExtension,
    ): void {
        $nameStmt = $pdo->prepare(
            "SELECT `id` FROM {$quotedTable} WHERE `name` = :name ORDER BY `id` ASC LIMIT 1"
        );
        $nameStmt->execute([':name' => $name]);
        $existingByName = $nameStmt->fetchColumn();
        if ($existingByName === false || !is_numeric($existingByName)) {
            return;
        }
        $existingId = (int) $existingByName;
        if ($isExtension && $existingId < self::EXTENSION_ID_FLOOR) {
            throw new DomainException(sprintf(
                "Extension module '%s' collides with core module ID %d.",
                $name,
                $existingId
            ));
        }
        if (!$isExtension && $existingId >= self::EXTENSION_ID_FLOOR) {
            throw new DomainException(sprintf(
                "Core module '%s' collides with extension module ID %d.",
                $name,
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
            $rStmt = $pdo->prepare(
                "SELECT `name` FROM {$quotedTable} WHERE `route_url` = :route AND `name` != :name"
                . ' AND (`tier_id` = :tier_id OR `id` >= :floor) LIMIT 1'
            );
            $rStmt->execute([
                ':route'   => $route,
                ':name'    => $name,
                ':tier_id' => $tierId,
                ':floor'   => self::EXTENSION_ID_FLOOR,
            ]);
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
