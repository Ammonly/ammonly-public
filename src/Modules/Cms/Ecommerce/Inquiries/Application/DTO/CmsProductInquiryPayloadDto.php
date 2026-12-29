<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated immutable intake DTO for PDP product inquiries and live-chat thread starts,
 * normalizing guest and authenticated customer defaults before `CmsProductQuestionDto` validation.
 */
#[NormalizeCmsProductInquiryPayload]
final readonly class CmsProductInquiryPayloadDto
{
    /**
     * @param array<string, mixed> $extras
     */
    public function __construct(
        #[Length(max: 100, skipOnEmpty: true, greaterThanMaxMessage: 'First name is too long.')]
        public string $firstName = '',
        #[Length(max: 100, skipOnEmpty: true, greaterThanMaxMessage: 'Last name is too long.')]
        public string $lastName = '',
        #[Length(max: 191, skipOnEmpty: true, greaterThanMaxMessage: 'Email address is too long.')]
        public string $email = '',
        #[Length(max: 3000, skipOnEmpty: true, greaterThanMaxMessage: 'Message is too long.')]
        public string $message = '',
        public ?bool $privacyAccepted = null,
        public string $honeypot = '',
        public array $extras = [],
    ) {
    }

    public function toQuestionDto(?CmsCustomer $customer = null): CmsProductQuestionDto
    {
        $first = $this->firstName;
        $last = $this->lastName;
        $email = $this->email;
        $privacy = $this->privacyAccepted;

        if ($customer !== null) {
            if ($first === '' && trim((string) ($customer->firstName ?? '')) !== '') {
                $first = trim((string) $customer->firstName);
            }
            if ($last === '' && trim($customer->lastName) !== '') {
                $last = trim($customer->lastName);
            }
            if ($email === '') {
                $email = $customer->email;
            }
            if ($privacy === null) {
                $privacy = true;
            }
        }

        return CmsProductQuestionDto::fromArray([
            'firstName'       => $first,
            'lastName'        => $last,
            'email'           => $email,
            'phone'           => is_string($this->extras['phone'] ?? null) ? $this->extras['phone'] : '',
            'subject'         => is_string($this->extras['subject'] ?? null) ? $this->extras['subject'] : '',
            'message'         => $this->message,
            'variantId'       => $this->extras['variantId'] ?? null,
            'privacyAccepted' => $privacy ?? false,
            'honeypot'        => $this->honeypot,
            'source'          => is_string($this->extras['source'] ?? null) && $this->extras['source'] !== ''
                ? $this->extras['source']
                : 'shop_pdp',
        ]);
    }
}
