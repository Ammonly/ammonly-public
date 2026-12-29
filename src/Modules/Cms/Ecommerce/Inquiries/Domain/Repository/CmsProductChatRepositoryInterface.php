<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for storefront product inquiry threads and general contact inquiries.
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Domain\Repository
 */
interface CmsProductChatRepositoryInterface
{
    /**
     * Persists a new inquiry thread (`product_id` or `NULL` for general contact) and its initial message.
     *
     * @param array{
     *     customer_id: ?int,
     *     email: string,
     *     name: string,
     *     first_name?: string,
     *     last_name?: string,
     *     phone?: ?string,
     *     variant_id?: ?int,
     *     source?: string
     * } $sender
     * @return array{chat_id: int, thread_token: string, message_id: int, inquiry_number: string}
     */
    public function createThreadWithInitialMessage(
        string $threadToken,
        ?int $productId,
        array $sender,
        string $subject,
        string $message,
        string $timestamp
    ): array;
}
