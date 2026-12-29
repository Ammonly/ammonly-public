<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Calendar\Domain\Repository\CalendarAttendeeRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL persistence adapter for calendar attendee lookups, RSVP mutations, and inbound iTIP reply matching.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Infrastructure\Repository
 */
final readonly class SqlCalendarAttendeeRepository implements CalendarAttendeeRepositoryInterface
{
    private const string TABLE_CALENDAR_SUFFIX = 'mod_calendar_records';
    private const string TABLE_USERS_SUFFIX = 'mod_users_records';
    private const string TABLE_CONTACTS_SUFFIX = 'mod_contacts_records';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string SQL_AND_SPECIAL_ACCESS = ' AND `special_access` = 1';
    private const string DATE_FORMAT_YMD_HIS = 'Y-m-d H:i:s';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (
            preg_match('/^[a-zA-Z]\w{0,15}_$/', $resolvedPrefix) !== 1
            || !SqlIdentifierValidator::isValid($resolvedPrefix . self::TABLE_CALENDAR_SUFFIX)
        ) {
            throw new InvalidArgumentException(sprintf('Invalid calendar table prefix "%s".', $resolvedPrefix));
        }

        $this->tablePrefix = $resolvedPrefix;
    }

    /** {@inheritdoc} */
    public function findActiveCalendarRecord(int $calendarId): ?array
    {
        $table = $this->tablePrefix . self::TABLE_CALENDAR_SUFFIX;
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasSpecialAccess = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS);
        $extraCol = $hasSpecialAccess ? ', `special_access`' : '';
        $accessSql = $hasSpecialAccess ? self::SQL_AND_SPECIAL_ACCESS : '';
        $sql = 'SELECT `id`, `c_uid`, `sequence`, `subject`, `start_date`, `end_date`, `is_all_day`, '
            . '`location`, `meeting_url`, `status`, `description`, `owner`, `created_by`, `attendees`'
            . "{$extraCol} FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $calendarId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findActiveEventIdByUid(string $uid): ?int
    {
        $table = $this->tablePrefix . self::TABLE_CALENDAR_SUFFIX;
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->buildActiveClause($table);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `c_uid` = :uid{$accessSql} LIMIT 1");
        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (int) $row['id'] : null;
    }

    /** {@inheritdoc} */
    public function findActiveEventBySubjectAndAttendee(string $subject, string $attendeeEmail): ?array
    {
        $table = $this->tablePrefix . self::TABLE_CALENDAR_SUFFIX;
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->buildActiveClause($table);
        $escapedEmail = SqlParameterSanitizer::escapeLikeWildcards($attendeeEmail);
        $likeEsc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $sql = "SELECT `id`, `c_uid`, `subject` FROM {$quotedTable} "
            . "WHERE `subject` = :subj AND `attendees` LIKE :email{$likeEsc} {$accessSql} "
            . 'ORDER BY `id` DESC LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':subj'  => $subject,
            ':email' => '%' . $escapedEmail . '%',
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function updateAttendeesAtomically(int $calendarId, callable $mutator): bool
    {
        $table = $this->tablePrefix . self::TABLE_CALENDAR_SUFFIX;
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->buildActiveClause($table);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $this->executeAttendeeMutation($quotedTable, $accessSql, $calendarId, $mutator);
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function findUserContactById(int $userId): ?array
    {
        $table = $this->tablePrefix . self::TABLE_USERS_SUFFIX;
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->buildActiveClause($table);
        $sql = "SELECT `first_name`, `last_name`, `email` FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1";

        $contact = null;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $fullName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                $email = trim((string) ($row['email'] ?? ''));
                if (!str_ends_with(strtolower($email), '@ai.internal.invalid')) {
                    $contact = [
                        'name'  => $fullName !== '' ? $fullName : $email,
                        'email' => $email,
                    ];
                }
            }
        } catch (Exception $e) {
            error_log('SqlCalendarAttendeeRepository::findUserContactById error: ' . $e->getMessage());
        }

        return $contact;
    }

    /** {@inheritdoc} */
    public function findLocaleByEmail(string $email): ?string
    {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '') {
            return null;
        }

        $candidates = array_unique([
            $this->tablePrefix . self::TABLE_CONTACTS_SUFFIX,
            $this->tablePrefix . self::TABLE_USERS_SUFFIX,
            AppTier::panel()->prefix() . self::TABLE_USERS_SUFFIX,
        ]);

        foreach ($candidates as $table) {
            if (
                TierRegistry::extractTablePrefix($table) === null
                || preg_match('/^[a-z][a-z0-9]{0,6}_mod_(?:contacts|users)_records$/', $table) !== 1
            ) {
                continue;
            }
            $found = $this->fetchLocaleFromTable($table, $normEmail);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param callable(?string): array{matched: bool, encoded: ?string} $mutator
     */
    private function executeAttendeeMutation(
        string $quotedTable,
        string $accessSql,
        int $calendarId,
        callable $mutator
    ): bool {
        $forUpdate = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `attendees` FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1{$forUpdate}"
        );
        $stmt->execute([':id' => $calendarId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        $rawAttendees = isset($row['attendees']) ? (string) $row['attendees'] : null;
        $outcome = $mutator($rawAttendees);
        if (!$outcome['matched'] || $outcome['encoded'] === null) {
            return $outcome['matched'];
        }

        $upd = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `attendees` = :attendees, `updated_at` = :updated_at "
            . "WHERE `id` = :id{$accessSql}"
        );

        return $upd->execute([
            ':attendees'  => $outcome['encoded'],
            ':updated_at' => date(self::DATE_FORMAT_YMD_HIS),
            ':id'         => $calendarId,
        ]);
    }

    private function buildActiveClause(string $table): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)
            ? self::SQL_AND_SPECIAL_ACCESS
            : '';
    }

    private function fetchLocaleFromTable(string $table, string $normEmail): ?string
    {
        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            $locCol = $this->resolveLocaleColumn($cols);
            if (!isset($cols['email']) || $locCol === null) {
                return null;
            }

            $where = 'LOWER(`email`) = :email'
                . (isset($cols[self::COL_SPECIAL_ACCESS]) ? self::SQL_AND_SPECIAL_ACCESS : '');
            $sql = 'SELECT ' . SqlIdentifierValidator::quote($locCol)
                . ' FROM ' . SqlIdentifierValidator::quote($table)
                . " WHERE {$where} LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':email' => $normEmail]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $code = strtolower(substr(trim($raw), 0, 2));

                return ctype_alpha($code) ? $code : null;
            }
        } catch (Exception $e) {
            error_log('SqlCalendarAttendeeRepository::fetchLocaleFromTable error: ' . $e->getMessage());
        }

        return null;
    }

    /** @param array<string, mixed> $cols */
    private function resolveLocaleColumn(array $cols): ?string
    {
        if (isset($cols['locale'])) {
            return 'locale';
        }

        return isset($cols['language_code']) ? 'language_code' : null;
    }
}
