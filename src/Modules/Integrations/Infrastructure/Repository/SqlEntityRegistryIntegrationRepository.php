<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * SQL repository loading active `company_registry` configurations from `{$prefix}mod_integrations_records`.
 *
 * @package App\Modules\Integrations\Infrastructure\Repository
 */
final readonly class SqlEntityRegistryIntegrationRepository
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $this->resolvePrefix($tablePrefix);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchActiveRegistryIntegrations(
        ?string $preferredDriver = null,
        ?string $tablePrefix = null,
    ): array {
        $prefix = $tablePrefix !== null ? $this->resolvePrefix($tablePrefix) : $this->tablePrefix;
        $table = $prefix . 'mod_integrations_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return [];
        }

        $extra = ($preferredDriver !== null && $preferredDriver !== '') ? ' AND `driver` = :drv' : '';
        $sql = 'SELECT `driver`, `api_url`, `api_key`, `config_parameters` FROM '
             . SqlIdentifierValidator::quote($table)
             . " WHERE `category` = 'company_registry' AND `status` = 'active' AND `special_access` = 1"
             . $extra . ' ORDER BY `id` ASC';
        $rows = [];

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $bind = ($preferredDriver !== null && $preferredDriver !== '') ? [':drv' => $preferredDriver] : [];
                $stmt->execute($bind);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[SqlEntityRegistryIntegrationRepository] ' . $e->getMessage());
        }

        return $rows;
    }

    private function resolvePrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
        if (in_array($candidate, self::VALID_PREFIXES, true)) {
            return $candidate;
        }

        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return in_array($resolved, self::VALID_PREFIXES, true) ? $resolved : 'p_';
    }
}
