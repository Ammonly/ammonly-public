<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Pure domain builder transforming Shop product inquiry threads into CRM Inquiries payloads and statuses
 * using declarative `#1061 sync_profiles` `picklist_map` rules and `#34 system_prefixes`.
 */
final readonly class CmsInquiryWorkspacePayloadBuilder
{
    private DeclarativeSyncCatalogReaderInterface $catalogReader;

    public function __construct(
        ?DeclarativeSyncCatalogReaderInterface $catalogReader = null,
    ) {
        $this->catalogReader = $catalogReader ?? new BootstrapSyncCatalogDefaults();
    }

    /**
     * @param array<string, mixed>                                        $shopChat
     * @param list<array<string, mixed>>                                  $messages
     * @param array{company_id: ?int, contact_id: ?int, product_id: ?int} $crmEntityIds
     * @param array<string, mixed>|null                                   $existingCrm
     * @return array<string, mixed>
     */
    public function buildHeaderPayload(
        array $shopChat,
        int $shopChatId,
        array $messages,
        array $crmEntityIds,
        int $ownerId,
        ?array $existingCrm,
    ): array {
        $meta = $this->catalogReader->readModuleMetadata('workspace', 'cms', 'inquiries', 'cms_inquiries');
        $firstCustomerMsg = $this->extractFirstMessageByType($messages, 'customer');
        $lastAgentMsg = $this->extractLastMessageByType($messages, 'agent');
        $shopNumber = trim((string) ($shopChat['inquiry_number'] ?? ''));
        $number = $shopNumber !== '' ? $shopNumber : $this->catalogReader->formatInquiryFallbackNumber($shopChatId);
        [$first, $last] = $this->resolveNames($shopChat);
        $rawSubject = trim((string) ($shopChat['subject'] ?? ''));
        $subject = mb_substr($rawSubject !== '' ? $rawSubject : ('Inquiry ' . $number), 0, 255);
        $normEmail = mb_strtolower(trim((string) ($shopChat['customer_email'] ?? '')));
        $defaultSource = self::normalizeWorkspaceInquirySource((string) ($meta['default_source'] ?? 'shop_pdp'));
        $defaultPriority = (string) ($meta['default_priority'] ?? 'medium');
        $rawSource = (string) ($existingCrm['inquiry_source'] ?? ($shopChat['source'] ?? $defaultSource));
        $resolvedSource = self::normalizeWorkspaceInquirySource($rawSource, $defaultSource);

        return [
            'inquiry_number'       => (string) ($existingCrm['inquiry_number'] ?? $number),
            'subject'              => $subject,
            'inquiry_status'       => $this->mapShopStatusToCrm($shopChat, $existingCrm, $messages, $meta),
            'inquiry_source'       => $resolvedSource,
            'inquiry_priority'     => (string) ($existingCrm['inquiry_priority'] ?? $defaultPriority),
            'contact_id'           => $crmEntityIds['contact_id'] ?? ($existingCrm['contact_id'] ?? null),
            'company_id'           => $crmEntityIds['company_id'] ?? ($existingCrm['company_id'] ?? null),
            'product_id'           => $crmEntityIds['product_id'] ?? ($existingCrm['product_id'] ?? null),
            'requester_first_name' => $first,
            'requester_last_name'  => $last,
            'requester_email'      => $normEmail,
            'requester_phone'      => $shopChat['customer_phone'] ?? null,
            'question_body'        => (string) ($existingCrm['question_body'] ?? ($firstCustomerMsg ?: $subject)),
            'public_answer'        => $existingCrm['public_answer'] ?? ($lastAgentMsg !== '' ? $lastAgentMsg : null),
            'is_public_faq'        => (int) ($existingCrm['is_public_faq'] ?? ($shopChat['is_public_faq'] ?? 0)),
            'special_access'       => (int) ($shopChat['special_access'] ?? 1),
            'status'               => 'active',
            'owner'                => (int) ($existingCrm['owner'] ?? $ownerId),
            'owner_type'           => 'user',
            'created_by'           => (int) ($existingCrm['created_by'] ?? $ownerId),
        ];
    }

    /**
     * @param array<string, mixed> $shopChat
     * @return array{0: string, 1: string}
     */
    public function resolveNames(array $shopChat): array
    {
        $first = trim((string) ($shopChat['customer_first_name'] ?? ''));
        $last = trim((string) ($shopChat['customer_last_name'] ?? ''));
        if ($first !== '' || $last !== '') {
            return [$first, $last];
        }
        $parts = preg_split('/\s+/', trim((string) ($shopChat['customer_name'] ?? ''))) ?: [];

        return [(string) ($parts[0] ?? ''), implode(' ', array_slice($parts, 1))];
    }

    public function mapCrmStatusToShop(string $crmStatus): string
    {
        $map = $this->catalogReader->readPicklistMap(
            'workspace',
            'cms',
            'inquiries',
            'inquiry_status',
            'source_to_target',
            'cms_inquiries'
        );
        $clean = strtolower(trim($crmStatus));

        return (string) ($map[$clean] ?? 'open');
    }

    /**
     * @param array<string, mixed>       $shopChat
     * @param array<string, mixed>|null  $existingCrm
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $meta
     */
    private function mapShopStatusToCrm(
        array $shopChat,
        ?array $existingCrm,
        array $messages,
        array $meta
    ): string {
        $map = $this->catalogReader->readPicklistMap(
            'workspace',
            'cms',
            'inquiries',
            'inquiry_status',
            'target_to_source',
            'cms_inquiries'
        );
        $shopStatus = strtolower((string) ($shopChat['status'] ?? 'open'));
        if ($shopStatus !== 'open' && isset($map[$shopStatus])) {
            return (string) $map[$shopStatus];
        }

        $defaultNew = (string) (
            $map['open'] ?? ($meta['default_workspace_status'] ?? ($meta['default_crm_status'] ?? 'new'))
        );
        $crmStatus = strtolower((string) ($existingCrm['inquiry_status'] ?? $defaultNew));
        $lastMsg = $messages !== [] ? $messages[array_key_last($messages)] : null;
        $lastSender = $lastMsg !== null ? strtolower((string) ($lastMsg['sender_type'] ?? '')) : '';
        $rawReopenFrom = $meta['customer_reopen_from'] ?? ($meta['reopen_on_customer_reply_from'] ?? null);
        $reopenFrom = is_array($rawReopenFrom)
            ? array_map('strval', $rawReopenFrom)
            : ['waiting_customer', 'answered'];
        if ($lastSender === 'customer' && in_array($crmStatus, $reopenFrom, true)) {
            return (string) ($meta['customer_reopen_to'] ?? ($meta['reopen_target_status'] ?? 'in_progress'));
        }

        return $existingCrm !== null ? $crmStatus : $defaultNew;
    }

    public static function normalizeWorkspaceInquirySource(string $raw, string $fallback = 'shop_pdp'): string
    {
        return match (strtolower(trim($raw))) {
            'shop_pdp', 'cms_pdp', 'pdp', 'product_chat'                       => 'shop_pdp',
            'shop_portal', 'cms_portal', 'portal', 'customer_portal'           => 'shop_portal',
            'shop_b2b_lead', 'cms_b2b_lead', 'b2b_lead', 'contact_form'        => 'shop_b2b_lead',
            'manual', 'email', 'phone'                                         => strtolower(trim($raw)),
            default                                                            => $fallback,
        };
    }

    /** @param list<array<string, mixed>> $messages */
    private function extractFirstMessageByType(array $messages, string $type): string
    {
        foreach ($messages as $m) {
            if (strtolower((string) ($m['sender_type'] ?? '')) === $type) {
                return (string) ($m['message'] ?? '');
            }
        }

        return (string) ($messages[0]['message'] ?? '');
    }

    /** @param list<array<string, mixed>> $messages */
    private function extractLastMessageByType(array $messages, string $type): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (strtolower((string) ($messages[$i]['sender_type'] ?? '')) === $type) {
                return (string) ($messages[$i]['message'] ?? '');
            }
        }

        return '';
    }
}
