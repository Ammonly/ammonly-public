<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for `POST /api/v1/cms/webhooks/payment` HMAC payment notifications.
 */
final class CmsPaymentWebhookDto
{
    #[Required(message: 'Order number is required.')]
    public string $orderNumber = '';

    #[Required(message: 'Payment status is required.')]
    public string $paymentStatus = '';

    #[Required(message: 'Transaction ID is required.')]
    public string $transactionId = '';

    #[Number(min: 0)]
    public float $amountGross = 0.0;

    public function __construct(
        string $orderNumber = '',
        string $paymentStatus = '',
        string $transactionId = '',
        float|int|string $amountGross = 0.0
    ) {
        $this->orderNumber = trim($orderNumber);
        $this->paymentStatus = strtolower(trim($paymentStatus));
        $this->transactionId = trim($transactionId);
        $this->amountGross = is_numeric($amountGross) ? (float) $amountGross : 0.0;
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'order_number'   => $this->orderNumber = is_scalar($value) ? trim((string) $value) : '',
            'payment_status' => $this->paymentStatus = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'transaction_id' => $this->transactionId = is_scalar($value) ? trim((string) $value) : '',
            'amount_gross'   => $this->amountGross = is_numeric($value) ? (float) $value : 0.0,
            default          => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['order_number', 'payment_status', 'transaction_id', 'amount_gross'], true);
    }
}
