<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavContactRecordRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation for owner-scoped CardDAV contact persistence.
 */
final readonly class SqlDavContactRecordRepository implements DavContactRecordRepositoryInterface
{
    private string $table;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->table = $prefix . 'mod_contacts_records';
    }

    public function isContactOwnedByUser(int $contactId, int $userId): bool
    {
        if ($contactId <= 0 || !SqlIdentifierValidator::isValid($this->table)) {
            return false;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($this->table);
            $stmt = $this->pdo->prepare("SELECT `owner` FROM {$quoted} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) && (int) ($row['owner'] ?? 0) === $userId;
        } catch (PDOException $e) {
            error_log('[SqlDavContactRecordRepository] Ownership check failed: ' . $e->getMessage());
            return false;
        }
    }

    public function findOwnedContactRecord(int $contactId, int $userId): ?array
    {
        if (!SqlIdentifierValidator::isValid($this->table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `c_name`, `c_etag`, `first_name`, `last_name`, `formatted_name`, `job_title`, '
            . '`email`, `secondary_email`, `phone`, `secondary_phone`, `website`, `c_o`, `birthday`, '
            . '`address_street`, `address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . '`address_city`, `address_country`, `address_latitude`, `address_longitude`, `description` '
            . "FROM {$quoted} WHERE `id` = :id AND `owner` = :userId{$activeClause} LIMIT 1"
        );
        $stmt->execute([':id' => $contactId, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateContactSyncMetadata(int $contactId, int $userId, string $uid, string $etag): void
    {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `c_name` = :c_name, `c_etag` = :etag "
            . "WHERE `id` = :id AND `owner` = :userId{$activeClause}"
        );
        $stmt->execute([
            ':c_name' => $uid,
            ':etag' => $etag,
            ':id' => $contactId,
            ':userId' => $userId,
        ]);
    }

    public function findExistingContactByUid(string $uid, int $userId): ?array
    {
        if ($uid === '' || !SqlIdentifierValidator::isValid($this->table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `c_etag` FROM {$quoted} WHERE `c_name` = :uid AND `owner` = :userId{$activeClause} LIMIT 1"
        );
        $stmt->execute([':uid' => $uid, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findExistingContactByEmail(string $email, int $userId): ?array
    {
        if (
            trim($email) === ''
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !SqlIdentifierValidator::isValid($this->table)
        ) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `c_name`, `c_etag` FROM {$quoted} "
            . "WHERE `email` = :email AND `owner` = :userId{$activeClause} LIMIT 1"
        );
        $stmt->execute([':email' => $email, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateContactFromRemote(int $contactId, int $userId, array $data): void
    {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $sql = "UPDATE {$quoted} SET `c_name` = :c_name, `c_etag` = :etag, `first_name` = :fname, "
            . '`last_name` = :lname, `formatted_name` = :fn, `job_title` = :jtitle, `email` = :email, '
            . '`secondary_email` = :semail, `phone` = :phone, `secondary_phone` = :sphone, `website` = :site, '
            . '`c_o` = :co, `birthday` = :bday, `address_street` = :astreet, `address_city` = :acity, '
            . '`address_postal_code` = :apcode, `address_country` = :acountry, `address_latitude` = :alat, '
            . '`address_longitude` = :alng, `description` = :descr '
            . "WHERE `id` = :id AND `owner` = :userId{$activeClause}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->buildContactFieldParams($data) + [
            ':id' => $contactId,
            ':userId' => $userId,
        ]);
    }

    public function insertContactFromRemote(int $userId, array $data): void
    {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $sql = "INSERT INTO {$quoted} (`c_name`, `c_etag`, `first_name`, `last_name`, `formatted_name`, `job_title`, "
            . '`email`, `secondary_email`, `phone`, `secondary_phone`, `website`, `c_o`, `birthday`, '
            . '`address_street`, `address_city`, `address_postal_code`, `address_country`, `address_latitude`, '
            . '`address_longitude`, `description`, `created_by`, `owner`) '
            . 'VALUES (:c_name, :etag, :fname, :lname, :fn, :jtitle, :email, :semail, :phone, :sphone, :site, '
            . ':co, :bday, :astreet, :acity, :apcode, :acountry, :alat, :alng, :descr, :c_by, :c_owner)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->buildContactFieldParams($data) + [
            ':c_by' => $userId,
            ':c_owner' => $userId,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function buildContactFieldParams(array $data): array
    {
        return [
            ':c_name' => $data['c_name'],
            ':etag' => $data['c_etag'],
            ':fname' => $data['first_name'] ?? '',
            ':lname' => $data['last_name'] ?? '',
            ':fn' => $data['formatted_name'] ?? '',
            ':jtitle' => $data['job_title'] ?? '',
            ':email' => $data['email'] ?? '',
            ':semail' => $data['secondary_email'] ?? '',
            ':phone' => $data['phone'] ?? '',
            ':sphone' => $data['secondary_phone'] ?? '',
            ':site' => $data['website'] ?? '',
            ':co' => $data['c_o'] ?? '',
            ':bday' => $data['birthday'] ?? null,
            ':astreet' => $data['address_street'] ?? '',
            ':acity' => $data['address_city'] ?? '',
            ':apcode' => $data['address_postal_code'] ?? '',
            ':acountry' => $data['address_country'] ?? '',
            ':alat' => $data['address_latitude'] ?? null,
            ':alng' => $data['address_longitude'] ?? null,
            ':descr' => $data['description'] ?? '',
        ];
    }

    private function activeClause(): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $this->table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
    }
}
