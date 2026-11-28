<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for the 2-Step Electronic Contract Withdrawal workflow (EU Directive 2023/2673 Art. 11a).
 */
final class ShopWithdrawalFormDto
{
    #[Required(message: 'Action step is required.')]
    #[In(values: ['review', 'confirm'], message: 'Invalid withdrawal workflow step.')]
    public string $stepAction = 'review';

    #[Required(message: 'Order number is required.')]
    #[Length(min: 3, max: 64, lessThanMinMessage: 'Order number must contain at least 3 characters.')]
    public string $orderNumber = '';

    #[Required(message: 'Buyer email address is required.')]
    #[Email(message: 'Please provide a valid buyer email address.')]
    public string $buyerEmail = '';

    #[Length(max: 128, skipOnEmpty: true)]
    public ?string $stepToken = null;

    #[Length(max: 34, skipOnEmpty: true)]
    public ?string $iban = null;

    #[Length(max: 255, skipOnEmpty: true)]
    public ?string $reason = null;

    /** @var list<int> */
    public array $selectedOrderItemIds = [];

    /**
     * @param list<int|string> $selectedOrderItemIds
     */
    public function __construct(
        string $stepAction = 'review',
        string $orderNumber = '',
        string $buyerEmail = '',
        ?string $stepToken = null,
        ?string $iban = null,
        ?string $reason = null,
        array $selectedOrderItemIds = []
    ) {
        $this->stepAction = strtolower(trim($stepAction)) ?: 'review';
        $this->orderNumber = trim($orderNumber);
        $this->buyerEmail = strtolower(trim($buyerEmail));
        $this->stepToken = $stepToken !== null && trim($stepToken) !== '' ? trim($stepToken) : null;
        $this->iban = $iban !== null && trim($iban) !== '' ? trim($iban) : null;
        $this->reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $this->selectedOrderItemIds = array_values(array_filter(
            array_map('intval', $selectedOrderItemIds),
            static fn(int $id): bool => $id > 0
        ));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function normalizeBody(array $body): array
    {
        $rawItems = $body['selected_items'] ?? $body['selectedOrderItemIds'] ?? [];
        $items = is_array($rawItems) ? $rawItems : [];

        return [
            'stepAction'           => (string) ($body['step_action'] ?? $body['stepAction'] ?? 'review'),
            'orderNumber'          => (string) ($body['order_number'] ?? $body['orderNumber'] ?? ''),
            'buyerEmail'           => (string) ($body['buyer_email'] ?? $body['buyerEmail'] ?? ''),
            'stepToken'            => isset($body['step_token']) ? (string) $body['step_token'] : null,
            'iban'                 => isset($body['iban']) ? (string) $body['iban'] : null,
            'reason'               => isset($body['reason']) ? (string) $body['reason'] : null,
            'selectedOrderItemIds' => array_values($items),
        ];
    }
}
