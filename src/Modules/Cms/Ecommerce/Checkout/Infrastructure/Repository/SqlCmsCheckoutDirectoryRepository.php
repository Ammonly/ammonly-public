<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsB2bMembershipRepository;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Repository\CmsCheckoutDirectoryRepositoryInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO persistence repository for storefront checkout company and contact directory records.
 */
final readonly class SqlCmsCheckoutDirectoryRepository implements CmsCheckoutDirectoryRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function findCompanyIdByVatId(string $vatId): ?int
    {
        $quotedCompanies = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_companies_records');
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedCompanies} WHERE `vat_id` = :vat LIMIT 1");
        $stmt->execute([':vat' => $vatId]);
        $existingId = $stmt->fetchColumn();

        return ($existingId !== false && (int) $existingId > 0) ? (int) $existingId : null;
    }

    public function findOrCreateCompany(string $companyName, string $vatId, array $address): int
    {
        $existingId = $this->findCompanyIdByVatId($vatId);
        if ($existingId !== null) {
            return $existingId;
        }

        $quotedCompanies = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_companies_records');
        $ins = $this->pdo->prepare(
            "INSERT INTO {$quotedCompanies} ("
            . '`company_name`, `vat_id`, `country_code`, `street`, `building_number`, '
            . '`postal_code`, `city`, `email`, `phone`) '
            . 'VALUES (:name, :vat, :cc, :str, :bld, :post, :city, :email, :phone)'
        );
        $ins->execute([
            ':name'  => $companyName,
            ':vat'   => $vatId,
            ':cc'    => $address['country_code'],
            ':str'   => $address['street'],
            ':bld'   => $address['building_number'],
            ':post'  => $address['postal_code'],
            ':city'  => $address['city'],
            ':email' => $address['email'],
            ':phone' => $address['phone'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function isVerifiedCompanyMember(?int $userId, string $email, int $companyId): bool
    {
        return (new SqlCmsB2bMembershipRepository($this->pdo, $this->tablePrefix))
            ->isVerifiedCompanyMember($userId, $email, $companyId);
    }

    public function findOrCreateContact(
        string $firstName,
        string $lastName,
        string $email,
        ?string $phone,
        ?int $companyId,
        array $address,
    ): int {
        $quotedContacts = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedContacts} WHERE `email` = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO {$quotedContacts} ("
            . '`company_id`, `first_name`, `last_name`, `email`, `phone`, '
            . '`street`, `building_number`, `postal_code`, `city`, `country_code`) '
            . 'VALUES (:cmp, :fn, :ln, :email, :phone, :str, :bld, :post, :city, :cc)'
        );
        $ins->execute([
            ':cmp'   => $companyId,
            ':fn'    => $firstName,
            ':ln'    => $lastName,
            ':email' => $email,
            ':phone' => $phone,
            ':str'   => $address['street'],
            ':bld'   => $address['building_number'],
            ':post'  => $address['postal_code'],
            ':city'  => $address['city'],
            ':cc'    => $address['country_code'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
