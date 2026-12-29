<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for storefront general contact and B2B/support inquiry submissions.
 *
 * Supports both snake_case HTML form fields (`privacy_accepted`, `order_number`) and
 * camelCase REST JSON keys (`privacyAccepted`, `orderNumber`) via Yii3 Hydrator.
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Application\DTO
 */
final class CmsContactInquiryDto
{
    #[Required(message: 'Full name is required.')]
    #[Length(min: 2, max: 128, lessThanMinMessage: 'Name must contain at least 2 characters.')]
    public string $name = '';

    #[Required(message: 'Email address is required.')]
    #[Email(message: 'Please provide a valid email address.')]
    public string $email = '';

    #[Required(message: 'Inquiry subject is required.')]
    #[Length(min: 3, max: 200, lessThanMinMessage: 'Subject must contain at least 3 characters.')]
    public string $subject = '';

    #[Required(message: 'Message content is required.')]
    #[Length(min: 10, max: 3000, lessThanMinMessage: 'Message must contain at least 10 characters.')]
    public string $message = '';

    public bool $privacyAccepted = false;
    public ?string $orderNumber = null;
    #[Length(max: 2048, skipOnEmpty: true)]
    public string $powPayload = '';
    #[Length(max: 256, skipOnEmpty: true)]
    public string $website = '';

    public function __construct(
        string $name = '',
        string $email = '',
        string $subject = '',
        string $message = '',
        ?string $orderNumber = null,
        mixed $privacyAccepted = false,
    ) {
        $this->name = trim($name);
        $this->email = strtolower(trim($email));
        $this->subject = trim($subject);
        $this->message = trim($message);
        $this->orderNumber = self::normalizeOrderNumber($orderNumber);
        $this->privacyAccepted = self::parseBool($privacyAccepted);
    }

    public function __set(string $name, mixed $value): void
    {
        $scalarVal = is_scalar($value) ? (string) $value : '';
        match ($name) {
            'order_number', 'orderNumber'         => $this->orderNumber = self::normalizeOrderNumber(
                is_scalar($value) ? $scalarVal : null
            ),
            'privacy_accepted', 'privacyAccepted' => $this->privacyAccepted = self::parseBool($value),
            'pow_payload', 'powPayload'           => $this->powPayload = trim($scalarVal),
            'website', 'website_url'              => $this->website = trim($scalarVal),
            default                               => null,
        };
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'order_number', 'orderNumber'         => $this->orderNumber,
            'privacy_accepted', 'privacyAccepted' => $this->privacyAccepted,
            'pow_payload', 'powPayload'           => $this->powPayload,
            'website', 'website_url'              => $this->website,
            default                               => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'order_number', 'orderNumber', 'privacy_accepted', 'privacyAccepted',
            'pow_payload', 'powPayload', 'website', 'website_url',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $dto = new self(
            name: (string) ($data['name'] ?? ''),
            email: (string) ($data['email'] ?? ''),
            subject: (string) ($data['subject'] ?? ''),
            message: (string) ($data['message'] ?? ''),
            orderNumber: isset($data['order_number']) || isset($data['orderNumber'])
                ? (string) ($data['order_number'] ?? $data['orderNumber'])
                : null,
            privacyAccepted: $data['privacy_accepted'] ?? $data['privacyAccepted'] ?? false,
        );
        $dto->powPayload = trim((string) ($data['pow_payload'] ?? $data['powPayload'] ?? ''));
        $dto->website = trim((string) ($data['website'] ?? $data['website_url'] ?? ''));

        return $dto;
    }

    /**
     * Exports sanitized form values for sticky error recovery in `contact_form.twig`.
     *
     * @return array{
     *     name: string,
     *     email: string,
     *     subject: string,
     *     order_number: string,
     *     message: string,
     *     privacy_accepted: bool
     * }
     */
    public function toFormDataArray(): array
    {
        return [
            'name'             => $this->name,
            'email'            => $this->email,
            'subject'          => $this->subject,
            'order_number'     => $this->orderNumber ?? '',
            'message'          => $this->message,
            'privacy_accepted' => $this->privacyAccepted,
        ];
    }

    private static function normalizeOrderNumber(?string $orderNumber): ?string
    {
        $trimmed = $orderNumber !== null ? trim($orderNumber) : '';
        return $trimmed !== '' ? mb_substr($trimmed, 0, 64) : null;
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
