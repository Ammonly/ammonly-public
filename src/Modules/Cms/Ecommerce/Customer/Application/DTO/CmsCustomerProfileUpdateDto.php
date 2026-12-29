<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Data Transfer Object for updating customer profile and credentials.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
final class CmsCustomerProfileUpdateDto
{
    #[Length(max: 100, skipOnEmpty: true)]
    public string $firstName = '';
    #[Length(max: 100, skipOnEmpty: true)]
    public string $lastName = '';
    #[Length(max: 40, skipOnEmpty: true)]
    public string $phone = '';
    #[Length(max: 255, skipOnEmpty: true)]
    public string $companyName = '';
    #[Length(max: 32, skipOnEmpty: true)]
    public string $vatId = '';
    public string $currentPassword = '';

    #[Length(min: 12, max: 128, skipOnEmpty: true, lessThanMinMessage: 'New password must be at least 12 characters.')]
    public string $newPassword = '';

    public function __construct(
        string $firstName = '',
        string $lastName = '',
        string $phone = '',
        string $companyName = '',
        string $vatId = '',
        string $currentPassword = '',
        string $newPassword = ''
    ) {
        $this->firstName = trim($firstName);
        $this->lastName = trim($lastName);
        $this->phone = trim($phone);
        $this->companyName = trim($companyName);
        $this->vatId = trim($vatId);
        $this->currentPassword = $currentPassword;
        $this->newPassword = $newPassword;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'first_name', 'firstName'             => $this->firstName,
            'last_name', 'lastName'               => $this->lastName,
            'phone'                               => $this->phone,
            'company_name', 'companyName'         => $this->companyName,
            'vat_id', 'vatId'                     => $this->vatId,
            'current_password', 'currentPassword' => $this->currentPassword,
            'new_password', 'newPassword'         => $this->newPassword,
            default                               => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        $val = is_string($value) ? $value : '';
        match ($name) {
            'first_name', 'firstName'             => $this->firstName = trim($val),
            'last_name', 'lastName'               => $this->lastName = trim($val),
            'phone'                               => $this->phone = trim($val),
            'company_name', 'companyName'         => $this->companyName = trim($val),
            'vat_id', 'vatId'                     => $this->vatId = trim($val),
            'current_password', 'currentPassword' => $this->currentPassword = $val,
            'new_password', 'newPassword'         => $this->newPassword = $val,
            default                               => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'first_name', 'firstName',
            'last_name', 'lastName',
            'phone',
            'company_name', 'companyName',
            'vat_id', 'vatId',
            'current_password', 'currentPassword',
            'new_password', 'newPassword',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            firstName: (string) ($data['firstName'] ?? ($data['first_name'] ?? '')),
            lastName: (string) ($data['lastName'] ?? ($data['last_name'] ?? '')),
            phone: (string) ($data['phone'] ?? ''),
            companyName: (string) ($data['companyName'] ?? ($data['company_name'] ?? '')),
            vatId: (string) ($data['vatId'] ?? ($data['vat_id'] ?? '')),
            currentPassword: (string) ($data['currentPassword'] ?? ($data['current_password'] ?? '')),
            newPassword: (string) ($data['newPassword'] ?? ($data['new_password'] ?? ''))
        );
    }
}
