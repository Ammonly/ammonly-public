<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Domain\Repository\LanguageLookupRepositoryInterface;
use PDO;

/**
 * SQL implementation of `LanguageLookupRepositoryInterface` reading `{prefix}core_language_records`.
 *
 * @package App\Core\Translation\Infrastructure\Repository
 */
final readonly class SqlLanguageLookupRepository implements LanguageLookupRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /** @return array<string, mixed>|null */
    public function findLanguageRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_language_records');
        $sql = 'SELECT `id`, `code`, `name`, `native_name`, `flag_icon`, `is_default`, `is_active` '
            . "FROM {$table} WHERE `id` = :id LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
