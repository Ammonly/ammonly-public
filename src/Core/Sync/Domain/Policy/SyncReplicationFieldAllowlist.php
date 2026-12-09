<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Strict allowlist policy for cross-tier record replication (`SyncPayloadTransformer` & `DirectTierRecordReplicator`).
 *
 * Replaces denylist pass-through with per-module safe business & translated-FK field allowlists so peer
 * payloads can never inject access-control (`special_access`, `shared_with`, `profile_id`, `access_id`,
 * `is_superuser`, `owner`, `co_owners`), credential, or internal-only columns.
 */
final readonly class SyncReplicationFieldAllowlist
{
    /** @var list<string> Columns that a peer payload may never overwrite directly via field mappings. */
    private const array NEVER_PEER_WRITABLE_COLUMNS = [
        'id', 'created_at', 'updated_at', 'owner', 'owner_type', 'created_by', 'updated_by',
        'co_owners', 'shared_with', 'special_access', 'is_shared', 'is_superuser', 'profile_id', 'access_id',
        'role', 'structure_id', 'is_ai_agent', 'ai_integration_id', 'ai_visibility_scope',
        'password', 'password_hash', 'smtp_password', 'mfa_secret', 'mfa_recovery_codes',
        'backup_codes', 'session_token', 'recovery_token', 'activation_token', 'reset_token',
        'remember_token', 'csat_token', 'api_key', 'api_secret', 'access_token', 'refresh_token',
        'auth_token', 'secret_key', 'private_key', 'signing_key', 'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted', 'smime_private_key_encrypted', 'smime_passphrase_encrypted',
    ];

    /** @var list<string> Translated relational & polymorphic reference columns safe ONLY after ID-map translation. */
    private const array TRANSLATABLE_REFERENCE_COLUMNS = [
        'company_id', 'contact_id', 'contract_id', 'ticket_id', 'project_id', 'partner_id',
        'parent_id', 'related_party_ref', 'process_ref', 'subprocess_ref',
        'target_module', 'target_record_id',
    ];

    /** @var array<string, list<string>> Safe business columns per module when explicit field rows are absent. */
    private const array MODULE_SAFE_BUSINESS_COLUMNS = [
        'tickets' => [
            'ticket_no', 'ticket_number', 'subject', 'description', 'ticket_type', 'ticket_status',
            'category', 'priority', 'urgency', 'impact', 'channel', 'first_response_due',
            'first_response_at', 'resolution_due', 'resolved_at', 'sla_status', 'resolution_code',
            'resolution_comment', 'is_sync_enabled',
        ],
        'comments' => [
            'content', 'body', 'comment', 'author_name', 'is_internal', 'is_sync_enabled',
        ],
        'documents' => [
            'document_name', 'document_type', 'document_status', 'expiry_date', 'extension',
            'link_url', 'description', 'current_version', 'is_sync_enabled',
        ],
        'companies' => [
            'name', 'company_name', 'short_name', 'tax_identifier', 'vat_id', 'email', 'phone',
            'website', 'address_street', 'address_city', 'city', 'address_postal_code', 'postal_code',
            'address_country', 'is_helpdesk_enabled', 'helpdesk_client_status',
        ],
        'contacts' => [
            'first_name', 'last_name', 'formatted_name', 'email', 'phone', 'job_title',
            'address_city', 'address_country',
        ],
        'contracts' => [
            'contract_no', 'contract_number', 'contract_name', 'subject', 'contract_status',
            'sla_level', 'start_date', 'end_date', 'description',
        ],
        'work_time' => [
            'work_time_no', 'subject', 'work_time_type', 'event_type', 'start_date', 'end_date',
            'is_all_day', 'duration_hours', 'duration_minutes', 'description', 'is_sync_enabled',
        ],
        'emails' => [
            'subject', 'from_email', 'from_name', 'to_email', 'reply_to', 'body_html', 'body_text',
            'message_id', 'in_reply_to', 'email_status', 'direction', 'received_at',
            'has_attachments', 'is_sync_enabled',
        ],
        'sold_items' => [
            'sold_item_no', 'sold_item_name', 'item_type', 'identifier', 'quantity',
            'sold_date', 'expiry_date', 'description',
        ],
        'knowledge_base' => [
            'article_no', 'title', 'category', 'article_status', 'language_code', 'summary',
            'symptom_description', 'solution_content', 'published_at',
        ],
        'orders' => [
            'order_number', 'subject', 'subtotal', 'total_net', 'tax_total', 'total_tax',
            'grand_total', 'total_gross', 'currency', 'notes',
        ],
        'invoices' => [
            'invoice_number', 'subject', 'invoice_kind', 'invoice_status', 'buyer_entity_type',
            'issue_date', 'sale_date', 'payment_due_date', 'payment_status', 'currency',
            'subtotal', 'tax_total', 'grand_total', 'ksef_number', 'ksef_qr_verification_url',
        ],
        'inquiries' => [
            'inquiry_number', 'subject', 'description', 'message', 'priority',
        ],
        'carts' => [
            'cart_number', 'cart_status', 'currency', 'grand_total', 'total_gross',
        ],
        'reviews' => [
            'title', 'rating', 'author_name', 'content', 'pros', 'cons', 'seller_reply', 'seller_reply_at',
        ],
        'newsletter' => [
            'email', 'first_name', 'last_name', 'categories', 'source', 'language_code',
        ],
    ];

    /**
     * Filters an unmapped payload strictly through the module's safe business + translatable-FK allowlist.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function filterUnmappedPayload(string $moduleName, array $payload): array
    {
        $allowed = self::resolveAllowedColumnsForModule($moduleName);
        if ($allowed === []) {
            return [];
        }
        $allowedLookup = array_fill_keys($allowed, true);
        $filtered = [];
        foreach ($payload as $key => $val) {
            $lower = strtolower((string) $key);
            if (isset($allowedLookup[$lower]) && !in_array($lower, self::NEVER_PEER_WRITABLE_COLUMNS, true)) {
                $filtered[$key] = $val;
            }
        }

        return $filtered;
    }

    /**
     * Filters physical destination columns for `DirectTierRecordReplicator` through the module's allowlist.
     *
     * @param list<string>         $dstCols
     * @param array<string, mixed> $srcRow
     * @return list<string>
     */
    public static function filterDirectReplicationColumns(string $moduleName, array $dstCols, array $srcRow): array
    {
        $allowed = self::resolveAllowedColumnsForModule($moduleName);
        if ($allowed === []) {
            return [];
        }
        $allowedLookup = array_fill_keys($allowed, true);

        return array_values(array_filter(
            $dstCols,
            static fn(string $col): bool => array_key_exists($col, $srcRow)
                && isset($allowedLookup[strtolower($col)])
                && !in_array(strtolower($col), self::NEVER_PEER_WRITABLE_COLUMNS, true)
        ));
    }

    /**
     * Strips privilege, identity, and unauthorized reverse lifecycle columns even if present in DB field mappings.
     *
     * @param array<string, mixed> $transformed
     */
    public static function enforcePostMappingGuards(
        array &$transformed,
        string $sourceTier,
        string $targetTier,
    ): void {
        foreach (array_keys($transformed) as $col) {
            if (in_array(strtolower($col), self::NEVER_PEER_WRITABLE_COLUMNS, true)) {
                unset($transformed[$col]);
            }
        }
        $isExternalToControlOrCrm = in_array(strtolower($sourceTier), ['shop', 'helpdesk'], true)
            && in_array(strtolower($targetTier), ['crm', 'panel'], true);
        if ($isExternalToControlOrCrm) {
            unset($transformed['special_access'], $transformed['record_status'], $transformed['is_active']);
        }
    }

    /** @return list<string> */
    public static function resolveAllowedColumnsForModule(string $moduleName): array
    {
        $norm = strtolower(trim($moduleName));
        if (str_starts_with($norm, 'shop_')) {
            $norm = substr($norm, 5);
        }
        if ($norm === 'complaints') {
            $norm = 'tickets';
        }
        $business = self::MODULE_SAFE_BUSINESS_COLUMNS[$norm] ?? [];

        return $business === [] ? [] : [...$business, ...self::TRANSLATABLE_REFERENCE_COLUMNS];
    }
}
