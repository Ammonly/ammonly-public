<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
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
        $targetTier = ($ownTier->isControlPlane() && $requestedTier !== null && trim($requestedTier) !== '')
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
        if ($id <= 0 || SqlTableSchemaHelper::getTableColumns($conn, $table) === []) {
            return null;
        }
        $row = (new RecordSecurityRowReader())->fetch($conn, $table, $id, ['driver', 'api_url', 'api_key']);

        return ($row !== null && (int) ($row['special_access'] ?? 1) === 1) ? $row : null;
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
