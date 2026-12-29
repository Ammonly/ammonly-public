<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for PDP product inquiries (`POST /api/v1/cms/products/{id}/inquiry` & `/chat/start`).
 *
 * Enforces separate first name, last name, email, inquiry message, privacy consent,
 * and hidden anti-spam honeypot field (`website_url`).
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Application\DTO
 */
final class CmsProductQuestionDto
{
    public bool $privacyAccepted = false;
    public string $websiteUrl = '';

    public function __construct(
        #[Required(message: 'First name is required.')]
        #[Length(
            min: 2,
            max: 100,
            lessThanMinMessage: 'First name must be at least 2 characters long.',
            greaterThanMaxMessage: 'First name is too long.'
        )]
        public string $firstName = '',
        #[Required(message: 'Last name is required.')]
        #[Length(
            min: 2,
            max: 100,
            lessThanMinMessage: 'Last name must be at least 2 characters long.',
            greaterThanMaxMessage: 'Last name is too long.'
        )]
        public string $lastName = '',
        #[Required(message: 'Please provide a valid contact email address.')]
        #[Email(message: 'Please provide a valid contact email address.')]
        #[Length(max: 191, greaterThanMaxMessage: 'Email address is too long.')]
        public string $email = '',
        #[Length(max: 50, skipOnEmpty: true, greaterThanMaxMessage: 'Phone number is too long.')]
        public string $phone = '',
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Subject is too long.')]
        public string $subject = '',
        #[Required(message: 'Message must be at least 5 characters long.')]
        #[Length(
            min: 5,
            max: 3000,
            lessThanMinMessage: 'Message must be at least 5 characters long.',
            greaterThanMaxMessage: 'Message is too long.'
        )]
        public string $message = '',
        public ?int $variantId = null,
        mixed $privacyAccepted = false,
        public string $honeypot = '',
        public string $source = 'shop_pdp',
        string $websiteUrl = ''
    ) {
        $this->firstName = trim($this->firstName);
        $this->lastName = trim($this->lastName);
        $this->email = strtolower(trim($this->email));
        $this->phone = trim($this->phone);
        $this->subject = trim($this->subject);
        $this->message = trim($this->message);
        $this->variantId = $this->variantId !== null && $this->variantId > 0 ? $this->variantId : null;
        $this->privacyAccepted = self::parseBool($privacyAccepted);
        $resolvedTrap = trim($this->honeypot !== '' ? $this->honeypot : $websiteUrl);
        $this->websiteUrl = $resolvedTrap;
        $this->honeypot = $resolvedTrap;
        $this->source = self::sanitizeSource($this->source);
    }

    public function __set(string $name, mixed $value): void
    {
        $str = is_scalar($value) ? (string) $value : '';
        match ($name) {
            'first_name', 'firstName'              => $this->firstName = trim($str),
            'last_name', 'lastName'                => $this->lastName = trim($str),
            'variant_id', 'variantId'              => $this->variantId = self::parsePositiveInt($value),
            'privacy_accepted', 'privacyAccepted'  => $this->privacyAccepted = self::parseBool($value),
            'website_url', 'websiteUrl', 'honeypot' => $this->setTrapValue($str),
            'source'                               => $this->source = self::sanitizeSource($str),
            default                                => null,
        };
    }

    private function setTrapValue(string $value): void
    {
        $clean = trim($value);
        $this->websiteUrl = $clean;
        $this->honeypot = $clean;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'first_name', 'firstName'             => $this->firstName,
            'last_name', 'lastName'               => $this->lastName,
            'variant_id', 'variantId'             => $this->variantId,
            'privacy_accepted', 'privacyAccepted' => $this->privacyAccepted,
            'website_url', 'websiteUrl', 'honeypot' => $this->honeypot,
            default                               => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'first_name', 'firstName',
            'last_name', 'lastName',
            'variant_id', 'variantId',
            'privacy_accepted', 'privacyAccepted',
            'website_url', 'websiteUrl', 'honeypot',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $first = trim((string) ($data['first_name'] ?? $data['firstName'] ?? ''));
        $last = trim((string) ($data['last_name'] ?? $data['lastName'] ?? ''));
        if ($first === '' && $last === '' && isset($data['name'])) {
            [$first, $last] = self::splitFullName((string) $data['name']);
        }

        return new self(
            firstName: $first,
            lastName: $last,
            email: (string) ($data['email'] ?? ''),
            phone: (string) ($data['phone'] ?? ''),
            subject: (string) ($data['subject'] ?? ''),
            message: (string) ($data['message'] ?? ''),
            variantId: self::parsePositiveInt($data['variant_id'] ?? $data['variantId'] ?? null),
            privacyAccepted: $data['privacy_accepted'] ?? $data['privacyAccepted'] ?? false,
            honeypot: (string) ($data['website_url'] ?? $data['websiteUrl'] ?? $data['honeypot'] ?? ''),
            source: (string) ($data['source'] ?? 'shop_pdp')
        );
    }

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }

    public function isHoneypotTriggered(): bool
    {
        return trim($this->honeypot) !== '' || trim($this->websiteUrl) !== '';
    }

    /** @return array{0: string, 1: string} */
    private static function splitFullName(string $name): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($name)) ?? '';
        if ($clean === '') {
            return ['', ''];
        }
        $parts = explode(' ', $clean, 2);

        return [$parts[0], trim($parts[1] ?? '')];
    }

    private static function parsePositiveInt(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }
        $intVal = (int) $value;

        return $intVal > 0 ? $intVal : null;
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function sanitizeSource(string $source): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($source)) ?? '';

        return $clean !== '' ? substr($clean, 0, 40) : 'shop_pdp';
    }
}
