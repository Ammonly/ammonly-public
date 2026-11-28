<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Installer\ModuleIdResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * SQL persistence implementation of ModuleIdResolverInterface.
 *
 * Enforces partitioning: system core modules in range 1..999, dynamic modules >= 1000.
 *
 * @package App\Core\Engine\Infrastructure\Installer
 */
final readonly class SqlModuleIdResolver implements ModuleIdResolverInterface
{
    private const int DYNAMIC_MODULE_ID_START = 1000;
    private const string PREFIX_PATTERN = '/^[phcs]_$/';

    private string $tablePrefix;

    /**
     * SqlModuleIdResolver constructor.
     *
     * @param PDO         $pdo         Active PDO database connection instance.
     * @param string|null $tablePrefix Database table prefix (`p_`, `h_`, `c_`, or `s_`).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    /**
     * {@inheritdoc}
     */
    public function resolveModuleId(string $moduleName): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    /**
     * {@inheritdoc}
     */
    public function allocateModuleId(string $moduleName, ?int $preferredId = null): int
    {
        $existing = $this->resolveModuleId($moduleName);
        if ($existing !== null) {
            return $existing;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');

        if ($preferredId !== null && $preferredId > 0) {
            $check = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `id` = :id LIMIT 1");
            $check->execute([':id' => $preferredId]);
            if ($check->fetchColumn() === false) {
                return $preferredId;
            }
        }

        $stmt = $this->pdo->query("SELECT MAX(`id`) FROM {$table}");
        $max = (int) ($stmt !== false ? $stmt->fetchColumn() : 0);

        return max(self::DYNAMIC_MODULE_ID_START, $max + 1);
    }
}
