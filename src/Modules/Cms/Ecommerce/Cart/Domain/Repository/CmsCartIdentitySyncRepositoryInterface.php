<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for storefront cart customer identity binding and outbox readiness checks.
 */
interface CmsCartIdentitySyncRepositoryInterface
{
    /**
     * Resolves customer email, name, and verified B2B contact/company linkage metadata for a storefront user.
     *
     * @return array<string, mixed>
     */
    public function resolveCustomerIdentityMetadata(int $userId): array;

    /**
     * Persists existing schema-supported metadata columns onto the storefront cart header record.
     *
     * @param array<string, mixed> $fields
     */
    public function updateCartMetadata(int $cartId, array $fields): void;

    /**
     * Checks whether the cart header record already carries a non-empty customer email address.
     */
    public function hasCustomerEmail(int $cartId): bool;

    /**
     * Checks whether the tier synchronization outbox table is provisioned and ready to accept events.
     */
    public function isSyncOutboxReady(): bool;
}
