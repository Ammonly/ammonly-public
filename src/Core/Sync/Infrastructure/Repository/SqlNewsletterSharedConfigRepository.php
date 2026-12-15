<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Tier-scoped persistence for shared Newsletter configuration (`newsletter.shared_signing_secret` encrypted
 * at rest via AES-256-GCM, `newsletter.storefront_base_url`, `newsletter.default_language`, and Picklist `#220`).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlNewsletterSharedConfigRepository
{
    public const int CATEGORY_PICKLIST_ID = 220;
    public const string SETTING_SIGNING_SECRET = 'newsletter.shared_signing_secret';
    public const string SETTING_STOREFRONT_URL = 'newsletter.storefront_base_url';
    public const string SETTING_UNSUB_TTL_DAYS = 'newsletter.unsubscribe_link_ttl_days';
    public const string SETTING_DEFAULT_LANGUAGE = 'newsletter.default_language';

    private EncryptionServiceInterface $encryption;

    public function __construct(
        private PDO $pdo,
        ?EncryptionServiceInterface $encryption = null,
    ) {
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
    }

    public function resolveOrInitPanelSigningSecret(): string
    {
        $existing = $this->readDecryptedSetting(AppTier::panel(), self::SETTING_SIGNING_SECRET);
        if ($existing !== '') {
            return $existing;
        }

        $generated = bin2hex(random_bytes(32));
        $this->persistEncryptedSetting(
            AppTier::panel(),
            self::SETTING_SIGNING_SECRET,
            $generated,
            'Shared HMAC signing secret for cross-tier CRM <-> Shop newsletter unsubscribe links'
        );

        return $generated;
    }

    public function resolvePanelStorefrontBaseUrl(): string
    {
        $configured = $this->readPlainSetting(AppTier::panel(), self::SETTING_STOREFRONT_URL);
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $tiersTable = AppTier::panel()->coreTable('tiers');
        if (!$this->hasTable($tiersTable)) {
            return '';
        }

        $resolved = '';
        try {
            $stmt = $this->pdo->prepare("SELECT `web_url` FROM `{$tiersTable}` WHERE `id` = :tid LIMIT 1");
            $stmt->execute([':tid' => AppTier::shop()->tierId()]);
            $url = trim((string) ($stmt->fetchColumn() ?: ''));
            $resolved = $url !== '' ? rtrim($url, '/') : '';
        } catch (PDOException) {
            $resolved = '';
        }

        return $resolved;
    }

    public function readDecryptedSetting(AppTier $tier, string $key): string
    {
        $raw = $this->readPlainSetting($tier, $key);
        if ($raw === '' || !$this->encryption->isEncrypted($raw)) {
            return $raw;
        }
        try {
            return trim($this->encryption->decrypt($raw));
        } catch (Exception) {
            return '';
        }
    }

    public function readPlainSetting(AppTier $tier, string $key): string
    {
        $table = $tier->coreTable('settings_records');
        if (!$this->hasTable($table)) {
            return '';
        }
        try {
            $stmt = $this->pdo->prepare("SELECT `setting_value` FROM `{$table}` WHERE `setting_key` = :k LIMIT 1");
            $stmt->execute([':k' => $key]);

            return trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (PDOException) {
            return '';
        }
    }

    public function persistEncryptedSetting(AppTier $tier, string $key, string $plainSecret, string $desc): void
    {
        $clean = trim($plainSecret);
        if ($clean === '') {
            return;
        }
        try {
            $stored = $this->encryption->encrypt($clean);
        } catch (Exception) {
            $stored = $clean;
        }

        $this->persistPlainSetting($tier, $key, $stored, $desc, true);
    }

    public function persistPlainSetting(
        AppTier $tier,
        string $key,
        string $value,
        string $desc,
        bool $isSystem = true,
    ): void {
        $table = $tier->coreTable('settings_records');
        if (!$this->hasTable($table) || trim($value) === '') {
            return;
        }
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $conflictSql = $isSqlite
            ? 'ON CONFLICT(`setting_key`) DO UPDATE SET `setting_value` = excluded.`setting_value`'
            : 'ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)';

        $sql = "INSERT INTO `{$table}` (`setting_key`, `setting_value`, `value_type`, `is_system`, "
            . '`is_readonly`, `description`, `category`, `used_by`, `created_by`, `owner`) '
            . "VALUES (:k, :v, 'string', :sys, 0, :dsc, 'newsletter', 'WorkflowNewsletterSyncService', 1, 1) "
            . $conflictSql;

        $this->pdo->prepare($sql)->execute([
            ':k'   => $key,
            ':v'   => $value,
            ':sys' => $isSystem ? 1 : 0,
            ':dsc' => $desc,
        ]);
    }

    /** @return array{header: ?array<string, mixed>, values: list<array<string, mixed>>} */
    public function readPanelPicklistSnapshot(?AppTier $sourceTier = null): array
    {
        $tier = $sourceTier ?? AppTier::panel();
        $pkTable = $tier->coreTable('picklist_records');
        $valTable = $tier->coreTable('picklist_value_records');
        if (!$this->hasTable($pkTable) || !$this->hasTable($valTable)) {
            return ['header' => null, 'values' => []];
        }

        $hStmt = $this->pdo->prepare(
            "SELECT `name`, `label`, `description`, `is_active` FROM `{$pkTable}` WHERE `id` = :id LIMIT 1"
        );
        $hStmt->execute([':id' => self::CATEGORY_PICKLIST_ID]);
        $header = $hStmt->fetch(PDO::FETCH_ASSOC);

        $vStmt = $this->pdo->prepare(
            'SELECT `id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
            . '`is_default`, `is_editable`, `is_active` '
            . "FROM `{$valTable}` WHERE `picklist_id` = :pid ORDER BY `sort_order`, `id`"
        );
        $vStmt->execute([':pid' => self::CATEGORY_PICKLIST_ID]);
        /** @var list<array<string, mixed>> $values */
        $values = $vStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'header' => is_array($header) ? $header : null,
            'values' => $values,
        ];
    }

    /**
     * @param array<string, mixed>|null  $header
     * @param list<array<string, mixed>> $values
     */
    public function applyShopPicklistSync(?array $header, array $values): int
    {
        $shop = AppTier::shop();
        $pkTable = $shop->coreTable('picklist_records');
        $valTable = $shop->coreTable('picklist_value_records');
        if (!$this->hasTable($pkTable) || !$this->hasTable($valTable)) {
            return 0;
        }
        if ($header !== null) {
            $this->upsertShopPicklistHeader($pkTable, $header);
        }
        foreach ($values as $row) {
            $this->upsertShopPicklistValue($valTable, $row);
        }

        return count($values);
    }

    /** @param array<string, mixed> $header */
    private function upsertShopPicklistHeader(string $shopPk, array $header): void
    {
        $exists = $this->pdo->prepare("SELECT 1 FROM `{$shopPk}` WHERE `id` = :id LIMIT 1");
        $exists->execute([':id' => self::CATEGORY_PICKLIST_ID]);
        if ($exists->fetchColumn() !== false) {
            $this->pdo->prepare(
                "UPDATE `{$shopPk}` SET `label` = :lbl, `description` = :dsc, `is_active` = :act WHERE `id` = :id"
            )->execute([
                ':lbl' => (string) ($header['label'] ?? 'Newsletter Category'),
                ':dsc' => $header['description'] ?? null,
                ':act' => (int) ($header['is_active'] ?? 1),
                ':id'  => self::CATEGORY_PICKLIST_ID,
            ]);

            return;
        }
        $this->pdo->prepare(
            "INSERT INTO `{$shopPk}` (`id`, `module_id`, `name`, `label`, `description`, `is_active`, "
            . "`is_system`, `status`, `special_access`, `created_by`, `owner`) "
            . "VALUES (:id, 130, :nm, :lbl, :dsc, :act, 1, 'active', 1, 1, 1)"
        )->execute([
            ':id'  => self::CATEGORY_PICKLIST_ID,
            ':nm'  => (string) ($header['name'] ?? 'newsletter_category'),
            ':lbl' => (string) ($header['label'] ?? 'Newsletter Category'),
            ':dsc' => $header['description'] ?? null,
            ':act' => (int) ($header['is_active'] ?? 1),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function upsertShopPicklistValue(string $shopPkv, array $row): void
    {
        $valId = (int) ($row['id'] ?? 0);
        $code = trim((string) ($row['value'] ?? ''));
        if ($valId <= 0 || $code === '') {
            return;
        }
        $check = $this->pdo->prepare("SELECT 1 FROM `{$shopPkv}` WHERE `id` = :id LIMIT 1");
        $check->execute([':id' => $valId]);
        $params = [
            ':id'  => $valId,
            ':lbl' => (string) ($row['label'] ?? $code),
            ':srt' => (int) ($row['sort_order'] ?? 1),
            ':clr' => $row['color'] ?? null,
            ':ico' => $row['icon_class'] ?? 'bi bi-envelope',
            ':def' => (int) ($row['is_default'] ?? 0),
            ':act' => (int) ($row['is_active'] ?? 1),
        ];
        if ($check->fetchColumn() !== false) {
            $this->pdo->prepare(
                "UPDATE `{$shopPkv}` SET `label` = :lbl, `sort_order` = :srt, `color` = :clr, "
                . '`icon_class` = :ico, `is_default` = :def, `is_active` = :act WHERE `id` = :id'
            )->execute($params);

            return;
        }
        $this->pdo->prepare(
            "INSERT INTO `{$shopPkv}` (`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, "
            . '`color`, `icon_class`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`) '
            . 'VALUES (:id, :pid, :val, :sc, :lbl, :srt, :clr, :ico, :def, :edt, :act, 1, 1)'
        )->execute($params + [
            ':pid' => self::CATEGORY_PICKLIST_ID,
            ':val' => $code,
            ':sc'  => $row['short_code'] ?? strtoupper(substr($code, 0, 12)),
            ':edt' => (int) ($row['is_editable'] ?? 1),
        ]);
    }

    private function hasTable(string $table): bool
    {
        return SqlIdentifierValidator::isValid($table)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
    }
}
