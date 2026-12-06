<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persistence adapter reading and writing Shop product inquiry threads and CRM Inquiries records.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopInquirySyncRepository
{
    private const string SELECT_ID_PREFIX = 'SELECT `id` FROM `';

    public function __construct(
        PDO $pdo,
        private SqlShopSalesSyncSchemaInspector $schema,
    ) {
        unset($pdo);
    }

    private static function shopChatsTable(): string
    {
        return AppTier::shop()->moduleTable('product_chats');
    }

    private static function shopMessagesTable(): string
    {
        return AppTier::shop()->moduleTable('product_chat_messages');
    }

    private static function crmInquiriesTable(): string
    {
        return AppTier::crm()->moduleTable('inquiries');
    }

    private static function crmMessagesTable(): string
    {
        return AppTier::crm()->moduleTable('inquiry_messages');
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
            'customer_phone', 'source', 'is_public_faq', 'crm_inquiry_id', 'special_access',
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
            'message', 'is_public_faq', 'crm_message_id', 'sync_uuid', 'created_at',
        ];
        $cols = $this->intersectColumnSql(self::shopMessagesTable(), $wanted);
        $stmt = $this->schema->pdoForTable(self::shopMessagesTable())->prepare(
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
            'contact_id', 'company_id', 'product_id', 'service_id', 'opportunity_id', 'shop_inquiry_id',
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
        if (!$this->schema->hasColumn(self::crmInquiriesTable(), 'shop_inquiry_id')) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::crmInquiriesTable())->prepare(
            self::SELECT_ID_PREFIX . self::crmInquiriesTable() . '` WHERE `shop_inquiry_id` = :sid LIMIT 1'
        );
        $stmt->execute([':sid' => $shopChatId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    public function findShopChatIdByCrmId(int $crmInquiryId): ?int
    {
        if ($crmInquiryId <= 0 || !$this->canAccessShop()) {
            return null;
        }
        if (!$this->schema->hasColumn(self::shopChatsTable(), 'crm_inquiry_id')) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::shopChatsTable())->prepare(
            self::SELECT_ID_PREFIX . self::shopChatsTable() . '` WHERE `crm_inquiry_id` = :cid LIMIT 1'
        );
        $stmt->execute([':cid' => $crmInquiryId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    public function findCrmInquiryIdByMessageId(int $crmMessageId): ?int
    {
        if ($crmMessageId <= 0 || !$this->schema->tableExists(self::crmMessagesTable())) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::crmMessagesTable())->prepare(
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
        return $this->schema->upsertRow(self::shopChatsTable(), $data, $shopChatId);
    }

    /**
     * Inserts a Shop message into CRM if neither `shop_message_id` nor `sync_uuid` already exists.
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
            $syncUuid = 'shop-msg-' . $shopMsgId;
            $this->schema->upsertRow(self::shopMessagesTable(), ['sync_uuid' => $syncUuid], $shopMsgId);
        }

        $existingCrmMsgId = $this->findCrmMessageByShopOrUuid($shopMsgId, $syncUuid);
        if ($existingCrmMsgId !== null) {
            $this->schema->upsertRow(self::shopMessagesTable(), ['crm_message_id' => $existingCrmMsgId], $shopMsgId);
            return $existingCrmMsgId;
        }

        return $this->insertCrmInquiryMessage($crmInquiryId, $shopMsgId, $shopMsg, $syncUuid);
    }

    /** @param array<string, mixed> $shopMsg */
    private function insertCrmInquiryMessage(
        int $crmInquiryId,
        int $shopMsgId,
        array $shopMsg,
        string $syncUuid
    ): int {
        $crmMsgId = $this->schema->upsertRow(self::crmMessagesTable(), [
            'inquiry_id'           => $crmInquiryId,
            'sender_type'          => (string) ($shopMsg['sender_type'] ?? 'customer'),
            'sender_name'          => mb_substr((string) ($shopMsg['sender_name'] ?? 'Customer'), 0, 150),
            'sender_user_id'       => null,
            'message'              => (string) ($shopMsg['message'] ?? ''),
            'is_internal'          => 0,
            'is_read_by_customer'  => (string) ($shopMsg['sender_type'] ?? '') === 'customer' ? 1 : 0,
            'shop_message_id'      => $shopMsgId,
            'sync_uuid'            => $syncUuid,
            'created_at'           => (string) ($shopMsg['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);
        if ($crmMsgId > 0) {
            $this->schema->upsertRow(self::shopMessagesTable(), ['crm_message_id' => $crmMsgId], $shopMsgId);
        }

        return $crmMsgId;
    }

    /**
     * Loads public (non-internal) CRM messages and replicates missing rows back into Shop.
     *
     * @return int Number of newly replicated Shop messages.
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
            'message', 'is_internal', 'shop_message_id', 'sync_uuid', 'created_at',
        ];
        $cols = $this->intersectColumnSql(self::crmMessagesTable(), $wanted);
        $stmt = $this->schema->pdoForTable(self::crmMessagesTable())->prepare(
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
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopChatsTable(), 'crm_inquiry_id')) {
            return [];
        }
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->schema->pdoForTable(self::shopChatsTable())->query(
            self::SELECT_ID_PREFIX . self::shopChatsTable() . '`'
            . ' WHERE (`crm_inquiry_id` IS NULL OR `crm_inquiry_id` = 0)'
            . ' AND COALESCE(`special_access`, 1) = 1'
            . ' ORDER BY `id` ASC LIMIT ' . $safeLimit
        );

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /** @return list<int> */
    public function findLinkedCrmInquiryIds(int $limit = 50): array
    {
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopChatsTable(), 'crm_inquiry_id')) {
            return [];
        }
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->schema->pdoForTable(self::shopChatsTable())->query(
            'SELECT `crm_inquiry_id` FROM `' . self::shopChatsTable() . '`'
            . ' WHERE `crm_inquiry_id` IS NOT NULL AND `crm_inquiry_id` > 0'
            . ' GROUP BY `crm_inquiry_id` ORDER BY MAX(`id`) DESC LIMIT ' . $safeLimit
        );

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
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
            $syncUuid = 'crm-msg-' . $crmMsgId;
            $this->schema->upsertRow(self::crmMessagesTable(), ['sync_uuid' => $syncUuid], $crmMsgId);
        }

        $existingShopId = $this->findShopMessageByCrmOrUuid($crmMsgId, $syncUuid);
        if ($existingShopId !== null) {
            $this->schema->upsertRow(self::crmMessagesTable(), ['shop_message_id' => $existingShopId], $crmMsgId);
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
            'crm_message_id' => $crmMsgId,
            'sync_uuid'      => $syncUuid,
            'created_at'     => (string) ($crmMsg['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);
        if ($shopMsgId > 0) {
            $this->schema->upsertRow(self::crmMessagesTable(), ['shop_message_id' => $shopMsgId], $crmMsgId);
        }

        return $shopMsgId > 0;
    }

    private function findCrmMessageByShopOrUuid(int $shopMsgId, string $syncUuid): ?int
    {
        $stmt = $this->schema->pdoForTable(self::crmMessagesTable())->prepare(
            self::SELECT_ID_PREFIX . self::crmMessagesTable() . '`'
            . ' WHERE `shop_message_id` = :smid OR `sync_uuid` = :suuid LIMIT 1'
        );
        $stmt->execute([':smid' => $shopMsgId, ':suuid' => $syncUuid]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    private function findShopMessageByCrmOrUuid(int $crmMsgId, string $syncUuid): ?int
    {
        $stmt = $this->schema->pdoForTable(self::shopMessagesTable())->prepare(
            self::SELECT_ID_PREFIX . self::shopMessagesTable() . '`'
            . ' WHERE `crm_message_id` = :cmid OR `sync_uuid` = :suuid LIMIT 1'
        );
        $stmt->execute([':cmid' => $crmMsgId, ':suuid' => $syncUuid]);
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
        $stmt = $this->schema->pdoForTable($table)->prepare("SELECT {$cols} FROM `{$table}` WHERE {$where} LIMIT 1");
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
