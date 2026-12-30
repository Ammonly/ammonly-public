<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\CmsInquirySyncRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persistence adapter reading and writing CMS product inquiry threads and Workspace Inquiries records.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsInquirySyncRepository implements CmsInquirySyncRepositoryInterface
{
    private const string SELECT_ID_PREFIX = 'SELECT `id` FROM `';

    public function __construct(
        PDO $pdo,
        private SqlCmsSalesSyncSchemaInspector $schema,
    ) {
        unset($pdo);
    }

    private static function shopChatsTable(): string
    {
        return AppTier::cms()->moduleTable('product_chats');
    }

    private static function shopMessagesTable(): string
    {
        return AppTier::cms()->moduleTable('product_chat_messages');
    }

    private static function crmInquiriesTable(): string
    {
        return AppTier::workspace()->moduleTable('inquiries');
    }

    private static function crmMessagesTable(): string
    {
        return AppTier::workspace()->moduleTable('inquiry_messages');
    }

    public function canAccessShop(): bool
    {
        return $this->schema->tableExists(self::shopChatsTable());
    }

    public function canAccessCrm(): bool
    {
        return $this->schema->tableExists(self::crmInquiriesTable());
    }

    /** @return array<string, mixed>|null */
    public function findShopChatById(int $chatId): ?array
    {
        if ($chatId <= 0 || !$this->canAccessShop()) {
            return null;
        }
        $wanted = [
            'id', 'inquiry_number', 'product_id', 'variant_id', 'customer_id', 'contact_id',
            'company_id', 'customer_first_name', 'customer_last_name', 'customer_email', 'customer_name',
            'customer_phone', 'source', 'is_public_faq', 'special_access',
            'subject', 'status', 'assigned_user_id', 'last_message_at', 'created_at', 'updated_at',
        ];

        return $this->fetchSingleRow(self::shopChatsTable(), $wanted, '`id` = :id', [':id' => $chatId]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchShopChatMessages(int $chatId): array
    {
        if ($chatId <= 0 || !$this->schema->tableExists(self::shopMessagesTable())) {
            return [];
        }
        $wanted = [
            'id', 'chat_id', 'sender_type', 'sender_name', 'sender_user_id',
            'message', 'is_public_faq', 'sync_uuid', 'created_at',
        ];
        $cols = $this->intersectColumnSql(self::shopMessagesTable(), $wanted);
        $stmt = $this->schema->getPdo()->prepare(
            "SELECT {$cols} FROM `" . self::shopMessagesTable() . '`'
            . ' WHERE `chat_id` = :cid ORDER BY `created_at` ASC, `id` ASC'
        );
        $stmt->execute([':cid' => $chatId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findCrmInquiryById(int $inquiryId): ?array
    {
        if ($inquiryId <= 0 || !$this->canAccessCrm()) {
            return null;
        }
        $wanted = [
            'id', 'inquiry_number', 'subject', 'inquiry_status', 'inquiry_source', 'inquiry_priority',
            'contact_id', 'company_id', 'product_id', 'service_id', 'opportunity_id',
            'requester_first_name', 'requester_last_name', 'requester_email', 'requester_phone',
            'question_body', 'public_answer', 'is_public_faq', 'first_response_at', 'resolved_at',
            'special_access', 'status', 'owner', 'created_by', 'created_at', 'updated_at',
        ];

        return $this->fetchSingleRow(self::crmInquiriesTable(), $wanted, '`id` = :id', [':id' => $inquiryId]);
    }

    public function findCrmInquiryIdByShopId(int $shopChatId): ?int
    {
        if ($shopChatId <= 0 || !$this->canAccessCrm()) {
            return null;
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->resolveTargetId('cms', 'cms_inquiries', $shopChatId, 'workspace', 'inquiries');
    }

    public function findShopChatIdByCrmId(int $crmInquiryId): ?int
    {
        if ($crmInquiryId <= 0 || !$this->canAccessShop()) {
            return null;
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->resolveTargetId('workspace', 'inquiries', $crmInquiryId, 'cms', 'cms_inquiries');
    }

    public function findCrmInquiryIdByMessageId(int $crmMessageId): ?int
    {
        if ($crmMessageId <= 0 || !$this->schema->tableExists(self::crmMessagesTable())) {
            return null;
        }
        $stmt = $this->schema->getPdo()->prepare(
            'SELECT `inquiry_id` FROM `' . self::crmMessagesTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $crmMessageId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /** @param array<string, mixed> $data */
    public function upsertCrmInquiryHeader(array $data, ?int $existingCrmId = null): int
    {
        return $this->schema->upsertRow(self::crmInquiriesTable(), $data, $existingCrmId);
    }

    /** @param array<string, mixed> $data */
    public function updateShopChatHeader(int $shopChatId, array $data): int
    {
        return $data !== [] ? $this->schema->upsertRow(self::shopChatsTable(), $data, $shopChatId) : $shopChatId;
    }

    /**
     * Inserts a CMS message into Workspace if `sync_uuid` does not already exist.
     *
     * @param array<string, mixed> $shopMsg
     */
    public function syncShopMessageToCrm(int $crmInquiryId, array $shopMsg): int
    {
        $shopMsgId = (int) ($shopMsg['id'] ?? 0);
        if ($crmInquiryId <= 0 || $shopMsgId <= 0 || !$this->schema->tableExists(self::crmMessagesTable())) {
            return 0;
        }

        $syncUuid = trim((string) ($shopMsg['sync_uuid'] ?? ''));
        if ($syncUuid === '') {
            $syncUuid = 'cms-msg-' . $shopMsgId;
            $this->schema->upsertRow(self::shopMessagesTable(), ['sync_uuid' => $syncUuid], $shopMsgId);
        }

        $existingCrmMsgId = $this->findMessageIdByUuid(self::crmMessagesTable(), $syncUuid);
        if ($existingCrmMsgId !== null) {
            return $existingCrmMsgId;
        }

        return $this->schema->upsertRow(self::crmMessagesTable(), [
            'inquiry_id'          => $crmInquiryId,
            'sender_type'         => (string) ($shopMsg['sender_type'] ?? 'customer'),
            'sender_name'         => mb_substr((string) ($shopMsg['sender_name'] ?? 'Customer'), 0, 150),
            'sender_user_id'      => null,
            'message'             => (string) ($shopMsg['message'] ?? ''),
            'is_internal'         => 0,
            'is_read_by_customer' => (string) ($shopMsg['sender_type'] ?? '') === 'customer' ? 1 : 0,
            'sync_uuid'           => $syncUuid,
            'created_at'          => (string) ($shopMsg['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);
    }

    /**
     * Loads public (non-internal) Workspace messages and replicates missing rows back into CMS.
     *
     * @return int Number of newly replicated CMS messages.
     */
    public function syncPublicCrmMessagesToShop(int $crmInquiryId, int $shopChatId): int
    {
        if (
            $crmInquiryId <= 0 || $shopChatId <= 0
            || !$this->schema->tableExists(self::crmMessagesTable())
            || !$this->schema->tableExists(self::shopMessagesTable())
        ) {
            return 0;
        }

        $wanted = [
            'id', 'inquiry_id', 'sender_type', 'sender_name', 'sender_user_id',
            'message', 'is_internal', 'sync_uuid', 'created_at',
        ];
        $cols = $this->intersectColumnSql(self::crmMessagesTable(), $wanted);
        $stmt = $this->schema->getPdo()->prepare(
            "SELECT {$cols} FROM `" . self::crmMessagesTable() . '`'
            . ' WHERE `inquiry_id` = :iid AND COALESCE(`is_internal`, 0) = 0 ORDER BY `created_at` ASC, `id` ASC'
        );
        $stmt->execute([':iid' => $crmInquiryId]);

        $replicated = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $msg) {
            if ($this->replicateSingleCrmMessageToShop($shopChatId, $msg)) {
                $replicated++;
            }
        }

        return $replicated;
    }

    /** @return list<int> */
    public function findUnsyncedShopChatIds(int $limit = 50): array
    {
        if (!$this->canAccessShop()) {
            return [];
        }
        $table = self::shopChatsTable();
        $conds = ['COALESCE(`special_access`, 1) = 1'];
        $map = (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->buildUnmappedSourceClause("`{$table}`.`id`", 'cms', 'cms_inquiries', 'workspace', 'inquiries');
        if ($map !== null) {
            $conds[] = $map['sql'];
        }
        $stmt = $this->schema->getPdo()->prepare(
            self::SELECT_ID_PREFIX . $table . '` WHERE ' . implode(' AND ', $conds)
            . ' ORDER BY `id` ASC LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute($map['params'] ?? []);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> */
    public function findLinkedCrmInquiryIds(int $limit = 50): array
    {
        if (!$this->canAccessShop()) {
            return [];
        }

        return (new SqlSyncIdentityMapRepository($this->schema->getPdo()))
            ->findLinkedTargetIds('cms', 'cms_inquiries', 'workspace', 'inquiries', max(1, min(200, $limit)));
    }

    public function resolveRemoteCrmParty(array $shopChat, string $firstName, string $lastName): ?array
    {
        unset($shopChat, $firstName, $lastName);

        return null;
    }

    public function resolveRemoteCrmProductId(?int $shopProductId, ?string $productSku = null): ?int
    {
        unset($shopProductId, $productSku);

        return null;
    }

    /** @param array<string, mixed> $crmMsg */
    private function replicateSingleCrmMessageToShop(int $shopChatId, array $crmMsg): bool
    {
        $crmMsgId = (int) ($crmMsg['id'] ?? 0);
        if ($crmMsgId <= 0) {
            return false;
        }
        $syncUuid = trim((string) ($crmMsg['sync_uuid'] ?? ''));
        if ($syncUuid === '') {
            $syncUuid = 'ws-msg-' . $crmMsgId;
            $this->schema->upsertRow(self::crmMessagesTable(), ['sync_uuid' => $syncUuid], $crmMsgId);
        }

        if ($this->findMessageIdByUuid(self::shopMessagesTable(), $syncUuid) !== null) {
            return false;
        }

        $senderType = strtolower((string) ($crmMsg['sender_type'] ?? 'agent')) === 'customer' ? 'customer' : 'agent';
        $shopMsgId = $this->schema->upsertRow(self::shopMessagesTable(), [
            'chat_id'        => $shopChatId,
            'sender_type'    => $senderType,
            'sender_name'    => mb_substr((string) ($crmMsg['sender_name'] ?? 'Support'), 0, 128),
            'sender_user_id' => null,
            'message'        => (string) ($crmMsg['message'] ?? ''),
            'is_public_faq'  => 0,
            'sync_uuid'      => $syncUuid,
            'created_at'     => (string) ($crmMsg['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);

        return $shopMsgId > 0;
    }

    private function findMessageIdByUuid(string $table, string $syncUuid): ?int
    {
        if ($syncUuid === '' || !$this->schema->hasColumn($table, 'sync_uuid')) {
            return null;
        }
        $stmt = $this->schema->getPdo()->prepare(
            self::SELECT_ID_PREFIX . $table . '` WHERE `sync_uuid` = :suuid LIMIT 1'
        );
        $stmt->execute([':suuid' => $syncUuid]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /**
     * @param list<string>         $wanted
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchSingleRow(string $table, array $wanted, string $where, array $params): ?array
    {
        $cols = $this->intersectColumnSql($table, $wanted);
        if ($cols === '') {
            return null;
        }
        $stmt = $this->schema->getPdo()->prepare("SELECT {$cols} FROM `{$table}` WHERE {$where} LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $wanted */
    private function intersectColumnSql(string $table, array $wanted): string
    {
        $existing = array_values(array_intersect($wanted, $this->schema->getColumns($table)));

        return implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $existing));
    }
}
