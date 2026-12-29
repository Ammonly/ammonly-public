<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Shared\Domain\Validation\IbanValidator;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for creating a unified customer support, return, or RMA complaint ticket
 * in `/cms/account/tickets` and `POST /api/v1/cms/account/tickets`.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
final readonly class CmsCustomerTicketCreateDto
{
    public const array ALLOWED_CATEGORIES = [
        'return', 'complaint', 'order_support', 'technical', 'billing', 'other',
    ];

    public const array ALLOWED_PRIORITIES = [
        'p1_critical', 'p2_high', 'p3_medium', 'p4_low',
    ];

    public const array ALLOWED_RESOLUTIONS = [
        'refund', 'replacement', 'repair', 'price_reduction', 'ewallet', 'ewallet_bonus',
    ];

    public function __construct(
        #[Trim]
        #[Required(message: 'Ticket subject is required.')]
        #[Length(min: 3, max: 255, lessThanMinMessage: 'Subject must be at least 3 characters long.')]
        public string $subject = '',
        #[Trim]
        #[Required(message: 'Ticket description is required.')]
        #[Length(min: 5, max: 8000, lessThanMinMessage: 'Description must be at least 5 characters long.')]
        public string $description = '',
        #[Trim]
        #[In(self::ALLOWED_CATEGORIES, message: 'Invalid ticket category.')]
        public string $category = 'other',
        #[Trim]
        #[In(self::ALLOWED_PRIORITIES, skipOnEmpty: true, message: 'Invalid ticket priority.')]
        public string $priority = 'p3_medium',
        public ?int $orderId = null,
        public ?int $contractId = null,
        public ?int $soldItemId = null,
        #[Trim]
        #[In(self::ALLOWED_RESOLUTIONS, skipOnEmpty: true, message: 'Invalid preferred resolution.')]
        public ?string $preferredResolution = null,
        #[Trim]
        #[Length(max: 42, skipOnEmpty: true)]
        #[Callback(method: 'validateRefundIban', skipOnEmpty: true)]
        public ?string $refundIban = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $countryCode = null,
    ) {
    }

    public function validateRefundIban(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value) || trim($value) === '') {
            return $result;
        }

        $country = ($this->countryCode !== null && trim($this->countryCode) !== '')
            ? trim($this->countryCode)
            : null;
        if (!IbanValidator::isValid($value, $country)) {
            $result->addError($this->resolveLocalizedIbanError());
        }

        return $result;
    }

    private function resolveLocalizedIbanError(): string
    {
        $isPl = $this->countryCode !== null
            && in_array(strtoupper(trim($this->countryCode)), ['PL', 'POL', 'POLSKA', 'POLAND'], true);
        $locale = $isPl ? 'pl' : 'en';
        $translationsDir = dirname(__DIR__, 6) . '/resources/translations';
        if (is_dir($translationsDir)) {
            $lookup = new ExactCatalogMessageLookup(new ModularPhpMessageSource($translationsDir));
            $translated = $lookup->findExactMessage('shop_iban_invalid_msg', 'cms', $locale);
            if ($translated !== null) {
                return $translated;
            }
        }

        return IbanValidator::DEFAULT_INVALID_MESSAGE;
    }
}
