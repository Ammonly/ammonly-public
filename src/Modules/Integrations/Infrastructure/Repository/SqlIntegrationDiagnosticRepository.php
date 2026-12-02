<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-aware SQL persistence adapter for `#80 Integrations` connectivity diagnostics.
 */
final readonly class SqlIntegrationDiagnosticRepository
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null
    ) {
    }

    /**
     * @return array{0: AppTier, 1: string, 2: ?PDO}
     */
    public function resolveTierScope(?string $requestedTier = null): array
    {
        $basePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $ownPrefix = $this->tablePrefix ?? (new TierPrefixResolver(pdo: $basePdo))->resolvePrefix();
        $ownTier = AppTier::tryFromPrefix($ownPrefix) ?? AppTier::panel();
        $targetTier = ($ownTier->isPanel() && $requestedTier !== null && trim($requestedTier) !== '')
            ? (AppTier::tryFromProfile(strtolower(trim($requestedTier))) ?? $ownTier)
            : $ownTier;

        if ($basePdo === null) {
            return [$targetTier, $targetTier->prefix(), null];
        }
        $isLocal = (string) $basePdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            || \App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                $targetTier, $basePdo, 'mod_integrations_records'
            );

        return [$targetTier, $targetTier->prefix(), $isLocal ? $basePdo : null];
    }

    /** @return array<string, mixed>|null */
    public function findActiveRecordById(PDO $conn, string $prefix, int $id): ?array
    {
        $table = $prefix . 'mod_integrations_records';
        $cols = SqlTableSchemaHelper::getTableColumns($conn, $table);
        if ($cols === [] || $id <= 0) {
            return null;
        }
        $select = ['`id`', '`driver`', '`api_url`', '`api_key`'];
        foreach (['owner', 'co_owners', 'created_by', 'special_access'] as $bolaCol) {
            if (isset($cols[$bolaCol])) {
                $select[] = "`{$bolaCol}`";
            }
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $conn->prepare(
            'SELECT ' . implode(', ', $select) . " FROM {$quoted} "
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function persistDiagnosticResult(
        PDO $conn,
        string $prefix,
        int $id,
        string $testedAt,
        string $status,
        string $message
    ): void {
        $table = $prefix . 'mod_integrations_records';
        $cols = SqlTableSchemaHelper::getTableColumns($conn, $table);
        if (!isset($cols['last_tested_at'], $cols['last_test_status'], $cols['last_test_response'])) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $conn->prepare(
            "UPDATE {$quoted} SET `last_tested_at` = :dt, `last_test_status` = :st, `last_test_response` = :msg "
            . 'WHERE `id` = :id'
        )->execute([
            ':dt'  => $testedAt,
            ':st'  => $status,
            ':msg' => substr($message, 0, 1000),
            ':id'  => $id,
        ]);
    }
}
