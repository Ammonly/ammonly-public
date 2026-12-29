<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Deterministic security policy parsed from an AI Integration's `ai_hard_policy_json`.
 *
 * Enforced in PHP before any sub-request or proposal generation — never delegated to LLM obedience.
 * Read (`GET`) visibility mirrors the logged-in human user's Menu/CBAC permissions, while audit/log
 * and security-token modules remain strictly immutable (`POST`/`PUT`/`DELETE` forbidden).
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class AiHardPolicy
{
    /**
     * Modules completely hidden from AI prompt loops to prevent recursive prompt-injection
     * self-reads (`logs_ai_chat`) and password-reset token exposure (`user_password_resets`).
     */
    private const array ALWAYS_EXCLUDED_MODULES = [
        'logs_ai_chat',
        'user_password_resets',
    ];

    /**
     * Modules where AI may execute `GET` queries (when permitted by the human user's CBAC),
     * but MUST NEVER propose or execute state mutations (`POST`/`PUT`/`DELETE`).
     */
    private const array IMMUTABLE_READ_ONLY_MODULES = [
        'logs_auth',
        'logs_sessions',
        'logs_cron',
        'logs_api',
        'logs_audit_create',
        'logs_audit_read',
        'logs_audit_update',
        'logs_audit_delete',
        'logs_audit_actions',
        'logs_audit_guest',
        'mail_reputation_events',
        'sync_monitor',
        'ksef_sync_logs',
        'system_updates',
        'account_lockouts',
    ];

    /**
     * @param list<string> $allowedModules
     * @param list<string> $excludedModules
     */
    public function __construct(
        public bool $allowCreate,
        public bool $allowUpdate,
        public bool $allowDelete,
        public bool $allowSchemaBuilder,
        public string $confirmationMode = 'single_confirm',
        public array $allowedModules = [],
        public array $excludedModules = self::ALWAYS_EXCLUDED_MODULES,
        public bool $enableDuplicatePreflight = true,
        public bool $enableContextualFollowUps = true,
        public bool $enableProactivePostRead = true,
    ) {
    }

    public static function isImmutableReadOnlyModule(string $moduleName): bool
    {
        $clean = strtolower(trim($moduleName));

        return str_starts_with($clean, 'logs_')
            || in_array($clean, self::IMMUTABLE_READ_ONLY_MODULES, true);
    }

    public static function defaultsForTier(AppTier $currentTier): self
    {
        $isOperational = !$currentTier->hasCapability('cms');

        return new self(
            allowCreate: $isOperational,
            allowUpdate: $isOperational,
            allowDelete: false,
            allowSchemaBuilder: $currentTier->isControlPlane(),
            confirmationMode: 'single_confirm',
            allowedModules: [],
            excludedModules: self::ALWAYS_EXCLUDED_MODULES,
            enableDuplicatePreflight: true,
            enableContextualFollowUps: true,
            enableProactivePostRead: true
        );
    }

    public static function fromJson(?string $rawJson, AppTier $currentTier): self
    {
        $defaults = self::defaultsForTier($currentTier);
        if ($rawJson === null || trim($rawJson) === '') {
            return $defaults;
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        $mode = (string) ($decoded['confirmation_mode'] ?? $defaults->confirmationMode);
        if (!in_array($mode, ['single_confirm', 'double_confirm'], true)) {
            $mode = 'single_confirm';
        }

        $allowed = self::normalizeModuleList($decoded['allowed_modules'] ?? []);
        $excluded = array_values(array_unique([
            ...self::ALWAYS_EXCLUDED_MODULES,
            ...self::normalizeModuleList($decoded['excluded_modules'] ?? []),
        ]));

        return new self(
            allowCreate: array_key_exists('allow_create', $decoded)
                ? (bool) $decoded['allow_create'] : $defaults->allowCreate,
            allowUpdate: array_key_exists('allow_update', $decoded)
                ? (bool) $decoded['allow_update'] : $defaults->allowUpdate,
            allowDelete: array_key_exists('allow_delete', $decoded)
                ? (bool) $decoded['allow_delete'] : $defaults->allowDelete,
            allowSchemaBuilder: $currentTier->isControlPlane() && (array_key_exists('allow_schema_builder', $decoded)
                ? (bool) $decoded['allow_schema_builder'] : $defaults->allowSchemaBuilder),
            confirmationMode: $mode,
            allowedModules: $allowed,
            excludedModules: $excluded,
            enableDuplicatePreflight: array_key_exists('enable_duplicate_preflight', $decoded)
                ? (bool) $decoded['enable_duplicate_preflight'] : true,
            enableContextualFollowUps: array_key_exists('enable_contextual_follow_ups', $decoded)
                ? (bool) $decoded['enable_contextual_follow_ups'] : true,
            enableProactivePostRead: array_key_exists('enable_proactive_post_read', $decoded)
                ? (bool) $decoded['enable_proactive_post_read'] : true
        );
    }

    private const array WEB_CLIP_ALLOWED_MODULES = ['contacts', 'companies', 'opportunities', 'tickets'];

    public function withExternalWebClipFirewall(): self
    {
        $scopedAllowed = $this->allowedModules === []
            ? self::WEB_CLIP_ALLOWED_MODULES
            : array_values(array_intersect($this->allowedModules, self::WEB_CLIP_ALLOWED_MODULES));

        return new self(
            allowCreate: $this->allowCreate,
            allowUpdate: false,
            allowDelete: false,
            allowSchemaBuilder: false,
            confirmationMode: 'double_confirm',
            allowedModules: $scopedAllowed,
            excludedModules: $this->excludedModules,
            enableDuplicatePreflight: true,
            enableContextualFollowUps: $this->enableContextualFollowUps,
            enableProactivePostRead: false
        );
    }

    /**
     * Hardens active policy when user-uploaded files or pasted screenshots are present in the thread,
     * preserving permitted tier modules while blocking destructive `DELETE` and headless schema changes.
     */
    public function withUntrustedAttachmentFirewall(): self
    {
        return new self(
            allowCreate: $this->allowCreate,
            allowUpdate: $this->allowUpdate,
            allowDelete: false,
            allowSchemaBuilder: false,
            confirmationMode: 'double_confirm',
            allowedModules: $this->allowedModules,
            excludedModules: $this->excludedModules,
            enableDuplicatePreflight: true,
            enableContextualFollowUps: $this->enableContextualFollowUps,
            enableProactivePostRead: $this->enableProactivePostRead
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'allow_create'                 => $this->allowCreate,
            'allow_update'                 => $this->allowUpdate,
            'allow_delete'                 => $this->allowDelete,
            'allow_schema_builder'         => $this->allowSchemaBuilder,
            'confirmation_mode'            => $this->confirmationMode,
            'allowed_modules'              => $this->allowedModules,
            'excluded_modules'             => $this->excludedModules,
            'enable_duplicate_preflight'   => $this->enableDuplicatePreflight,
            'enable_contextual_follow_ups' => $this->enableContextualFollowUps,
            'enable_proactive_post_read'   => $this->enableProactivePostRead,
        ];
    }

    /** @return list<string> */
    private static function normalizeModuleList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $norm = strtolower(trim($item));
                if ($norm !== '' && preg_match('/^[a-z0-9_]+$/', $norm) === 1) {
                    $clean[] = $norm;
                }
            }
        }

        return array_values(array_unique($clean));
    }
}
