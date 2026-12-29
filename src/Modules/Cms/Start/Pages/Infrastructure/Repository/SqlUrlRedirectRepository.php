<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository persisting storefront 301/302 URL redirect rules and 404 miss counters.
 *
 * @package App\Modules\Cms\Start\Pages\Infrastructure\Repository
 */
final readonly class SqlUrlRedirectRepository
{
    private string $quotedTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $defaultPrefix = CmsTierContext::prefix();
        $cleaned = preg_replace('/\W/', '', $tablePrefix ?? $defaultPrefix) ?? $defaultPrefix;
        $prefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
        $this->quotedTable = SqlIdentifierValidator::quote($prefix . 'core_redirect_records');
    }

    public function upsertSlugRedirect(
        string $oldUrl,
        string $newUrl,
        int $statusCode,
        ?string $comment
    ): void {
        $cleanupStmt = $this->pdo->prepare(
            "DELETE FROM {$this->quotedTable} WHERE `old_url` = :new_url AND `new_url` = :old_url"
        );
        $cleanupStmt->execute([
            ':new_url' => $newUrl,
            ':old_url' => $oldUrl,
        ]);

        $chainStmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTable} SET `new_url` = :new_url WHERE `new_url` = :old_url"
        );
        $chainStmt->execute([
            ':new_url' => $newUrl,
            ':old_url' => $oldUrl,
        ]);

        $sql = $this->isSqliteDriver()
            ? "INSERT INTO {$this->quotedTable} (`old_url`, `new_url`, `status_code`, `comment`, `special_access`) "
                . 'VALUES (:old_url, :new_url, :status_code, :comment, 1) '
                . 'ON CONFLICT(`old_url`) DO UPDATE SET '
                . '`new_url` = excluded.`new_url`, '
                . '`status_code` = excluded.`status_code`, '
                . '`comment` = excluded.`comment`, '
                . '`special_access` = 1'
            : "INSERT INTO {$this->quotedTable} (`old_url`, `new_url`, `status_code`, `comment`, `special_access`) "
                . 'VALUES (:old_url, :new_url, :status_code, :comment, 1) '
                . 'ON DUPLICATE KEY UPDATE '
                . '`new_url` = VALUES(`new_url`), '
                . '`status_code` = VALUES(`status_code`), '
                . '`comment` = VALUES(`comment`), '
                . '`special_access` = 1';

        $upsertStmt = $this->pdo->prepare($sql);
        $upsertStmt->execute([
            ':old_url'     => $oldUrl,
            ':new_url'     => $newUrl,
            ':status_code' => $statusCode,
            ':comment'     => $comment,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveRedirectByOldUrl(string $oldUrl): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `new_url`, `status_code` FROM {$this->quotedTable} "
            . 'WHERE `old_url` = :old_url AND `special_access` = 1 '
            . "AND `new_url` IS NOT NULL AND `new_url` != '' LIMIT 1"
        );
        $stmt->execute([':old_url' => $oldUrl]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function incrementHitById(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTable} SET `hits` = `hits` + 1 WHERE `id` = :id"
        );
        $stmt->execute([':id' => $id]);
    }

    public function countUnassignedNotFoundRecords(): int
    {
        $countStmt = $this->pdo->query(
            "SELECT COUNT(*) FROM {$this->quotedTable} "
            . "WHERE `status_code` = 404 AND (`new_url` IS NULL OR `new_url` = '')"
        );
        if ($countStmt === false) {
            return 0;
        }

        return (int) $countStmt->fetchColumn();
    }

    public function incrementHitByOldUrl(string $oldUrl): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTable} SET `hits` = `hits` + 1 WHERE `old_url` = :old_url"
        );
        $stmt->execute([':old_url' => $oldUrl]);
    }

    public function upsertNotFoundHit(string $oldUrl): void
    {
        $sql = $this->isSqliteDriver()
            ? "INSERT INTO {$this->quotedTable} (`old_url`, `new_url`, `status_code`, `hits`, `special_access`) "
                . 'VALUES (:old_url, NULL, 404, 1, 1) '
                . 'ON CONFLICT(`old_url`) DO UPDATE SET `hits` = `hits` + 1'
            : "INSERT INTO {$this->quotedTable} (`old_url`, `new_url`, `status_code`, `hits`, `special_access`) "
                . 'VALUES (:old_url, NULL, 404, 1, 1) '
                . 'ON DUPLICATE KEY UPDATE `hits` = `hits` + 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':old_url' => $oldUrl]);
    }

    private function isSqliteDriver(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
