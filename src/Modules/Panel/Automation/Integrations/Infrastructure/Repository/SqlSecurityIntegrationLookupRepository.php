<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Integrations\Domain\Repository\SecurityIntegrationLookupRepositoryInterface;
use Exception;
use PDO;

/**
 * PDO-backed repository reading security provider configurations from Panel `#80 integrations`.
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Repository
 */
final readonly class SqlSecurityIntegrationLookupRepository implements SecurityIntegrationLookupRepositoryInterface
{
    private string $quotedTable;

    public function __construct(
        private PDO $pdo,
        ?string $tableName = null,
    ) {
        $resolvedTable = $tableName ?? AppTier::from('panel')->moduleTable('integrations');
        $this->quotedTable = SqlIdentifierValidator::quote($resolvedTable);
    }

    /** {@inheritdoc} */
    public function findActiveDriverConfig(string $driver): ?array
    {
        $cleanDriver = trim($driver);
        if ($cleanDriver === '') {
            return null;
        }

        $result = null;
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `status`, `api_url`, `config_parameters` '
                . "FROM {$this->quotedTable} "
                . 'WHERE `driver` = :driver AND `special_access` = 1 '
                . 'LIMIT 1'
            );
            $stmt->execute([':driver' => $cleanDriver]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $rawUrl = isset($row['api_url']) ? trim((string) $row['api_url']) : '';
                $result = [
                    'status'  => (string) ($row['status'] ?? 'inactive'),
                    'api_url' => $rawUrl !== '' ? $rawUrl : null,
                    'config'  => $this->decodeConfigParameters($row['config_parameters'] ?? null),
                ];
            }
        } catch (Exception $e) {
            error_log('[SqlSecurityIntegrationLookupRepository] Driver lookup error: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeConfigParameters(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
