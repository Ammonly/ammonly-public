<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for bidirectional CMS product inquiry <-> Workspace Inquiries synchronization.
 */
interface CmsInquirySyncRepositoryInterface
{
    public function canAccessShop(): bool;

    public function canAccessCrm(): bool;

    /** @return array<string, mixed>|null */
    public function findShopChatById(int $chatId): ?array;

    /** @return list<array<string, mixed>> */
    public function fetchShopChatMessages(int $chatId): array;

    /** @return array<string, mixed>|null */
    public function findCrmInquiryById(int $inquiryId): ?array;

    public function findCrmInquiryIdByShopId(int $shopChatId): ?int;

    public function findShopChatIdByCrmId(int $crmInquiryId): ?int;

    public function findCrmInquiryIdByMessageId(int $crmMessageId): ?int;

    /** @param array<string, mixed> $data */
    public function upsertCrmInquiryHeader(array $data, ?int $existingCrmId = null): int;

    /** @param array<string, mixed> $data */
    public function updateShopChatHeader(int $shopChatId, array $data): int;

    /** @param array<string, mixed> $shopMsg */
    public function syncShopMessageToCrm(int $crmInquiryId, array $shopMsg): int;

    public function syncPublicCrmMessagesToShop(int $crmInquiryId, int $shopChatId): int;

    /** @return list<int> */
    public function findUnsyncedShopChatIds(int $limit = 50): array;

    /** @return list<int> */
    public function findLinkedCrmInquiryIds(int $limit = 50): array;

    /**
     * Resolves Workspace company & contact IDs remotely when Workspace SQL tables are not local.
     *
     * @param array<string, mixed> $shopChat
     * @return array{workspace_company_id: ?int, workspace_contact_id: ?int}|null
     */
    public function resolveRemoteCrmParty(array $shopChat, string $firstName, string $lastName): ?array;

    /**
     * Resolves Workspace product ID remotely by SKU when catalog tables are not local.
     */
    public function resolveRemoteCrmProductId(?int $shopProductId, ?string $productSku = null): ?int;
}
