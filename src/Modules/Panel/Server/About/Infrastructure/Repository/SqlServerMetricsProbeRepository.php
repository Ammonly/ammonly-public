<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Repository\SqlServerMetricsProbeInterface;
use PDO;

/**
 * PDO-backed SQL server metrics probe querying runtime server variables (`VERSION()`, charset, engine, connections).
 */
final readonly class SqlServerMetricsProbeRepository implements SqlServerMetricsProbeInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function probeScalarMetric(string $requirementKey): ?string
    {
        $sql = match ($requirementKey) {
            'sql_version'         => 'SELECT VERSION()',
            'sql_charset'         => 'SELECT @@character_set_server',
            'sql_storage_engine'  => 'SELECT @@default_storage_engine',
            'sql_max_connections' => 'SELECT @@max_connections',
            default               => 'SELECT 1',
        };
        $stmt = $this->pdo->query($sql);
        $raw = $stmt !== false ? $stmt->fetchColumn() : false;
        if ($raw === false || $raw === null) {
            return null;
        }
        $trimmed = trim((string) $raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
