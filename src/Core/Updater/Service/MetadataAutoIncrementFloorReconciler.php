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
 * Protects customer and extension metadata rows from primary-key collisions with core SQL seeds.
 *
 * Modules and UiTypes are addressed logically by unique `name`, while surrogate `AUTO_INCREMENT`
 * sequences on core metadata tables stay above static core SQL seed ranges during upgrades.
 */
final readonly class MetadataAutoIncrementFloorReconciler
{
    /** @var array<string, int> Base core metadata table -> minimum surrogate AUTO_INCREMENT floor. */
    public const array TABLE_FLOORS = [
        'core_module_records'         => 10_000,
        'core_uitype_records'         => 10_000,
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
                $currentAi = $this->readCurrentAutoIncrement($fullTable);
                if ($currentAi !== null && $currentAi >= $floor) {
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

    private function readCurrentAutoIncrement(string $tableName): ?int
    {
        return \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::readTableAutoIncrement(
            $this->pdo,
            $tableName
        );
    }
}
