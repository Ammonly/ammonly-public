<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for VIES VAT reverse-charge verification requests.
 *
 * @package App\Modules\Cms\Ecommerce\Tax\Application\DTO
 */
final class CmsViesVerifyRequestDto
{
    #[Required(message: 'Country code is required.')]
    #[Length(exactly: 2)]
    #[Regex('/^[A-Z]{2}$/', message: 'Country code must be a valid uppercase ISO-3166-1 alpha-2 code.')]
    public string $countryCode = '';

    #[Length(max: 64)]
    public string $vatId = '';

    public function __construct(
        string $countryCode = '',
        string $vatId = ''
    ) {
        $this->countryCode = strtoupper(trim($countryCode));
        $this->vatId = trim($vatId);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'country_code', 'countryCode' => $this->countryCode,
            'vat_id', 'vatId'             => $this->vatId,
            default                       => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'country_code', 'countryCode' => $this->countryCode = strtoupper(trim((string) $value)),
            'vat_id', 'vatId'             => $this->vatId = trim((string) $value),
            default                       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['country_code', 'countryCode', 'vat_id', 'vatId'], true);
    }
}
