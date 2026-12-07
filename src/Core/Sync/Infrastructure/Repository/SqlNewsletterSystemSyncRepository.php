<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-scoped subscription persistence helper for System-Plane Newsletter synchronization
 * (`/api/v1/system/sync/newsletter`), composing `SqlNewsletterSharedConfigRepository` for shared secrets & picklists.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlNewsletterSystemSyncRepository
{
    public const int CATEGORY_PICKLIST_ID = SqlNewsletterSharedConfigRepository::CATEGORY_PICKLIST_ID;
    public const string SETTING_SIGNING_SECRET = SqlNewsletterSharedConfigRepository::SETTING_SIGNING_SECRET;
    public const string SETTING_STOREFRONT_URL = SqlNewsletterSharedConfigRepository::SETTING_STOREFRONT_URL;
    public const string SETTING_UNSUB_TTL_DAYS = SqlNewsletterSharedConfigRepository::SETTING_UNSUB_TTL_DAYS;

    private const array CRM_COLUMNS = [
        'id', 'first_name', 'last_name', 'email', 'categories', 'newsletter_status',
        'related_party_ref', 'company_id', 'partner_id', 'contact_id', 'source',
        'language_code', 'consent_version', 'category_states_json', 'subscribed_at',
        'confirmed_at', 'unsubscribed_at', 'special_access', 'updated_at', 'created_by', 'owner',
    ];

    private const array SHOP_COLUMNS = [
        'id', 'email', 'first_name', 'last_name', 'categories', 'pending_categories',
        'category_states_json', 'status', 'source', 'language_code', 'consent_version',
        'subscribed_at', 'confirmed_at', 'unsubscribed_at', 'special_access', 'updated_at', 'created_by', 'owner',
    ];

    private SqlNewsletterSharedConfigRepository $configRepo;

    public function __construct(
        private PDO $pdo,
        ?EncryptionServiceInterface $encryption = null,
        ?SqlNewsletterSharedConfigRepository $configRepo = null,
    ) {
        $this->configRepo = $configRepo ?? new SqlNewsletterSharedConfigRepository($pdo, $encryption);
    }

    public function config(): SqlNewsletterSharedConfigRepository
    {
        return $this->configRepo;
    }

    /** @return array<string, mixed>|null */
    public function findTierSubscription(AppTier $tier, ?int $id, ?string $email): ?array
    {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        $cleanEmail = strtolower(trim((string) $email));
        $hasCriteria = ($id !== null && $id > 0) || $cleanEmail !== '';
        if ($table === null || !$hasCriteria || !$this->hasTable($table)) {
            return null;
        }
        $selectCols = '`' . implode('`, `', $cols) . '`';
        $whereSql = ($id !== null && $id > 0) ? '`id` = :val' : '`email` = :val';
        $paramVal = ($id !== null && $id > 0) ? $id : $cleanEmail;

        $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM `{$table}` WHERE {$whereSql} LIMIT 1");
        $stmt->execute([':val' => $paramVal]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function listRecentTierSubscriptions(AppTier $tier, int $limit = 100): array
    {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        if ($table === null || !$this->hasTable($table)) {
            return [];
        }
        $safeLimit = max(1, min(250, $limit));
        $selectCols = '`' . implode('`, `', $cols) . '`';
        $stmt = $this->pdo->query(
            "SELECT {$selectCols} FROM `{$table}` ORDER BY `updated_at` DESC, `id` DESC LIMIT {$safeLimit}"
        );
        if ($stmt === false) {
            return [];
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $payload */
    public function upsertTierSubscription(AppTier $tier, array $payload, ?int $recordId = null): int
    {
        [$table, $cols] = $this->resolveTierTableAndColumns($tier);
        $filtered = ($table !== null && $this->hasTable($table))
            ? $this->filterPayloadForTier($tier, $cols, $payload)
            : [];
        if ($table === null || $filtered === []) {
            return 0;
        }

        $targetId = $recordId;
        if (($targetId === null || $targetId <= 0) && !empty($filtered['email'])) {
            $existing = $this->findTierSubscription($tier, null, (string) $filtered['email']);
            $targetId = $existing !== null ? (int) $existing['id'] : null;
        }

        if ($targetId !== null && $targetId > 0) {
            unset($filtered['created_by'], $filtered['owner']);
            $sets = [];
            $params = [':id' => $targetId];
            foreach ($filtered as $col => $val) {
                $sets[] = "`{$col}` = :u_{$col}";
                $params[":u_{$col}"] = $val;
            }
            $this->pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id')
                ->execute($params);

            return $targetId;
        }

        $filtered['created_by'] = (int) ($filtered['created_by'] ?? 1);
        $filtered['owner'] = (int) ($filtered['owner'] ?? 1);
        $insertCols = array_keys($filtered);
        $params = [];
        foreach ($filtered as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $insertCols) . '`) '
            . 'VALUES (:' . implode(', :', $insertCols) . ')';
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    public function resolveCrmPartyByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        $contactsTable = AppTier::crm()->moduleTable('contacts');
        if ($clean === '' || !$this->hasTable($contactsTable)) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        $select = ['`id`', '`first_name`', '`last_name`'];
        foreach (['company_id', 'partner_id', 'organizations'] as $optCol) {
            if (isset($cols[$optCol])) {
                $select[] = "`{$optCol}`";
            }
        }
        $secEmailSql = isset($cols['secondary_email']) ? ' OR LOWER(`secondary_email`) = :e2' : '';
        $params = $secEmailSql !== '' ? [':e1' => $clean, ':e2' => $clean] : [':e1' => $clean];
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $select) . " FROM `{$contactsTable}` "
            . "WHERE `special_access` = 1 AND (LOWER(`email`) = :e1{$secEmailSql}) ORDER BY `id` ASC LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
            return null;
        }

        [$compId, $partId, $ref] = $this->extractContactOrganizationLinks($row);

        return [
            'contact_id'        => (int) $row['id'],
            'company_id'        => $compId,
            'partner_id'        => $partId,
            'related_party_ref' => $ref,
            'first_name'        => trim((string) ($row['first_name'] ?? '')),
            'last_name'         => trim((string) ($row['last_name'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: ?int, 1: ?int, 2: ?string}
     */
    private function extractContactOrganizationLinks(array $row): array
    {
        $compId = !empty($row['company_id']) ? (int) $row['company_id'] : null;
        $partId = !empty($row['partner_id']) ? (int) $row['partner_id'] : null;
        if ($compId === null && $partId === null && !empty($row['organizations'])) {
            $parsed = PolymorphicRelationTransformer::parse((string) $row['organizations']);
            $parsedId = (int) ($parsed['id'] ?? 0);
            if (($parsed['module'] ?? null) === 'companies' && $parsedId > 0) {
                $compId = $parsedId;
            } elseif (($parsed['module'] ?? null) === 'partners' && $parsedId > 0) {
                $partId = $parsedId;
            }
        }
        $ref = null;
        if ($compId !== null) {
            $ref = 'companies:' . $compId;
        } elseif ($partId !== null) {
            $ref = 'partners:' . $partId;
        }

        return [$compId, $partId, $ref];
    }

    /**
     * @param list<string>         $cols
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function filterPayloadForTier(AppTier $tier, array $cols, array $payload): array
    {
        $normalized = $this->mirrorStatusAliases($tier, $payload);
        $filtered = [];
        foreach (array_diff($cols, ['id']) as $col) {
            if (array_key_exists($col, $normalized)) {
                $filtered[$col] = $this->encodeColumnValue($normalized[$col]);
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function mirrorStatusAliases(AppTier $tier, array $payload): array
    {
        if ($tier->isStorefront() && !isset($payload['status']) && isset($payload['newsletter_status'])) {
            $payload['status'] = $payload['newsletter_status'];
        }
        if ($tier === AppTier::crm() && !isset($payload['newsletter_status']) && isset($payload['status'])) {
            $payload['newsletter_status'] = $payload['status'];
        }

        return $payload;
    }

    private function encodeColumnValue(mixed $val): mixed
    {
        if (!is_array($val)) {
            return $val;
        }
        $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '[]';
    }

    /** @return array{0: ?string, 1: list<string>} */
    private function resolveTierTableAndColumns(AppTier $tier): array
    {
        if ($tier->isStorefront()) {
            return [AppTier::shop()->moduleSubTable('newsletter_subscriptions'), self::SHOP_COLUMNS];
        }
        if ($tier === AppTier::crm()) {
            return [AppTier::crm()->moduleTable('newsletter'), self::CRM_COLUMNS];
        }

        return [null, []];
    }

    private function hasTable(string $table): bool
    {
        return SqlIdentifierValidator::isValid($table)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
    }
}
