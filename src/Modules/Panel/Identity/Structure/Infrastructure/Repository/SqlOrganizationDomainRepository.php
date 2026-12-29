<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Repository\OrganizationDomainRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of OrganizationDomainRepositoryInterface.
 *
 * @package App\Modules\Panel\Identity\Structure\Infrastructure\Repository
 */
final readonly class SqlOrganizationDomainRepository implements OrganizationDomainRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function forPrefix(string $tablePrefix): self
    {
        return new self($this->pdo, $tablePrefix);
    }

    /** @return list<string> */
    public function fetchRawDomainEntries(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $candidates = array_values(array_unique([
            $this->tablePrefix . 'mod_structure_records',
            AppTier::from('workspace')->moduleTable('structure'),
            AppTier::from('panel')->moduleTable('structure'),
        ]));

        foreach ($candidates as $table) {
            try {
                $quoted = SqlIdentifierValidator::quote($table);
                $sql = "SELECT `domains` FROM {$quoted} "
                    . "WHERE `special_access` = 1 AND `domains` IS NOT NULL AND `domains` != ''";
                $stmt = $this->pdo->query($sql);
                if ($stmt === false) {
                    continue;
                }

                $entries = [];
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $raw = trim((string) ($row['domains'] ?? ''));
                    if ($raw !== '') {
                        $entries[] = $raw;
                    }
                }
                if ($entries !== []) {
                    return $entries;
                }
            } catch (Exception) {
                continue;
            }
        }

        return [];
    }
}
