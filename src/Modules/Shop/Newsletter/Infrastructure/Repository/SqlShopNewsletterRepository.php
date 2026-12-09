<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Newsletter\Domain\Repository\ShopNewsletterRepositoryInterface;
use PDO;
use PDOException;

/**
 * MariaDB / SQLite repository for independent Storefront Newsletter tables (`s_*` only).
 *
 * @package App\Modules\Shop\Newsletter\Infrastructure\Repository
 */
final readonly class SqlShopNewsletterRepository implements ShopNewsletterRepositoryInterface
{
    public const int NEWSLETTER_CATEGORY_PICKLIST_ID = 221;
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';

    private const array ALLOWED_UPDATE_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'categories',
        'pending_categories',
        'category_states_json',
        'status',
        'source',
        'language_code',
        'consent_version',
        'subscribed_at',
        'confirmed_at',
        'unsubscribed_at',
        'last_verification_sent_at',
        'special_access',
        'updated_at',
    ];

    private const array DEFAULT_CATEGORIES = [
        'shop_news' => [
            'code'       => 'shop_news',
            'label'      => 'Notify me about store news',
            'is_default' => true,
            'icon_class' => 'bi bi-megaphone',
        ],
        'shop_promotions' => [
            'code'       => 'shop_promotions',
            'label'      => 'Promotions, special offers and discount codes',
            'is_default' => false,
            'icon_class' => 'bi bi-tag',
        ],
        'product_updates' => [
            'code'       => 'product_updates',
            'label'      => 'Product launches and technical updates',
            'is_default' => false,
            'icon_class' => 'bi bi-box-seam',
        ],
        'b2b_partner' => [
            'code'       => 'b2b_partner',
            'label'      => 'Commercial updates for B2B companies and partners',
            'is_default' => false,
            'icon_class' => 'bi bi-building',
        ],
        'company_blog' => [
            'code'       => 'company_blog',
            'label'      => 'Company newsletter and knowledge base',
            'is_default' => false,
            'icon_class' => 'bi bi-journal-richtext',
        ],
    ];

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $shopPrefix = AppTier::shop()->prefix();
        $clean = $tablePrefix !== null ? rtrim(trim($tablePrefix), '_') : '';
        $this->prefix = ($clean !== '' && SqlIdentifierValidator::isValid($clean)) ? $clean . '_' : $shopPrefix;
    }

    public function findByEmail(string $email): ?array
    {
        $table = $this->prefix . 'mod_newsletter_subscriptions';
        $cols = $this->subscriptionColumns();
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `email` = :email LIMIT 1");
        $stmt->execute([':email' => strtolower(trim($email))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $table = $this->prefix . 'mod_newsletter_subscriptions';
        $cols = $this->subscriptionColumns();
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertSubscription(array $data): int
    {
        $table = $this->prefix . 'mod_newsletter_subscriptions';
        $now = (string) ($data['created_at'] ?? gmdate(self::TS_FORMAT));
        $sql = "INSERT INTO `{$table}` "
            . '(`email`, `first_name`, `last_name`, `categories`, `pending_categories`, `category_states_json`, '
            . '`status`, `source`, `language_code`, `consent_version`, `subscribed_at`, `confirmed_at`, '
            . '`unsubscribed_at`, `last_verification_sent_at`, `special_access`, `created_at`, `updated_at`, '
            . '`created_by`, `owner`) '
            . 'VALUES (:email, :first_name, :last_name, :categories, :pending_categories, :category_states_json, '
            . ':status, :source, :language_code, :consent_version, :subscribed_at, :confirmed_at, '
            . ':unsubscribed_at, :last_verification_sent_at, :special_access, :created_at, :updated_at, 1, 1)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':email'                     => strtolower(trim((string) ($data['email'] ?? ''))),
            ':first_name'                => (string) ($data['first_name'] ?? ''),
            ':last_name'                 => $data['last_name'] ?? null,
            ':categories'                => $this->encodeJson($data['categories'] ?? []),
            ':pending_categories'        => $this->encodeJson($data['pending_categories'] ?? []),
            ':category_states_json'      => $this->encodeJson($data['category_states_json'] ?? []),
            ':status'                    => (string) ($data['status'] ?? 'pending_confirmation'),
            ':source'                    => (string) ($data['source'] ?? 'shop_footer'),
            ':language_code'             => (string) ($data['language_code'] ?? 'en'),
            ':consent_version'           => $data['consent_version'] ?? null,
            ':subscribed_at'             => $data['subscribed_at'] ?? $now,
            ':confirmed_at'              => $data['confirmed_at'] ?? null,
            ':unsubscribed_at'           => $data['unsubscribed_at'] ?? null,
            ':last_verification_sent_at' => $data['last_verification_sent_at'] ?? null,
            ':special_access'            => (int) ($data['special_access'] ?? 1),
            ':created_at'                => $now,
            ':updated_at'                => (string) ($data['updated_at'] ?? $now),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateSubscription(int $id, array $fields): void
    {
        if ($id <= 0 || $fields === []) {
            return;
        }
        $fields['updated_at'] ??= gmdate(self::TS_FORMAT);
        $sets = [];
        $params = [':id' => $id];

        foreach ($fields as $col => $value) {
            if (!in_array($col, self::ALLOWED_UPDATE_COLUMNS, true)) {
                continue;
            }
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = is_array($value) ? $this->encodeJson($value) : $value;
        }

        if ($sets === []) {
            return;
        }

        $table = $this->prefix . 'mod_newsletter_subscriptions';
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function revokeActiveTokens(int $subscriptionId, string $purpose, string $revokedAt): void
    {
        $table = $this->prefix . 'mod_newsletter_tokens';
        $sql = "UPDATE `{$table}` SET `revoked_at` = :revoked_at "
            . 'WHERE `subscription_id` = :sub_id AND `purpose` = :purpose '
            . 'AND `used_at` IS NULL AND `revoked_at` IS NULL';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':revoked_at' => $revokedAt,
            ':sub_id'     => $subscriptionId,
            ':purpose'    => $purpose,
        ]);
    }

    public function createToken(
        int $subscriptionId,
        string $purpose,
        string $tokenHash,
        array $categories,
        string $expiresAt,
        array $metadata = []
    ): int {
        $table = $this->prefix . 'mod_newsletter_tokens';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $hasMeta = isset($cols['metadata_json']);
        $sql = $hasMeta
            ? "INSERT INTO `{$table}` (`subscription_id`, `purpose`, `token_hash`, `categories_json`, "
                . '`metadata_json`, `expires_at`, `created_at`) '
                . 'VALUES (:sub_id, :purpose, :token_hash, :categories_json, :meta, :expires_at, :created_at)'
            : "INSERT INTO `{$table}` (`subscription_id`, `purpose`, `token_hash`, `categories_json`, "
                . '`expires_at`, `created_at`) '
                . 'VALUES (:sub_id, :purpose, :token_hash, :categories_json, :expires_at, :created_at)';
        $params = [
            ':sub_id'          => $subscriptionId,
            ':purpose'         => $purpose,
            ':token_hash'      => $tokenHash,
            ':categories_json' => $this->encodeJson(array_values($categories)),
            ':expires_at'      => $expiresAt,
            ':created_at'      => gmdate(self::TS_FORMAT),
        ];
        if ($hasMeta) {
            $params[':meta'] = $metadata !== [] ? $this->encodeJson($metadata) : null;
        }
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function countOpenTokens(int $subscriptionId, string $purpose, string $now): int
    {
        $table = $this->prefix . 'mod_newsletter_tokens';
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$table}` WHERE `subscription_id` = :sub_id AND `purpose` = :purpose "
            . 'AND `used_at` IS NULL AND `revoked_at` IS NULL AND `expires_at` > :now'
        );
        $stmt->execute([':sub_id' => $subscriptionId, ':purpose' => $purpose, ':now' => $now]);

        return (int) $stmt->fetchColumn();
    }

    public function findTokenByHash(string $tokenHash, string $purpose): ?array
    {
        $tokTable = $this->prefix . 'mod_newsletter_tokens';
        $subTable = $this->prefix . 'mod_newsletter_subscriptions';
        $tokCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tokTable);
        $metaSel = isset($tokCols['metadata_json']) ? 't.`metadata_json`, ' : 'NULL AS `metadata_json`, ';
        $sql = 'SELECT t.`id` AS `token_id`, t.`subscription_id`, t.`purpose`, t.`token_hash`, '
            . 't.`categories_json`, ' . $metaSel . 't.`expires_at`, t.`used_at`, t.`revoked_at`, '
            . 's.`email`, s.`first_name`, s.`last_name`, s.`categories`, s.`pending_categories`, '
            . 's.`category_states_json`, s.`status`, s.`language_code`, s.`consent_version` '
            . "FROM `{$tokTable}` t "
            . "INNER JOIN `{$subTable}` s ON s.`id` = t.`subscription_id` "
            . 'WHERE t.`token_hash` = :token_hash AND t.`purpose` = :purpose AND s.`special_access` = 1 '
            . 'LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':token_hash' => $tokenHash,
            ':purpose'    => $purpose,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markTokenUsed(int $tokenId, string $usedAt): bool
    {
        $table = $this->prefix . 'mod_newsletter_tokens';
        $sql = "UPDATE `{$table}` SET `used_at` = :used_at "
            . 'WHERE `id` = :id AND `used_at` IS NULL AND `revoked_at` IS NULL';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':used_at' => $usedAt,
            ':id'      => $tokenId,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function appendConsentLog(array $entry): void
    {
        $table = $this->prefix . 'mod_newsletter_consent_logs';
        $sql = "INSERT INTO `{$table}` "
            . '(`subscription_id`, `email_hash`, `category_code`, `action`, `source`, '
            . '`consent_label_snapshot`, `consent_version`, `ip_hash`, `created_at`) '
            . 'VALUES (:sub_id, :email_hash, :category_code, :action, :source, '
            . ':label_snapshot, :consent_version, :ip_hash, :created_at)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':sub_id'          => $entry['subscription_id'],
            ':email_hash'      => $entry['email_hash'],
            ':category_code'   => $entry['category_code'],
            ':action'          => $entry['action'],
            ':source'          => $entry['source'],
            ':label_snapshot'  => $entry['consent_label_snapshot'] ?? null,
            ':consent_version' => $entry['consent_version'] ?? null,
            ':ip_hash'         => $entry['ip_hash'] ?? null,
            ':created_at'      => $entry['created_at'] ?? gmdate(self::TS_FORMAT),
        ]);
    }

    public function fetchActiveCategories(): array
    {
        $valTable = $this->prefix . 'core_picklist_value_records';
        try {
            $sql = 'SELECT `value`, `label`, `is_default`, `icon_class` '
                . "FROM `{$valTable}` "
                . 'WHERE `picklist_id` = :pid AND `is_active` = 1 AND `is_pending_delete` = 0 '
                . 'ORDER BY `sort_order` ASC, `id` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':pid' => self::NEWSLETTER_CATEGORY_PICKLIST_ID]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return self::DEFAULT_CATEGORIES;
        }

        $catalog = [];
        foreach ($rows as $row) {
            $code = strtolower(trim((string) ($row['value'] ?? '')));
            if ($code === '') {
                continue;
            }
            $catalog[$code] = [
                'code'       => $code,
                'label'      => (string) ($row['label'] ?? $code),
                'is_default' => ((int) ($row['is_default'] ?? 0)) === 1,
                'icon_class' => (string) ($row['icon_class'] ?? 'bi bi-envelope'),
            ];
        }

        return $catalog !== [] ? $catalog : self::DEFAULT_CATEGORIES;
    }

    private function subscriptionColumns(): string
    {
        return '`id`, `email`, `first_name`, `last_name`, `categories`, `pending_categories`, '
            . '`category_states_json`, `status`, `source`, `language_code`, `consent_version`, '
            . '`subscribed_at`, `confirmed_at`, `unsubscribed_at`, `last_verification_sent_at`, '
            . '`special_access`, `created_at`, `updated_at`';
    }

    private function encodeJson(mixed $value): string
    {
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }
}
