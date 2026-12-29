<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Tier-isolated reader for KSeF 2.0 integration settings (`#80`), issuing structure (`#82`),
 * and pending invoice counters on the active tier (`c_` on CRM).
 */
final readonly class SqlKsefIntegrationConfigReader
{
    private const string SQL_SPECIAL_ACCESS_ACTIVE = '`special_access` = 1';
    private const string SQL_AND = ' AND ';
    private const array ENCRYPTED_COLUMNS = [
        'api_key',
        'ksef_auth_cert_pem',
        'ksef_auth_private_key',
        'ksef_offline_cert_pem',
        'ksef_offline_private_key',
    ];

    private AppTier $tier;
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?AppTier $tier = null,
        ?string $prefix = null,
    ) {
        $this->tier = $tier ?? AppTier::workspace();
        $this->prefix = $prefix ?? $this->tier->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    /** @return array<string, mixed>|null */
    public function findKsefIntegration(?int $structureId = null): ?array
    {
        $table = $this->prefix . 'mod_integrations_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return null;
        }
        $select = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($liveCols)));
        $where = ["`driver` = 'ksef_v2'"];
        if (isset($liveCols['special_access'])) {
            $where[] = self::SQL_SPECIAL_ACCESS_ACTIVE;
        }
        $orderParts = [];
        $params = [];
        if ($structureId !== null && $structureId > 0 && isset($liveCols['ksef_structure_id'])) {
            $where[] = '(`ksef_structure_id` = :sid OR `ksef_structure_id` IS NULL OR `ksef_structure_id` = 0)';
            $orderParts[] = 'CASE WHEN `ksef_structure_id` = :sid THEN 0 ELSE 1 END ASC';
            $params[':sid'] = $structureId;
        }
        if (isset($liveCols['status'])) {
            $orderParts[] = "CASE WHEN `status` IN ('active', 'testing') THEN 0 ELSE 1 END ASC";
        }
        $orderParts[] = '`id` ASC';

        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE %s ORDER BY %s LIMIT 1',
            $select,
            $table,
            implode(self::SQL_AND, $where),
            implode(', ', $orderParts)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        foreach (self::ENCRYPTED_COLUMNS as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && $row[$col] !== '') {
                $row[$col] = $this->decryptSecretSafely($row[$col], 'integrations.' . $col);
            }
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function findIssuingStructure(?int $structureId = null): ?array
    {
        $table = $this->prefix . 'mod_structure_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return null;
        }
        $select = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($liveCols)));
        $where = [];
        $params = [];
        if (isset($liveCols['special_access'])) {
            $where[] = self::SQL_SPECIAL_ACCESS_ACTIVE;
        }
        if ($structureId !== null && $structureId > 0) {
            $where[] = '`id` = :id';
            $params[':id'] = $structureId;
        }
        $whereSql = $where !== [] ? ('WHERE ' . implode(self::SQL_AND, $where)) : '';
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$table}` {$whereSql} ORDER BY `id` ASC LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array{pending_total: int, pending_offline: int} */
    public function countPendingOutboundInvoices(?int $structureId = null): array
    {
        $table = $this->prefix . 'mod_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($liveCols['invoice_status'], $liveCols['ksef_sync_status'])) {
            return ['pending_total' => 0, 'pending_offline' => 0];
        }
        $where = ["`invoice_status` = 'accepted'", "`ksef_sync_status` IN ('pending', 'offline_pending')"];
        $params = [];
        if (isset($liveCols['special_access'])) {
            $where[] = self::SQL_SPECIAL_ACCESS_ACTIVE;
        }
        if ($structureId !== null && $structureId > 0 && isset($liveCols['structure_id'])) {
            $where[] = '`structure_id` = :sid';
            $params[':sid'] = $structureId;
        }
        $offlineExpr = isset($liveCols['ksef_issue_mode'])
            ? "SUM(CASE WHEN `ksef_issue_mode` IN ('offline24', 'offline_unavailable', 'emergency') "
                . "OR `ksef_sync_status` = 'offline_pending' THEN 1 ELSE 0 END)"
            : '0';

        $stmt = $this->pdo->prepare(sprintf(
            'SELECT COUNT(*) AS `cnt`, COALESCE(%s, 0) AS `off_cnt` FROM `%s` WHERE %s',
            $offlineExpr,
            $table,
            implode(self::SQL_AND, $where)
        ));
        $stmt->execute($params);
        $agg = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'pending_total' => (int) ($agg['cnt'] ?? 0),
            'pending_offline' => (int) ($agg['off_cnt'] ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function findPendingSalesInvoices(?int $structureId = null, int $limit = 25): array
    {
        $table = $this->prefix . 'mod_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($liveCols['invoice_status'], $liveCols['ksef_sync_status'])) {
            return [];
        }
        $safeLimit = max(1, min(100, $limit));
        $where = ["`invoice_status` = 'accepted'", "`ksef_sync_status` IN ('pending', 'offline_pending')"];
        $params = [];
        if (isset($liveCols['special_access'])) {
            $where[] = self::SQL_SPECIAL_ACCESS_ACTIVE;
        }
        if ($structureId !== null && $structureId > 0 && isset($liveCols['structure_id'])) {
            $where[] = '`structure_id` = :sid';
            $params[':sid'] = $structureId;
        }
        $sql = sprintf(
            'SELECT `id`, `invoice_number`, `structure_id` FROM `%s` WHERE %s ORDER BY `id` ASC LIMIT %d',
            $table,
            implode(self::SQL_AND, $where),
            $safeLimit
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function decryptSecretSafely(string $rawVal, string $aad): string
    {
        if (FieldEncryptionService::isEncrypted($rawVal)) {
            return $this->decryptFieldEnvelope($rawVal, $aad);
        }
        if (str_starts_with($rawVal, 'enc:v2:') || str_starts_with($rawVal, 'enc:v1:')) {
            return $this->decryptAesGcmEnvelope($rawVal, $aad);
        }

        return $rawVal;
    }

    private function decryptFieldEnvelope(string $rawVal, string $aad): string
    {
        $decrypted = '';
        try {
            $decrypted = FieldEncryptionService::decrypt($rawVal, null, $aad);
        } catch (FieldEncryptionException) {
            $tierKey = $this->deriveTierSubkey();
            if ($tierKey !== null) {
                try {
                    $decrypted = FieldEncryptionService::decrypt($rawVal, $tierKey, $aad);
                } catch (FieldEncryptionException) {
                    $decrypted = '';
                }
            }
        }

        return $decrypted;
    }

    private function decryptAesGcmEnvelope(string $rawVal, string $aad): string
    {
        $tierKey = $this->deriveTierSubkey();
        $decrypted = '';
        try {
            $svc = new AesGcmEncryptionService(null, $tierKey !== null ? [$tierKey] : []);
            foreach (['', $aad] as $candidateAad) {
                try {
                    $decrypted = $svc->decrypt($rawVal, $candidateAad);
                    break;
                } catch (EncryptionException) {
                    $decrypted = '';
                }
            }
        } catch (InvalidArgumentException) {
            $decrypted = '';
        }

        return $decrypted;
    }

    private function deriveTierSubkey(): ?string
    {
        if ($this->tier->isControlPlane()) {
            return null;
        }
        $master = AppSecretKeyResolver::resolveMasterKey();

        return ($master !== null && $master !== '')
            ? bin2hex(hash_hkdf('sha256', $master, 32, 'ammonly-tier-app-key:' . $this->tier->profileName()))
            : null;
    }
}
