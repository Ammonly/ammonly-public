<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for customer registration in the storefront.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
#[NormalizeCmsCustomerRegisterData]
final class CmsCustomerRegisterDto
{
    #[Length(max: 255, skipOnEmpty: true)]
    public string $companyName = '';
    #[Length(max: 32, skipOnEmpty: true)]
    public string $vatId = '';
    public string $claimToken = '';
    public bool $termsAccepted = false;
    public bool $newsletterOptIn = false;

    public function __construct(
        #[Required(message: 'Email address is required.')]
        #[Email(message: 'Invalid email address format.')]
        #[Length(max: 191)]
        public string $email = '',
        #[Required(message: 'Password is required.')]
        #[Length(min: 12, max: 128, lessThanMinMessage: 'Password must be at least 12 characters.')]
        public string $password = '',
        #[Length(max: 100, skipOnEmpty: true)]
        public string $firstName = '',
        #[Length(max: 100, skipOnEmpty: true)]
        public string $lastName = '',
        #[Length(max: 40, skipOnEmpty: true)]
        public string $phone = '',
        mixed $termsAccepted = false,
        mixed $newsletterOptIn = false,
        public ?string $passwordConfirm = null
    ) {
        $this->email = strtolower(trim($this->email));
        $this->firstName = trim($this->firstName);
        $this->lastName = trim($this->lastName);
        $this->phone = trim($this->phone);
        $this->termsAccepted = self::parseBool($termsAccepted);
        $this->newsletterOptIn = self::parseBool($newsletterOptIn);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'password_confirm', 'passwordConfirm'                 => $this->passwordConfirm,
            'first_name', 'firstName'                             => $this->firstName,
            'last_name', 'lastName'                               => $this->lastName,
            'company_name', 'companyName'                         => $this->companyName,
            'vat_id', 'vatId'                                     => $this->vatId,
            'claim_token', 'claimToken', 'activation_token'       => $this->claimToken,
            'terms_accepted', 'termsAccepted', 'accept_terms', 'acceptTerms' => $this->termsAccepted,
            'newsletter_opt_in', 'newsletterOptIn'                => $this->newsletterOptIn,
            default                                               => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        $val = is_string($value) ? $value : '';
        match ($name) {
            'password_confirm', 'passwordConfirm' =>
                $this->passwordConfirm = is_string($value) ? $value : null,
            'first_name', 'firstName' => $this->firstName = trim($val),
            'last_name', 'lastName' => $this->lastName = trim($val),
            'company_name', 'companyName' => $this->companyName = trim($val),
            'vat_id', 'vatId' => $this->vatId = trim($val),
            'claim_token', 'claimToken', 'activation_token' => $this->claimToken = trim($val),
            'terms_accepted', 'termsAccepted', 'accept_terms', 'acceptTerms' =>
                $this->termsAccepted = self::parseBool($value),
            'newsletter_opt_in', 'newsletterOptIn' => $this->newsletterOptIn = self::parseBool($value),
            default => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'password_confirm', 'passwordConfirm',
            'first_name', 'firstName',
            'last_name', 'lastName',
            'company_name', 'companyName',
            'vat_id', 'vatId',
            'claim_token', 'claimToken', 'activation_token',
            'terms_accepted', 'termsAccepted', 'accept_terms', 'acceptTerms',
            'newsletter_opt_in', 'newsletterOptIn',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawConfirm = array_key_exists('passwordConfirm', $data)
            ? $data['passwordConfirm']
            : ($data['password_confirm'] ?? null);
        $rawTerms = $data['termsAccepted']
            ?? $data['terms_accepted']
            ?? $data['accept_terms']
            ?? $data['acceptTerms']
            ?? false;
        $dto = new self(
            email: self::scalarToString($data['email'] ?? ''),
            password: self::scalarToString($data['password'] ?? ''),
            firstName: self::scalarToString($data['firstName'] ?? ($data['first_name'] ?? '')),
            lastName: self::scalarToString($data['lastName'] ?? ($data['last_name'] ?? '')),
            phone: self::scalarToString($data['phone'] ?? ''),
            termsAccepted: $rawTerms,
            newsletterOptIn: $data['newsletterOptIn'] ?? ($data['newsletter_opt_in'] ?? false),
            passwordConfirm: is_string($rawConfirm) ? $rawConfirm : null
        );
        $dto->companyName = trim(self::scalarToString($data['companyName'] ?? ($data['company_name'] ?? '')));
        $dto->vatId = trim(self::scalarToString($data['vatId'] ?? ($data['vat_id'] ?? '')));
        $dto->claimToken = trim(self::scalarToString(
            $data['claimToken']
                ?? ($data['claim_token'] ?? ($data['activationToken'] ?? ($data['activation_token'] ?? '')))
        ));

        return $dto;
    }

    /**
     * Normalizes snake_case and camelCase JSON/form fields for Yii3 Hydrator validation.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function normalizeRequestData(array $data): array
    {
        $dto = self::fromArray($data);

        return [
            'email'           => $dto->email,
            'password'        => $dto->password,
            'passwordConfirm' => $dto->passwordConfirm,
            'firstName'       => $dto->firstName,
            'lastName'        => $dto->lastName,
            'phone'           => $dto->phone,
            'companyName'     => $dto->companyName,
            'vatId'           => $dto->vatId,
            'claimToken'      => $dto->claimToken,
            'termsAccepted'   => $dto->termsAccepted,
            'newsletterOptIn' => $dto->newsletterOptIn,
        ];
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    private static function scalarToString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
