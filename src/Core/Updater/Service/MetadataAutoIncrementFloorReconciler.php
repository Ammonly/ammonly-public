<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * Ensures customer-created metadata rows allocate primary keys above Clean Core reserved ID ranges.
 *
 * `CREATE TABLE ... LIKE` clones reset `AUTO_INCREMENT` to `1` in MySQL/MariaDB, and legacy installations
 * started with `AUTO_INCREMENT=1000`. Raising `AUTO_INCREMENT` is a non-destructive metadata operation
 * that never alters existing rows (`InnoDB` automatically keeps `MAX(id) + 1` when already higher).
 */
final readonly class MetadataAutoIncrementFloorReconciler
{
    /** @var array<string, int> Base core metadata table -> minimum custom AUTO_INCREMENT floor. */
    public const array TABLE_FLOORS = [
        'core_module_records'         => 10_000,
        'core_filter_records'         => 10_000,
        'core_tag_records'            => 10_000,
        'core_field_records'          => 50_000,
        'core_tag_value_records'      => 100_000,
        'core_section_records'        => 1_000_000,
        'core_picklist_records'       => 1_000_000,
        'core_picklist_value_records' => 100_000_000,
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, bool> $liveTables Lowercase map of existing tables in the active schema.
     */
    public function reconcile(array $liveTables, string $driver): int
    {
        if ($driver !== 'mysql') {
            return 0;
        }

        $adjusted = 0;
        foreach (TierRegistry::all() as $descriptor) {
            $prefix = $descriptor->prefix;
            foreach (self::TABLE_FLOORS as $baseTable => $floor) {
                $fullTable = strtolower($prefix . $baseTable);
                if (!isset($liveTables[$fullTable])) {
                    continue;
                }
                $quoted = SqlIdentifierValidator::quote($fullTable);
                try {
                    $this->pdo->exec(sprintf('ALTER TABLE %s AUTO_INCREMENT = %d', $quoted, $floor));
                    $adjusted++;
                } catch (Exception $e) {
                    error_log('[MetadataAutoIncrementFloorReconciler] ' . $e->getMessage());
                }
            }
        }

        return $adjusted;
    }
}
