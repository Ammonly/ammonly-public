<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for storefront order company and contact directory persistence.
 */
interface CmsCheckoutDirectoryRepositoryInterface
{
    /**
     * Finds an existing storefront company ID by VAT/tax identifier, or returns null when absent.
     */
    public function findCompanyIdByVatId(string $vatId): ?int;

    /**
     * Finds an existing company by VAT ID or creates a new storefront company record.
     *
     * @param array{
     *     country_code: string,
     *     street: string,
     *     building_number: string,
     *     postal_code: string,
     *     city: string,
     *     email: string,
     *     phone: string
     * } $address
     */
    public function findOrCreateCompany(string $companyName, string $vatId, array $address): int;

    /**
     * Verifies whether the buyer is an authorized B2B member of the given storefront company.
     */
    public function isVerifiedCompanyMember(?int $userId, string $email, int $companyId): bool;

    /**
     * Finds an existing contact by email without mutating its company binding, or creates a new contact record.
     *
     * @param array{
     *     street: string,
     *     building_number: string,
     *     postal_code: string,
     *     city: string,
     *     country_code: string
     * } $address
     */
    public function findOrCreateContact(
        string $firstName,
        string $lastName,
        string $email,
        ?string $phone,
        ?int $companyId,
        array $address,
    ): int;
}
