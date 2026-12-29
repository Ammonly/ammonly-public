<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Normalizes Contact, Campaign, and Newsletter event payloads before persistence.
 *
 * Ensures empty optional unique columns (`contacts.email`, `campaigns.public_name`) normalize to `null`
 * rather than `''` so MariaDB unique indexes allow multiple unpopulated rows while enforcing strict
 * uniqueness on populated values, and populates immutable event defaults (`event_uuid`, `occurred_at`,
 * `requested_action`, `ip_address`) for Newsletter event ledgers.
 */
final class MarketingRecordPayloadNormalizer
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    public static function normalizeForCreate(
        ModuleMetadata $module,
        array &$data,
        array $input = [],
        ?PermissionContext $context = null,
    ): void {
        if ($module->isContactModule()) {
            self::normalizeContactEmails($data);

            return;
        }
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'marketing_campaign')) {
            self::normalizeCampaignPublicName($data);

            return;
        }
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'newsletter_event_ledger')) {
            self::normalizeNewsletterEventCreate($module->name, $data, $input, $context);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function normalizeForUpdate(ModuleMetadata|string $module, array &$data): void
    {
        $name = is_string($module) ? $module : $module->name;
        $isContact = $module instanceof ModuleMetadata
            ? $module->isContactModule()
            : ModuleMetadata::matchesBootstrapCapability($name, 'contact_person');

        if ($isContact) {
            self::normalizeContactEmails($data);

            return;
        }
        if (ModuleMetadata::matchesBootstrapCapability($name, 'marketing_campaign')) {
            self::normalizeCampaignPublicName($data);
        }
    }

    /**
     * Generates an RFC 4122 version 4 UUID using cryptographically secure random bytes.
     */
    public static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeContactEmails(array &$data): void
    {
        foreach (['email', 'secondary_email'] as $col) {
            if (array_key_exists($col, $data)) {
                $trimmed = strtolower(trim((string) ($data[$col] ?? '')));
                $data[$col] = $trimmed !== '' ? $trimmed : null;
            }
        }
        foreach (['first_name', 'last_name'] as $nameCol) {
            if (array_key_exists($nameCol, $data)) {
                $data[$nameCol] = trim((string) ($data[$nameCol] ?? ''));
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeCampaignPublicName(array &$data): void
    {
        if (array_key_exists('public_name', $data)) {
            $trimmed = trim((string) ($data['public_name'] ?? ''));
            $data['public_name'] = $trimmed !== '' ? $trimmed : null;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private static function normalizeNewsletterEventCreate(
        string $moduleName,
        array &$data,
        array $input,
        ?PermissionContext $context,
    ): void {
        $data['event_uuid'] = trim((string) ($data['event_uuid'] ?? '')) ?: self::generateUuidV4();
        $data['occurred_at'] = trim((string) ($data['occurred_at'] ?? '')) ?: gmdate('Y-m-d H:i:s.u');
        $isUnifiedForms = ModuleMetadata::matchesBootstrapCapability($moduleName, 'unified_forms_ledger');
        self::normalizeEventStatusAndAction($data, $input, $isUnifiedForms);

        if (trim((string) ($data['ip_address'] ?? '')) === '' && $context !== null && $context->actorIp !== '') {
            $data['ip_address'] = substr($context->actorIp, 0, 45);
        }
        $isCmsLedger = ModuleMetadata::matchesBootstrapCapability($moduleName, 'storefront_newsletter_ledger')
            || ModuleMetadata::matchesBootstrapCapability($moduleName, 'cms_newsletter_ledger');
        if (trim((string) ($data['source'] ?? '')) === '') {
            $data['source'] = $isCmsLedger ? 'cms_plugin' : 'workspace_manual';
        }
        $data['language_code'] = trim((string) ($data['language_code'] ?? '')) ?: 'en';
        self::normalizeNewsletterIdentityFields($data, $isCmsLedger);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private static function normalizeEventStatusAndAction(array &$data, array $input, bool $isUnifiedForms): void
    {
        $rawType = strtolower(trim((string) ($data['form_type'] ?? '')));
        $isNewsletterType = !$isUnifiedForms || $rawType === '' || $rawType === 'newsletter';
        if ($isUnifiedForms) {
            $data['form_type'] = $isNewsletterType ? 'newsletter' : $rawType;
            $data['form_key'] = trim((string) ($data['form_key'] ?? '')) ?: $data['form_type'];
        }
        if (!$isNewsletterType) {
            $data['submission_status'] = strtolower(trim((string) ($data['submission_status'] ?? ''))) ?: 'accepted';
            $data['requested_action'] = trim((string) ($data['requested_action'] ?? '')) ?: 'submit';

            return;
        }
        $rawSt = strtolower(trim((string) ($data['submission_status'] ?? ($data['newsletter_status'] ?? ''))));
        $status = in_array($rawSt, ['subscribed', 'confirmed', 'unsubscribed', 'error'], true) ? $rawSt : 'subscribed';
        $statusKey = $isUnifiedForms ? 'submission_status' : 'newsletter_status';
        $data[$statusKey] = $status;
        if ($isUnifiedForms) {
            unset($data['newsletter_status']);
        }
        $data['requested_action'] = self::resolveNewsletterRequestedAction($data, $input, $status);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private static function resolveNewsletterRequestedAction(array $data, array $input, string $status): string
    {
        $requested = strtolower(trim((string) ($data['requested_action'] ?? $input['requested_action'] ?? '')));
        if (in_array($requested, ['subscribe', 'confirm', 'unsubscribe'], true)) {
            return $requested;
        }

        return match ($status) {
            'confirmed'    => 'confirm',
            'unsubscribed' => 'unsubscribe',
            default        => 'subscribe',
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeNewsletterIdentityFields(array &$data, bool $isStorefront): void
    {
        if (array_key_exists('email', $data)) {
            $cleanEmail = strtolower(trim((string) ($data['email'] ?? '')));
            $fallback = $isStorefront ? '' : null;
            $data['email'] = $cleanEmail !== '' ? $cleanEmail : $fallback;
        }
        if (array_key_exists('first_name', $data)) {
            $data['first_name'] = substr(trim((string) ($data['first_name'] ?? '')), 0, 64);
        }
        if (array_key_exists('last_name', $data)) {
            $cleanLast = substr(trim((string) ($data['last_name'] ?? '')), 0, 64);
            $data['last_name'] = $cleanLast !== '' ? $cleanLast : null;
        }
        if (!$isStorefront) {
            self::normalizeCrmNewsletterPayloadExtras($data);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeCrmNewsletterPayloadExtras(array &$data): void
    {
        if (array_key_exists('campaign_public_name', $data)) {
            $pub = trim((string) ($data['campaign_public_name'] ?? ''));
            $data['campaign_public_name'] = $pub !== '' ? $pub : null;
        }
        if (!isset($data['raw_contact_payload_json']) && !empty($data['email'])) {
            $encoded = json_encode([
                'email'      => (string) $data['email'],
                'first_name' => (string) ($data['first_name'] ?? ''),
                'last_name'  => (string) ($data['last_name'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $data['raw_contact_payload_json'] = $encoded !== false ? $encoded : '{}';
        }
    }
}
