<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Ecommerce\Cart\Domain\Repository\CmsCartIdentitySyncRepositoryInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO persistence repository for storefront cart identity binding and outbox readiness checks.
 */
final readonly class SqlCmsCartIdentitySyncRepository implements CmsCartIdentitySyncRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /** @return array<string, mixed> */
    public function resolveCustomerIdentityMetadata(int $userId): array
    {
        $tier = CmsTierContext::tier($this->tablePrefix);
        $usersTable = $tier->moduleTable('users');
        if ($this->pdo === null || $userId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $usersTable)) {
            return [];
        }

        $quotedUsers = SqlIdentifierValidator::quote($usersTable);
        $stmt = $this->pdo->prepare(
            "SELECT `email`, `first_name`, `last_name` FROM {$quotedUsers} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user)) {
            return [];
        }

        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $meta = [
            'user_id'             => $userId,
            'customer_email'      => $email !== '' ? mb_substr($email, 0, 191) : null,
            'customer_first_name' => self::nullableTrimmed($user['first_name'] ?? null, 100),
            'customer_last_name'  => self::nullableTrimmed($user['last_name'] ?? null, 100),
        ];

        $contactsTable = $tier->moduleTable('contacts');
        if ($email !== '' && SqlTableSchemaHelper::tableExists($this->pdo, $contactsTable)) {
            $this->hydrateVerifiedContactMeta($contactsTable, $email, $meta);
        }

        return $meta;
    }

    /** @param array<string, mixed> $fields */
    public function updateCartMetadata(int $cartId, array $fields): void
    {
        $cartTable = CmsTierContext::tier($this->tablePrefix)->moduleTable('cart');
        if (
            $this->pdo === null
            || $cartId <= 0
            || $fields === []
            || !SqlTableSchemaHelper::tableExists($this->pdo, $cartTable)
        ) {
            return;
        }

        $assignments = [];
        $params = [':id' => $cartId];
        foreach ($fields as $col => $value) {
            $safeCol = SqlIdentifierValidator::assertIdentifier($col);
            if (!SqlTableSchemaHelper::hasColumn($this->pdo, $cartTable, $safeCol)) {
                continue;
            }
            $param = ':' . $safeCol;
            $assignments[] = "`{$safeCol}` = {$param}";
            $params[$param] = $value;
        }

        if ($assignments === []) {
            return;
        }

        $quotedCart = SqlIdentifierValidator::quote($cartTable);
        $sql = "UPDATE {$quotedCart} SET " . implode(', ', $assignments) . ' WHERE `id` = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function hasCustomerEmail(int $cartId): bool
    {
        $cartTable = CmsTierContext::tier($this->tablePrefix)->moduleTable('cart');
        if ($this->pdo === null || $cartId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $cartTable)) {
            return false;
        }

        $quotedCart = SqlIdentifierValidator::quote($cartTable);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$quotedCart} WHERE `id` = :id "
            . "AND `customer_email` IS NOT NULL AND `customer_email` <> '' LIMIT 1"
        );
        $stmt->execute([':id' => $cartId]);

        return $stmt->fetchColumn() !== false;
    }

    public function isSyncOutboxReady(): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        return SqlTableSchemaHelper::tableExists(
            $this->pdo,
            CmsTierContext::tier($this->tablePrefix)->coreTable('sync_outbox')
        );
    }

    /** @param array<string, mixed> $meta */
    private function hydrateVerifiedContactMeta(string $contactsTable, string $email, array &$meta): void
    {
        if ($this->pdo === null) {
            return;
        }
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        $verCol = isset($ctCols['is_b2b_verified']) ? ', `is_b2b_verified`' : ', 1 AS `is_b2b_verified`';
        $quotedContacts = SqlIdentifierValidator::quote($contactsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `company_id`{$verCol} FROM {$quotedContacts} WHERE LOWER(`email`) = :email LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($contact)) {
            return;
        }

        $meta['contact_id'] = isset($contact['id']) ? (int) $contact['id'] : null;
        $meta['company_id'] = (!empty($contact['is_b2b_verified']) && isset($contact['company_id']))
            ? (int) $contact['company_id']
            : null;
    }

    private static function nullableTrimmed(mixed $value, int $maxLength): ?string
    {
        $str = trim((string) ($value ?? ''));

        return $str !== '' ? mb_substr($str, 0, $maxLength) : null;
    }
}
