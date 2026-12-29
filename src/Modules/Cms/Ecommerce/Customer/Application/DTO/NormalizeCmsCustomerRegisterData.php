<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Attribute;
use Yiisoft\Hydrator\ArrayData;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeInterface;
use Yiisoft\Hydrator\Attribute\Data\DataAttributeResolverInterface;
use Yiisoft\Hydrator\DataInterface;

/**
 * Normalizes snake_case and camelCase customer registration request fields prior to Yii3 Hydrator binding.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class NormalizeCmsCustomerRegisterData implements DataAttributeInterface, DataAttributeResolverInterface
{
    /** @var list<string> */
    private const array KNOWN_KEYS = [
        'email',
        'password',
        'passwordConfirm',
        'password_confirm',
        'firstName',
        'first_name',
        'lastName',
        'last_name',
        'phone',
        'companyName',
        'company_name',
        'vatId',
        'vat_id',
        'claimToken',
        'claim_token',
        'activationToken',
        'activation_token',
        'termsAccepted',
        'terms_accepted',
        'acceptTerms',
        'accept_terms',
        'newsletterOptIn',
        'newsletter_opt_in',
    ];

    public function getResolver(): DataAttributeResolverInterface
    {
        return $this;
    }

    public function prepareData(DataAttributeInterface $attribute, DataInterface $data): DataInterface
    {
        $raw = [];
        foreach (self::KNOWN_KEYS as $key) {
            $resolved = $data->getValue($key);
            if ($resolved->isResolved()) {
                $val = $resolved->getValue();
                $raw[$key] = is_scalar($val) || $val === null ? $val : '';
            }
        }

        return new ArrayData(CmsCustomerRegisterDto::normalizeRequestData($raw));
    }
}
