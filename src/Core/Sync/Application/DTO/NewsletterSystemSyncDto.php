<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated System-Plane DTO for `PUT /api/v1/system/sync/newsletter`.
 *
 * Supports:
 * - `upsert`: replicates a single newsletter subscription record on `shop` or `crm`,
 * - `sync_config`: replicates Picklist `#221` values, `newsletter.shared_signing_secret`,
 *   and `newsletter.storefront_base_url` downwards from `Panel`.
 *
 * @package App\Core\Sync\Application\DTO
 */
final class NewsletterSystemSyncDto
{
    private const array ALLOWED_OPERATIONS = ['upsert', 'delete', 'sync_config'];

    #[Required]
    #[In(self::ALLOWED_OPERATIONS)]
    public string $operation = 'upsert';

    public ?int $recordId = null;

    /** @var array<string, mixed> */
    public array $record = [];

    /** @var array<string, mixed>|null */
    public ?array $picklistHeader = null;

    /** @var list<array<string, mixed>> */
    public array $picklistValues = [];

    #[Length(max: 512, skipOnEmpty: true)]
    public string $sharedSigningSecret = '';

    #[Length(max: 255, skipOnEmpty: true)]
    public string $storefrontBaseUrl = '';

    /**
     * @param array<string, mixed>       $record
     * @param array<string, mixed>|null  $picklistHeader
     * @param list<array<string, mixed>> $picklistValues
     */
    public function __construct(
        string $operation = 'upsert',
        ?int $recordId = null,
        array $record = [],
        ?array $picklistHeader = null,
        array $picklistValues = [],
        string $sharedSigningSecret = '',
        string $storefrontBaseUrl = '',
    ) {
        $this->operation = strtolower(trim($operation));
        $this->recordId = $recordId !== null && $recordId > 0 ? $recordId : null;
        $this->record = $record;
        $this->picklistHeader = $picklistHeader;
        $this->picklistValues = $picklistValues;
        $this->sharedSigningSecret = trim($sharedSigningSecret);
        $this->storefrontBaseUrl = trim($storefrontBaseUrl);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'operation' => $this->operation = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'record_id', 'recordId' => $this->recordId = is_numeric($value) && (int) $value > 0 ? (int) $value : null,
            'record' => $this->record = is_array($value) ? $value : [],
            'picklist_header', 'picklistHeader' => $this->picklistHeader = is_array($value) ? $value : null,
            'picklist_values', 'picklistValues' => $this->picklistValues = is_array($value)
                ? array_values(array_filter($value, 'is_array'))
                : [],
            'shared_signing_secret', 'sharedSigningSecret' => $this->sharedSigningSecret = is_scalar($value)
                ? trim((string) $value)
                : '',
            'storefront_base_url', 'storefrontBaseUrl' => $this->storefrontBaseUrl = is_scalar($value)
                ? trim((string) $value)
                : '',
            default => null,
        };
    }

    public function hasValidPayload(): bool
    {
        if ($this->operation === 'sync_config') {
            return $this->picklistValues !== []
                || $this->sharedSigningSecret !== ''
                || $this->storefrontBaseUrl !== '';
        }

        if ($this->operation === 'delete') {
            return $this->recordId !== null && $this->recordId > 0;
        }

        $email = strtolower(trim((string) ($this->record['email'] ?? '')));
        $uuid = trim((string) ($this->record['event_uuid'] ?? ''));

        return ($this->recordId !== null && $this->recordId > 0 && $this->record !== [])
            || $uuid !== ''
            || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false);
    }
}
