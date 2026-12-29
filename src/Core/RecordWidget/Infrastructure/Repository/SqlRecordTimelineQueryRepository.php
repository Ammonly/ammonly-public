<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\RecordWidget\Domain\Repository\RecordTimelineQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `RecordTimelineQueryRepositoryInterface` strictly scoped to the active tier tables.
 *
 * @package App\Core\RecordWidget\Infrastructure\Repository
 */
final readonly class SqlRecordTimelineQueryRepository implements RecordTimelineQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * @param list<int>            $authorIds
     * @param array<string, mixed> $companyParams
     * @return array<int, array{name: string, username: string}>
     */
    public function findAuthorIdentities(
        string $usersTable,
        array $authorIds,
        string $companySuffix,
        array $companyParams,
    ): array {
        if ($authorIds === [] || !SqlIdentifierValidator::isValid($usersTable)) {
            return [];
        }
        $params = $companyParams;
        $placeholders = [];
        foreach (array_values($authorIds) as $idx => $id) {
            $ph = ':au_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $id;
        }
        $inSql = implode(', ', $placeholders);
        $sql = 'SELECT `id`, `first_name`, `last_name`, `username` FROM '
            . SqlIdentifierValidator::quote($usersTable) . " WHERE `id` IN ({$inSql}){$companySuffix}";

        $map = [];
        foreach ($this->fetchTimelineRows($sql, $params) as $r) {
            $uname = trim((string) ($r['username'] ?? ''));
            $full = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
            $map[(int) $r['id']] = ['name' => $full !== '' ? $full : $uname, 'username' => $uname];
        }

        return $map;
    }

    public function findActiveModuleTableName(string $coreModuleTable, string $moduleName): string
    {
        if ($moduleName === '' || !SqlIdentifierValidator::isValid($coreModuleTable)) {
            return '';
        }
        $rows = $this->fetchTimelineRows(
            'SELECT `table_name` FROM ' . SqlIdentifierValidator::quote($coreModuleTable)
            . ' WHERE `name` = :m AND `special_access` = 1 LIMIT 1',
            [':m' => $moduleName]
        );

        return isset($rows[0]['table_name']) ? trim((string) $rows[0]['table_name']) : '';
    }

    public function findModuleIdByName(string $coreModuleTable, string $moduleName): int
    {
        if ($moduleName === '' || !SqlIdentifierValidator::isValid($coreModuleTable)) {
            return 0;
        }
        $rows = $this->fetchTimelineRows(
            'SELECT `id` FROM ' . SqlIdentifierValidator::quote($coreModuleTable) . ' WHERE `name` = :m LIMIT 1',
            [':m' => $moduleName]
        );

        return (int) ($rows[0]['id'] ?? 0);
    }

    /** @return array<string, string> */
    public function loadModuleFieldLabels(string $fieldTable, string $moduleTable, string $moduleName): array
    {
        if (
            $moduleName === ''
            || !SqlIdentifierValidator::isValid($fieldTable)
            || !SqlIdentifierValidator::isValid($moduleTable)
        ) {
            return [];
        }
        $qFields = SqlIdentifierValidator::quote($fieldTable);
        $qMods = SqlIdentifierValidator::quote($moduleTable);
        $rows = $this->fetchTimelineRows(
            "SELECT f.`field_key`, f.`label` FROM {$qFields} f "
            . "INNER JOIN {$qMods} m ON m.`id` = f.`module_id` WHERE m.`name` = :m",
            [':m' => $moduleName]
        );
        $labels = [];
        foreach ($rows as $r) {
            $fk = trim((string) ($r['field_key'] ?? ''));
            $lbl = trim((string) ($r['label'] ?? ''));
            if ($fk !== '' && $lbl !== '') {
                $labels[$fk] = $lbl;
            }
        }

        return $labels;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchTimelineRows(string $sql, array $params = []): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return [];
        }

        try {
            $stmt = $this->pdo->prepare($trimmed);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRecordTimelineQueryRepository] ' . $e->getMessage());

            return [];
        }
    }
}
