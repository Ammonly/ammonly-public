<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Cohesive SQL helper for System-Plane Inquiry & Thread Message synchronization across `cms` and `workspace`.
 */
final readonly class SqlCommerceInquirySystemSyncHelper
{
    public function __construct(
        private PDO $pdo,
        private SqlCmsSalesSyncSchemaInspector $schema,
        private SqlCmsInquirySyncRepository $inquiryRepo,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function pullInquiries(bool $isCms, array $query): array
    {
        $id = isset($query['id']) && is_numeric($query['id']) ? (int) $query['id'] : 0;
        $msgId = isset($query['message_id']) && is_numeric($query['message_id']) ? (int) $query['message_id'] : 0;
        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));

        return $isCms
            ? $this->pullCmsInquiryData($id, $limit)
            : $this->pullWorkspaceInquiryData($id, $msgId, $limit);
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    public function mutateInquiries(bool $isCms, string $op, ?int $recordId, array $record, array $messages): array
    {
        return $isCms
            ? $this->mutateCmsInquiry($op, $recordId, $record, $messages)
            : $this->mutateWorkspaceInquiry($op, $recordId, $record, $messages);
    }

    /** @return array<string, mixed> */
    private function pullCmsInquiryData(int $id, int $limit): array
    {
        if ($id <= 0) {
            return ['ids' => $this->inquiryRepo->findUnsyncedShopChatIds($limit)];
        }
        $chat = $this->inquiryRepo->findShopChatById($id);
        if ($chat !== null && !empty($chat['product_id'])) {
            $chat['_product_sku'] = $this->lookupProductSku((int) $chat['product_id']);
        }

        return [
            'record'   => $chat,
            'messages' => $chat !== null ? $this->inquiryRepo->fetchShopChatMessages($id) : [],
        ];
    }

    /** @return array<string, mixed> */
    private function pullWorkspaceInquiryData(int $id, int $msgId, int $limit): array
    {
        if ($msgId > 0) {
            return ['inquiry_id' => $this->inquiryRepo->findCrmInquiryIdByMessageId($msgId)];
        }
        if ($id > 0) {
            return [
                'record'          => $this->inquiryRepo->findCrmInquiryById($id),
                'public_messages' => $this->fetchPublicWorkspaceInquiryMessages($id),
            ];
        }

        return ['ids' => $this->listActiveWorkspaceInquiryIds($limit)];
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    private function mutateCmsInquiry(string $op, ?int $recordId, array $record, array $messages): array
    {
        if ($recordId === null || $recordId <= 0) {
            return ['record_id' => 0, 'replicated_messages' => 0];
        }
        $replicated = $this->replicateInboundMessagesToCms($recordId, $messages);
        if ($replicated > 0 && !isset($record['last_message_at'])) {
            $record['last_message_at'] = gmdate('Y-m-d H:i:s');
        }
        $patch = $op === 'delete' ? ['special_access' => 3, 'status' => 'closed'] : $record;
        $this->inquiryRepo->updateShopChatHeader($recordId, $patch);

        return ['record_id' => $recordId, 'replicated_messages' => $replicated];
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    private function mutateWorkspaceInquiry(string $op, ?int $recordId, array $record, array $messages): array
    {
        if ($op === 'delete' && $recordId !== null) {
            return ['record_id' => $this->inquiryRepo->upsertCrmInquiryHeader(['special_access' => 3], $recordId)];
        }
        $targetId = $record !== []
            ? $this->inquiryRepo->upsertCrmInquiryHeader($record, $recordId)
            : ($recordId ?? 0);
        if ($targetId > 0) {
            foreach ($messages as $msg) {
                $this->inquiryRepo->syncShopMessageToCrm($targetId, $msg);
            }
        }

        return ['record_id' => $targetId];
    }

    /** @return list<array<string, mixed>> */
    private function fetchPublicWorkspaceInquiryMessages(int $crmInquiryId): array
    {
        $table = AppTier::workspace()->moduleTable('inquiry_messages');
        if ($crmInquiryId <= 0 || !$this->schema->tableExists($table)) {
            return [];
        }
        $wanted = [
            'id', 'inquiry_id', 'sender_type', 'sender_name',
            'message', 'is_internal', 'sync_uuid', 'created_at',
        ];
        $cols = array_values(array_intersect($wanted, $this->schema->getColumns($table)));
        if ($cols === []) {
            return [];
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $stmt = $this->pdo->prepare(
            "SELECT {$colSql} FROM `{$table}` WHERE `inquiry_id` = :iid AND COALESCE(`is_internal`, 0) = 0 "
            . 'ORDER BY `created_at` ASC, `id` ASC'
        );
        $stmt->execute([':iid' => $crmInquiryId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $msg) {
            $msgId = (int) ($msg['id'] ?? 0);
            if ($msgId > 0 && trim((string) ($msg['sync_uuid'] ?? '')) === '') {
                $msg['sync_uuid'] = 'ws-msg-' . $msgId;
                $this->schema->upsertRow($table, ['sync_uuid' => $msg['sync_uuid']], $msgId);
            }
            $rows[] = $msg;
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $messages */
    private function replicateInboundMessagesToCms(int $shopChatId, array $messages): int
    {
        $table = AppTier::cms()->moduleTable('product_chat_messages');
        if (!$this->schema->tableExists($table)) {
            return 0;
        }
        $replicated = 0;
        foreach ($messages as $msg) {
            $msgId = (int) ($msg['id'] ?? 0);
            $uuid = trim((string) ($msg['sync_uuid'] ?? ($msgId > 0 ? 'ws-msg-' . $msgId : '')));
            if ($uuid === '' || $this->messageUuidExists($table, $uuid)) {
                continue;
            }
            $senderType = strtolower((string) ($msg['sender_type'] ?? 'agent')) === 'customer' ? 'customer' : 'agent';
            $inserted = $this->schema->upsertRow($table, [
                'chat_id'        => $shopChatId,
                'sender_type'    => $senderType,
                'sender_name'    => mb_substr((string) ($msg['sender_name'] ?? 'Support'), 0, 128),
                'sender_user_id' => null,
                'message'        => (string) ($msg['message'] ?? ''),
                'is_public_faq'  => 0,
                'sync_uuid'      => $uuid,
                'created_at'     => (string) ($msg['created_at'] ?? gmdate('Y-m-d H:i:s')),
            ]);
            $replicated += $inserted > 0 ? 1 : 0;
        }

        return $replicated;
    }

    private function messageUuidExists(string $table, string $uuid): bool
    {
        if (!$this->schema->hasColumn($table, 'sync_uuid')) {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `sync_uuid` = :u LIMIT 1");
        $stmt->execute([':u' => $uuid]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return list<int> */
    private function listActiveWorkspaceInquiryIds(int $limit): array
    {
        $table = AppTier::workspace()->moduleTable('inquiries');
        if (!$this->schema->tableExists($table)) {
            return [];
        }
        $where = $this->schema->hasColumn($table, 'special_access') ? ' WHERE COALESCE(`special_access`, 1) = 1' : '';
        $stmt = $this->pdo->query("SELECT `id` FROM `{$table}`{$where} ORDER BY `id` DESC LIMIT {$limit}");

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    private function lookupProductSku(int $id): ?string
    {
        $table = AppTier::cms()->moduleTable('products');
        if ($id <= 0 || !$this->schema->tableExists($table) || !$this->schema->hasColumn($table, 'sku')) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `sku` FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $val = trim((string) ($stmt->fetchColumn() ?: ''));

        return $val !== '' ? $val : null;
    }
}
